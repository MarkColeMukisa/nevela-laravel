<?php

namespace Nevela\Laravel\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Drivers\Telegram\TelegramDriver;
use Nevela\Laravel\Chat\Chat;
use ReflectionClassConstant;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * `php nevela share`: the API on a public https address for a while, through a Cloudflare
 * quick tunnel, for what has to reach it from the internet while it runs on this computer:
 * Telegram and Slack (the assistant in chat apps), and claude.ai or ChatGPT (the MCP server).
 *
 * The address is new each time. Telegram is pointed at it here, with the bot's own key;
 * Slack's address is set in the Slack app's settings, so it is printed to paste. Nothing in
 * .env changes. Development only: the address is anyone's who has it.
 */
final class ShareCommand extends Command
{
    protected $signature = 'nevela:share
        {--port=8000 : The port the API is on (php nevela dev says which)}
        {--no-webhooks : Leave Telegram pointed where it is}';

    protected $description = "Put the API on a public https address while it runs, for Telegram, Slack and AI apps, and point Telegram's bot at it";

    /** A quick tunnel's address: a random name under trycloudflare.com. Not api.trycloudflare.com, which the tool also prints. */
    public const ADDRESS = '#https://(?!api\.)[a-z0-9-]+\.trycloudflare\.com#';

    public function handle(): int
    {
        if (app()->environment('production')) {
            $this->components->error('Not in production: a server has its own address. This is for an API running on your computer.');

            return self::FAILURE;
        }
        $cloudflared = self::cloudflared();
        if ($cloudflared === null) {
            $this->components->error('This needs cloudflared, Cloudflare\'s free tunnel tool. No account is needed for it.');
            $this->line('  Windows: <fg=cyan>winget install --id Cloudflare.cloudflared</>');
            $this->line('  macOS:   <fg=cyan>brew install cloudflared</>');
            $this->line('  Linux:   https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/downloads/');
            $this->line('  Then open a new terminal and run this again.');

            return self::FAILURE;
        }
        $port = max(1, (int) $this->option('port'));
        $socket = @fsockopen('127.0.0.1', $port, $code, $message, 0.5);
        if ($socket === false) {
            $this->components->error("Nothing is answering on port {$port}. Start the app with php nevela dev in another terminal first, or pass the port it printed: --port=8001.");

            return self::FAILURE;
        }
        fclose($socket);

        // An empty settings file: without it cloudflared reads ~/.cloudflared/config.yml, and a
        // named tunnel set up there would be run instead of a throwaway one.
        $config = storage_path('framework/cache/nevela/cloudflared-empty.yml');
        @mkdir(dirname($config), 0775, true);
        file_put_contents($config, "# On purpose: php nevela share runs a quick tunnel, not one from your own settings.\nno-autoupdate: true\n");

        $tunnel = new Process([$cloudflared, 'tunnel', '--config', $config, '--no-autoupdate', '--url', "http://127.0.0.1:{$port}"], base_path(), null, null, null);
        $tunnel->start();
        $this->components->info('Opening a public address for the API');
        $url = null;
        $until = microtime(true) + 45;
        // All of it so far: the address can arrive split across two reads.
        $said = '';
        while ($url === null && $tunnel->isRunning() && microtime(true) < $until) {
            usleep(200_000);
            $said .= $tunnel->getIncrementalOutput().$tunnel->getIncrementalErrorOutput();
            $url = self::addressIn($said);
        }
        if ($url === null) {
            $tunnel->stop(2);
            $this->components->error("Cloudflare didn't give an address. Check this computer is online, and try again in a minute.");

            return self::FAILURE;
        }

        $this->newLine();
        $this->components->twoColumnDetail('<fg=green;options=bold>Public address</>', $url);
        $this->components->twoColumnDetail('MCP server (claude.ai, ChatGPT)', "{$url}/api/mcp");
        $this->tellChatApps($url);
        $this->newLine();
        $this->line('  <fg=yellow>While this runs, anyone with the address reaches your app. Give it only to the services you are testing.</>');
        $this->line('  <fg=gray>The address is new each time. Press Ctrl+C to close it.</>');

        // Until Ctrl+C. What cloudflared logs meanwhile isn't kept, so a long session doesn't fill memory with it.
        while ($tunnel->isRunning()) {
            usleep(500_000);
            $tunnel->clearOutput()->clearErrorOutput();
        }

        return self::SUCCESS;
    }

    /** The quick tunnel's address in what cloudflared printed, or null before it has said. */
    public static function addressIn(string $output): ?string
    {
        return preg_match(self::ADDRESS, $output, $found) === 1 ? $found[0] : null;
    }

    /** Telegram pointed at the new address; Slack's address printed, for its app's settings. */
    private function tellChatApps(string $url): void
    {
        if (! Chat::enabled()) {
            return;
        }
        foreach (array_keys(Chat::APPS) as $app) {
            if (! Chat::configured($app)) {
                continue;
            }
            $webhook = self::webhook($url, $app);
            if ($app === 'telegram') {
                if ($this->option('no-webhooks')) {
                    $this->components->twoColumnDetail('Telegram', "left as it was (--no-webhooks). Its address would be {$webhook}");

                    continue;
                }
                $answer = self::pointTelegram($webhook);
                $this->components->twoColumnDetail('Telegram', $answer === null ? "<fg=green>pointed here</> ({$webhook})" : "<fg=red>not pointed here</>: {$answer}");

                continue;
            }
            // Slack's request address lives in the Slack app's settings, which a bot's key can't change.
            $this->components->twoColumnDetail('Slack', "paste {$webhook} as the Request URL under Event Subscriptions and Interactivity in your Slack app");
        }
    }

    public static function webhook(string $url, string $app): string
    {
        return rtrim($url, '/').route('converse.webhook', ['bot' => Chat::bot(), 'connection' => $app], false);
    }

    /** Tells Telegram where to send the bot's messages. Null when it agreed; why not, when it didn't. */
    public static function pointTelegram(string $webhook): ?string
    {
        $settings = (array) config('converse.connections.telegram', []);
        try {
            $answer = Http::asJson()->timeout(15)->post('https://api.telegram.org/bot'.($settings['bot_token'] ?? '').'/setWebhook', [
                'url' => $webhook,
                'secret_token' => (string) ($settings['webhook_secret'] ?? ''),
                'allowed_updates' => self::telegramUpdates(),
            ]);
        } catch (Throwable) {
            return "couldn't reach Telegram";
        }

        return $answer->json('ok') === true ? null : (string) ($answer->json('description') ?? "Telegram answered {$answer->status()}");
    }

    /** What Converse asks Telegram to send, as converse:setup asks it. */
    private static function telegramUpdates(): array
    {
        try {
            return (array) (new ReflectionClassConstant(TelegramDriver::class, 'UPDATES'))->getValue();
        } catch (Throwable) {
            return ['message', 'edited_message', 'channel_post', 'edited_channel_post', 'callback_query', 'message_reaction'];
        }
    }

    private static function cloudflared(): ?string
    {
        $found = (new ExecutableFinder)->find('cloudflared');
        if ($found !== null) {
            return $found;
        }
        // Where its Windows installer puts it, for a terminal opened before PATH learned of it.
        foreach (['C:\\Program Files (x86)\\cloudflared\\cloudflared.exe', 'C:\\Program Files\\cloudflared\\cloudflared.exe'] as $path) {
            if (PHP_OS_FAMILY === 'Windows' && is_file($path)) {
                return $path;
            }
        }

        return null;
    }
}
