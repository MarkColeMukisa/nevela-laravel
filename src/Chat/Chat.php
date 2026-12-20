<?php

namespace Nevela\Laravel\Chat;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Laravel\Converse\Ai\Tools\AddReaction;
use Laravel\Converse\Ai\Tools\DeleteMessage;
use Laravel\Converse\Ai\Tools\DownloadAttachment;
use Laravel\Converse\Ai\Tools\EditCard;
use Laravel\Converse\Ai\Tools\EditMessage;
use Laravel\Converse\Ai\Tools\GetChannel;
use Laravel\Converse\Ai\Tools\GetUser;
use Laravel\Converse\Ai\Tools\ListMessages;
use Laravel\Converse\Ai\Tools\ListUsers;
use Laravel\Converse\Ai\Tools\RemoveReaction;
use Laravel\Converse\Ai\Tools\SendCard;
use Laravel\Converse\Ai\Tools\SendMessage;
use Laravel\Converse\Ai\Tools\Subscribe;
use Laravel\Converse\Ai\Tools\Unsubscribe;
use Laravel\Converse\Ai\Tools\UpdateStatus;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Events\AccountLinked;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Models\LinkedAccount;
use Laravel\Converse\Thread;
use Nevela\Laravel\Assistant\Assistant;
use Nevela\Laravel\Auth\AuthMail;
use Nevela\Laravel\Support\SchemaFacts;

/**
 * The assistant in chat apps: staff ask it in Slack or Telegram, as they would in the dashboard.
 * Built on laravel/converse, which takes each app's messages at /converse/{bot}/{app} and
 * answers them on the queue.
 *
 * Each person connects their own chat account under Account → Chat apps, with a code made
 * there; it acts as them from then on, with what they may see and do, and every change waits
 * for their yes in the chat. Only staff, and only in direct messages unless channels are
 * allowed (a reply in a channel is read by everyone in it).
 *
 * An app is listened to once its keys are set (SLACK_BOT_TOKEN and SLACK_WEBHOOK_SECRET;
 * TELEGRAM_BOT_TOKEN, TELEGRAM_BOT_USERNAME and TELEGRAM_WEBHOOK_SECRET): without its secret,
 * anyone could send it messages that claim to be from someone else.
 */
final class Chat
{
    /** Each app, its name, and the variables it needs. */
    public const APPS = [
        'slack' => ['label' => 'Slack', 'keys' => ['bot_token' => 'SLACK_BOT_TOKEN', 'webhook_secret' => 'SLACK_WEBHOOK_SECRET']],
        'telegram' => ['label' => 'Telegram', 'keys' => ['bot_token' => 'TELEGRAM_BOT_TOKEN', 'bot_username' => 'TELEGRAM_BOT_USERNAME', 'webhook_secret' => 'TELEGRAM_WEBHOOK_SECRET']],
    ];

    /** Converse's own tools, which the assistant isn't given: they read and post in other channels, beyond the person's own chat. */
    private const CONVERSE_TOOLS = [
        SendMessage::class, EditMessage::class, DeleteMessage::class, UpdateStatus::class,
        SendCard::class, EditCard::class,
        AddReaction::class, RemoveReaction::class,
        Subscribe::class, Unsubscribe::class,
        ListMessages::class, ListUsers::class, GetUser::class, GetChannel::class, DownloadAttachment::class,
    ];

    public const TABLES = ['converse_threads', 'converse_messages', 'converse_linked_accounts'];

    public static function enabled(): bool
    {
        return (bool) config('nevela.chat.enabled', true) && Assistant::enabled();
    }

    /** On, and the assistant's tables and Converse's there. */
    public static function ready(): bool
    {
        if (! self::enabled() || ! Assistant::ready()) {
            return false;
        }
        foreach (self::TABLES as $table) {
            if (! SchemaFacts::hasTable($table)) {
                return false;
            }
        }

        return true;
    }

    /** The bot's name, in its addresses: /converse/{bot}/telegram. */
    public static function bot(): string
    {
        return (string) config('nevela.chat.bot', 'assistant');
    }

    public static function label(string $app): string
    {
        return self::APPS[$app]['label'] ?? ucfirst($app);
    }

    /** Whether all of an app's keys are set (only whether, never what they are). */
    public static function configured(string $app): bool
    {
        if (! isset(self::APPS[$app])) {
            return false;
        }
        foreach (array_keys(self::APPS[$app]['keys']) as $key) {
            if (! filled(config("converse.connections.{$app}.{$key}"))) {
                return false;
            }
        }

        return true;
    }

    /** The variables an app needs that aren't set yet. @return list<string> */
    public static function missing(string $app): array
    {
        return array_values(array_filter(
            self::APPS[$app]['keys'] ?? [],
            fn (string $variable, string $key) => ! filled(config("converse.connections.{$app}.{$key}")),
            ARRAY_FILTER_USE_BOTH,
        ));
    }

    /** Where an app sends its messages. */
    public static function webhook(string $app): string
    {
        return rtrim((string) config('app.url'), '/').'/converse/'.self::bot()."/{$app}";
    }

    /** Whether the assistant answers in channels and groups, not only in direct messages (NEVELA_CHAT_CHANNELS). */
    public static function channels(): bool
    {
        return (bool) config('nevela.chat.channels', false);
    }

    /**
     * The bot, on the apps that are set up. In Converse's own commands it is on every app, so
     * `php artisan converse:setup telegram` finds it before the keys are in .env. Called again,
     * it adds the apps set up since.
     */
    public static function register(): void
    {
        if (! self::enabled() || ! class_exists(Converse::class)) {
            return;
        }
        $settingUp = app()->runningInConsole() && str_starts_with((string) ($_SERVER['argv'][1] ?? ''), 'converse:');
        $apps = array_values(array_filter(array_keys(self::APPS), fn (string $app) => self::configured($app) || $settingUp));
        $registrar = app(BotRegistrar::class);
        if ($registrar->has(self::bot())) {
            if ($apps !== []) {
                $registrar->get(self::bot())->connection($apps);
            }

            return;
        }
        if ($apps === []) {
            return;
        }

        Converse::agent(self::bot(), fn (Message $message, Thread $thread) => new Assistant(
            Assistant::writesAllowed(),
            self::label($thread->connection()),
            $message->account(),
        ))
            ->connections($apps)
            ->middleware(OnlyConnectedStaff::class)
            ->withoutTools(self::CONVERSE_TOOLS)
            ->unsubscribeFromMentions();
    }

    /**
     * The person's connected chat accounts, by app.
     *
     * @return array<string, array{name: ?string, username: ?string, linkedAt: ?string}>
     */
    public static function links(Model $person): array
    {
        $found = [];
        foreach (self::mine($person)->get() as $linked) {
            $user = (array) ($linked->external_user ?? []);
            $found[(string) $linked->connection] = [
                'name' => isset($user['name']) ? (string) $user['name'] : null,
                'username' => isset($user['username']) ? (string) $user['username'] : null,
                'linkedAt' => $linked->created_at?->toIso8601String(),
            ];
        }

        return $found;
    }

    /** Disconnect the person's account on an app. Whether there was one. */
    public static function unlink(Model $person, string $app): bool
    {
        return self::mine($person)->where('connection', $app)->delete() > 0;
    }

    /**
     * Every chat account of the person's stops acting as them: when their account is put right
     * (a new password, "that wasn't me"), as their agent keys end. Whoever is being kept out
     * may have connected one.
     */
    public static function unlinkAll(Model $person): int
    {
        return class_exists(LinkedAccount::class) && SchemaFacts::hasTable('converse_linked_accounts') ? self::mine($person)->delete() : 0;
    }

    /**
     * An account removed for good: its chat accounts, and its direct-message conversations with
     * the assistant, which hold what it saw. Channels are other people's too: they go when
     * Converse prunes them, after its retention (CONVERSE_STORAGE_RETENTION, 60 days).
     */
    public static function forget(Model $person): void
    {
        if (! class_exists(LinkedAccount::class) || ! SchemaFacts::hasTable('converse_linked_accounts')) {
            return;
        }
        $conversations = (string) config('ai.conversations.tables.conversations', 'agent_conversations');
        $messages = (string) config('ai.conversations.tables.messages', 'agent_conversation_messages');
        foreach (self::mine($person)->get(['connection', 'external_id']) as $linked) {
            $threads = DB::table('converse_threads')
                ->where('connection', $linked->connection)
                ->where('type', 'direct_message')
                ->whereExists(fn ($query) => $query->from('converse_messages')
                    ->whereColumn('converse_messages.thread_id', 'converse_threads.id')
                    ->where('converse_messages.external_user->id', (string) $linked->external_id));
            $agentConversations = (clone $threads)->whereNotNull('agent_conversation_id')->pluck('agent_conversation_id');
            if ($agentConversations->isNotEmpty() && SchemaFacts::hasTable($conversations)) {
                DB::table($messages)->whereIn('conversation_id', $agentConversations)->delete();
                DB::table($conversations)->whereIn('id', $agentConversations)->delete();
            }
            $ids = $threads->pluck('id');
            DB::table('converse_messages')->whereIn('thread_id', $ids)->delete();
            DB::table('converse_threads')->whereIn('id', $ids)->delete();
        }
        self::mine($person)->delete();
    }

    /** Told by email when a chat account is connected to theirs, as when an agent key is made: if it wasn't them, they know where to end it. */
    public static function linked(AccountLinked $event): void
    {
        $person = $event->account();
        $email = $person->getAttribute('email');
        if (! is_string($email) || $email === '') {
            return;
        }
        $app = self::label((string) $event->linkedAccount()->connection);
        AuthMail::send($email, "A {$app} account was connected to your ".AuthMail::app().' account', [
            "A {$app} account was just connected to your account. The assistant there acts as you: it sees what you see".(Assistant::writesAllowed() ? ', and makes changes you approve in the chat.' : '.'),
            "If that wasn't you, disconnect it under Account → Chat apps, and change your password.",
        ]);
    }

    /** @return Builder<LinkedAccount> */
    private static function mine(Model $person): Builder
    {
        return LinkedAccount::query()
            ->where('account_type', $person->getMorphClass())
            ->where('account_id', $person->getKey());
    }
}
