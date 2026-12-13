<?php

namespace Nevela\Laravel\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Nevela\Laravel\Access\Access;
use Nevela\Laravel\Access\ClosedAccounts;
use Nevela\Laravel\Auth\Sessions;
use Nevela\Laravel\Auth\Social;
use Nevela\Laravel\Auth\Web;
use Nevela\Laravel\Forms\FormGuard;
use Nevela\Laravel\Nevela;
use Nevela\Laravel\Security\Geo;
use Nevela\Laravel\Support\DashboardState;
use Nevela\Laravel\Support\Frontends;
use Nevela\Laravel\Support\PublishedConfig;
use Nevela\Laravel\Support\Releases;
use Throwable;

final class StatusCommand extends Command
{
    protected $signature = 'nevela:status';

    protected $description = 'Check the app: versions, the database, migrations, users, resources and the dashboard';

    public function handle(): int
    {
        $problems = 0;
        $row = fn (string $label, string $value) => $this->components->twoColumnDetail($label, $value);
        $bad = function (string $text) use (&$problems): string {
            $problems++;

            return "<fg=red>{$text}</>";
        };

        $this->newLine();
        $latest = Releases::latest();
        $row('Nevela', Nevela::VERSION.match (true) {
            $latest === null => ' <fg=gray>(couldn\'t check for a newer one)</>',
            version_compare($latest, Nevela::VERSION, '>') => " <fg=yellow>({$latest} is out: php nevela upgrade)</>",
            default => ' <fg=green>(latest)</>',
        });
        $row('Laravel / PHP', app()->version().' / '.(version_compare(PHP_VERSION, Nevela::PHP_MINIMUM, '>=')
            ? PHP_VERSION
            : $bad(PHP_VERSION.': Nevela runs on PHP '.substr(Nevela::PHP_MINIMUM, 0, 3).' or newer')));

        // --- database ---
        try {
            $connection = DB::connection();
            $connection->getPdo();
            $name = $connection->getDatabaseName();
            $row('Database', $connection->getDriverName().($name ? ' · '.str_replace(base_path().DIRECTORY_SEPARATOR, '', (string) $name) : ''));

            $migrator = app('migrator');
            if (! $migrator->repositoryExists()) {
                $row('Migrations', $bad('none have run: php nevela migrate'));
            } else {
                $ran = $migrator->getRepository()->getRan();
                $files = array_keys($migrator->getMigrationFiles([...$migrator->paths(), database_path('migrations')]));
                $pending = array_values(array_diff($files, $ran));
                $row('Migrations', count($ran).' ran, '.($pending === []
                    ? '<fg=green>none pending</>'
                    : $bad(count($pending).' pending: php nevela migrate')));
                foreach ($pending as $migration) {
                    $this->line("    <fg=gray>pending</> {$migration}");
                }
            }

            $model = config('auth.providers.users.model');
            if (is_string($model) && class_exists($model)) {
                try {
                    // A closed account is kept, and can't sign in.
                    $users = ClosedAccounts::open()->count();
                    $closed = ClosedAccounts::closed()->count();
                    $row('Users who can sign in', ($users > 0 ? (string) $users : $bad('none: php nevela user')).($closed > 0 ? " <fg=gray>and {$closed} deleted, kept to restore</>" : ''));
                    // Someone has to be able to manage the rest. "Is there an admin at all?" in one look.
                    if ($users > 0 && Access::ready()) {
                        $admins = Access::administratorEmails();
                        $row('Administrators', $admins === []
                            ? $bad('none can sign in: php nevela user --role=ADMIN owner@example.com')
                            : implode(', ', array_slice($admins, 0, 3)).(count($admins) > 3 ? ' <fg=gray>and '.(count($admins) - 3).' more</>' : ''));
                    }
                } catch (Throwable) {
                    $row('Users who can sign in', $bad('the users table is missing: php nevela migrate'));
                }
            }
        } catch (Throwable $e) {
            $row('Database', $bad('can\'t connect: '.str($e->getMessage())->limit(90)));
        }

        // --- resources ---
        try {
            $resources = Nevela::all();
        } catch (Throwable $e) {
            $resources = [];
            $row('Resources', $bad('a descriptor can\'t be read: '.str($e->getMessage())->limit(90)));
        }
        if ($resources === []) {
            $row('Resources', '<fg=gray>none yet: php nevela resource Product --fields="name:string"</>');
        }
        foreach ($resources as $resource) {
            try {
                // What is in the trash is still in the table, and isn't one of the records.
                $trashed = Schema::hasColumn($resource->table, 'deleted_at') ? DB::table($resource->table)->whereNotNull('deleted_at')->count() : 0;
                $records = DB::table($resource->table)->count() - $trashed;
                $row("Resource: {$resource->name}", number_format($records).' records'.($trashed > 0 ? ' <fg=gray>and '.number_format($trashed).' in the trash</>' : ''));
            } catch (Throwable) {
                $row("Resource: {$resource->name}", $bad("the {$resource->table} table is missing: php nevela migrate"));
            }
        }

        // --- public forms ---
        // A form that asks for the robot check can only make it with the secret key.
        $checked = array_map(fn ($r) => $r->name, array_values(array_filter($resources, fn ($r) => $r->public?->protect['turnstile'] ?? false)));
        if ($checked !== []) {
            $forms = implode(', ', $checked);
            $row('Robot check (Turnstile)', match (true) {
                FormGuard::robotCheck() === 'on' => "on for {$forms}, solved on ".implode(', ', FormGuard::hostnames()),
                FormGuard::secret() === '' && app()->environment('production') => $bad("TURNSTILE_SECRET_KEY is not set, so the form for {$forms} answers 503 to everyone"),
                FormGuard::secret() === '' => "<fg=yellow>skipped: TURNSTILE_SECRET_KEY is not set, so nothing checks {$forms}. Set it before going live.</>",
                default => $bad("no site to accept a check from, so the form for {$forms} answers 503 to everyone: set NEVELA_WEB_URL to the site's address, or TURNSTILE_HOSTNAMES"),
            });
        }

        // --- social sign-in ---
        if (Social::enabled()) {
            $missing = array_values(array_filter(array_keys(Social::PROVIDERS), fn (string $provider) => ! Social::configured($provider)));
            $row('Social sign-in', Social::available() === []
                ? '<fg=yellow>switched on, and no provider has its keys: set GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET, or GitHub\'s</>'
                : 'on: '.implode(', ', array_map(fn (string $provider) => Social::LABELS[$provider], Social::available()))
                    .($missing === [] ? '' : ' <fg=gray>('.implode(', ', array_map(fn (string $provider) => Social::LABELS[$provider], $missing)).' has no keys)</>'));
        } else {
            $row('Social sign-in', '<fg=gray>off (SOCIAL_AUTH_ENABLED)</>');
        }

        // --- how long a sign-in lasts ---
        $length = fn (?int $minutes) => $minutes === null ? 'never' : ($minutes % 1440 === 0 ? ($minutes / 1440).' day'.($minutes === 1440 ? '' : 's') : ($minutes % 60 === 0 ? ($minutes / 60).' h' : "{$minutes} min"));
        if (! Sessions::ready()) {
            // Tokens are plain Sanctum ones until then, held to the idle and absolute limits only.
            $row('Sign-ins', 'end after '.$length(Sessions::idleMinutes()).' unused, '.$length(Sessions::absoluteMinutes()).' at most <fg=yellow>(no short tokens or refresh until: php artisan migrate)</>');
        } else {
            $row('Sign-ins', Sessions::accessMinutes().'-minute tokens, end after '.$length(Sessions::idleMinutes()).' unused, '.$length(Sessions::absoluteMinutes()).' at most');
        }

        // --- where sign-ins come from (Security\Geo) ---
        $database = Geo::path();
        if (is_file($database)) {
            $days = (int) floor((time() - (int) filemtime($database)) / 86400);
            $row('Countries', $days > 30
                ? "<fg=yellow>GeoLite2 database, {$days} days old (php artisan nevela:countries; the scheduler does it twice a week)</>"
                : 'GeoLite2 database, updated '.($days === 0 ? 'today' : "{$days} day".($days === 1 ? '' : 's').' ago'));
        } elseif (Geo::canFetch()) {
            $row('Countries', '<fg=yellow>no database yet: php artisan nevela:countries</>');
        } elseif (Geo::source() === 'header') {
            $row('Countries', '<fg=gray>'.config('nevela.security.countries.header').' header only (MAXMIND_LICENSE_KEY for a database)</>');
        } else {
            $row('Countries', '<fg=gray>off</>');
        }

        // --- the app's own config/nevela.php ---
        // Settings added since it was published have the package's values. Say which, for
        // whoever looks for one there and doesn't find it.
        if (($missing = PublishedConfig::missingFromApp()) !== []) {
            $row('config/nevela.php', '<fg=yellow>has no '.PublishedConfig::describe($missing).', so the defaults apply</>');
        }

        // --- dashboard ---
        $web = config('nevela.web_path');
        $hasWeb = $web && is_dir($web);
        // The staff's admin app, in the triple tier, beside the site or (an internal tool) alone.
        $admin = config('nevela.admin_path');
        $admin = is_string($admin) && $admin !== '' && Frontends::isNextApp($admin) ? $admin : null;
        if ($admin !== null) {
            $adminState = DashboardState::read($admin);
            $row('Admin', $adminState->template !== null ? "template {$adminState->template}" : '<fg=gray>template version not recorded</>');
        }
        if (! $hasWeb && $admin === null) {
            $row('Dashboard', Web::exists() ? '<fg=gray>not found at nevela.web_path</>' : 'none: an API and a mobile app (NEVELA_DASHBOARD=false)');
        } elseif ($hasWeb) {
            $state = DashboardState::read($web);
            $row($state->app === 'site' ? 'Site' : 'Dashboard', $state->template !== null ? "template {$state->template}" : '<fg=gray>template version not recorded</>');

            // What this app has made its own. An update leaves every one of these alone.
            $changes = $state->yourChanges($web);
            if ($changes === null) {
                $row('Your dashboard changes', '<fg=gray>not tracked yet: php nevela upgrade records them</>');
            } else {
                $count = count($changes['changed']) + count($changes['deleted']);
                $row('Your dashboard changes', $count === 0 ? 'none' : "{$count} file(s), kept on every update");
                if ($this->output->isVerbose()) {
                    foreach ($changes['changed'] as $path) {
                        $this->line("    <fg=gray>changed</> {$path}");
                    }
                    foreach ($changes['deleted'] as $path) {
                        $this->line("    <fg=gray>deleted</> {$path}");
                    }
                } elseif ($count > 0) {
                    $this->line('    <fg=gray>php nevela status -v lists them</>');
                }
            }
            if ($last = end($state->history)) {
                $row('Last dashboard update', "{$last['from']} → {$last['to']} on ".substr((string) ($last['at'] ?? ''), 0, 10));
            }
            // packages/shared is reached only with the project as the build's root (next.config.ts, from 0.37).
            if (is_dir(dirname((string) realpath($web), 2).'/packages/shared') && ! UpdateCommand::setsRoot((string) @file_get_contents("{$web}/next.config.ts"))) {
                $row('Shared folder', $bad('apps/web/next.config.ts builds without the project as its root, so "@shared/…" can\'t be imported. Add turbopack: { root } and outputFileTracingRoot: https://nevela-docs.vercel.app/guides/updating/#the-shared-folder'));
            }
        }

        // --- the API, as what talks to it sees it ---
        // `php nevela dev` may have put the API on another port and told the dashboard (or the
        // mobile app) so, which is fine. Look for this app wherever it is running before judging.
        $mobile = DevCommand::mobilePath();
        if ($hasWeb || $admin !== null || $mobile !== null) {
            $url = $hasWeb ? self::apiUrl($web) : ($admin !== null ? self::apiUrl($admin) : self::mobileApiUrl($mobile));
            $who = self::whoAnswers($url);
            $running = $who === 'this' ? $url : self::findRunning();

            if ($who === 'this') {
                $row('API', "{$url} <fg=green>(running, and it is this app)</>");
            } elseif ($running !== null) {
                $row('API', "{$running} <fg=green>(running, and it is this app)</>");
                $row('', '<fg=gray>'.parse_url($url, PHP_URL_PORT).' belongs to another program; php nevela dev chose a free port</>');
            } elseif ($who === 'nobody') {
                $row('API', '<fg=gray>not running: php nevela dev</>');
            } else {
                $row('API', $bad("{$url} is answered by ".($who === 'nevela' ? 'another Nevela app' : 'another program').', not this app'));
                $row('', '<fg=gray>start with php nevela dev, which picks a free port and tells the dashboard</>');
            }
        }
        if (app()->isProduction()) {
            $row('On a server', '<fg=gray>php artisan nevela:deploy:check also checks the scheduler, the queue worker, mail and the dashboard</>');
        }
        $this->newLine();

        if ($problems > 0) {
            $this->components->warn($problems === 1 ? 'One thing needs attention, marked in red above.' : "{$problems} things need attention, marked in red above.");

            return self::FAILURE;
        }
        $this->components->info('Everything looks right.');

        return self::SUCCESS;
    }

    /** Where the dashboard is told the API is: NEVELA_API_URL in its .env.local, else the default. */
    public static function apiUrl(string $web): string
    {
        $env = (string) @file_get_contents(rtrim($web, '/\\').'/.env.local');
        if (preg_match('/^\s*NEVELA_API_URL\s*=\s*["\']?([^"\'\r\n#]+)/m', $env, $m)) {
            return rtrim(trim($m[1]), '/');
        }

        return 'http://127.0.0.1:8000/api';
    }

    /** Where the mobile app looks for the API: the port `nevela dev` wrote to its .env.local, on this computer. */
    public static function mobileApiUrl(string $mobile): string
    {
        $env = (string) @file_get_contents(rtrim($mobile, '/\\').'/.env.local');
        $port = preg_match('/^\s*EXPO_PUBLIC_API_PORT\s*=\s*["\']?(\d+)/m', $env, $m) ? $m[1] : '8000';

        return "http://127.0.0.1:{$port}/api";
    }

    /** Who answers at an API address: 'this' app, another 'nevela' app, some 'other' program, or 'nobody'. */
    public static function whoAnswers(string $url): string
    {
        try {
            $response = Http::timeout(3)->acceptJson()->get($url.'/_nevela/ping');
        } catch (Throwable) {
            return 'nobody';
        }
        if ($response->json('app') === Nevela::fingerprint()) {
            return 'this';
        }

        return $response->json('nevela') !== null ? 'nevela' : 'other';
    }

    /** This app's API on one of the ports `php nevela dev` would use, or null if it isn't running. */
    private static function findRunning(): ?string
    {
        $prefix = trim((string) config('nevela.prefix', 'api'), '/');
        for ($port = 8000; $port < 8020; $port++) {
            $socket = @fsockopen('127.0.0.1', $port, $code, $message, 0.15);
            if ($socket === false) {
                continue;
            }
            fclose($socket);
            $url = "http://127.0.0.1:{$port}".($prefix === '' ? '' : "/{$prefix}");
            if (self::whoAnswers($url) === 'this') {
                return $url;
            }
        }

        return null;
    }
}
