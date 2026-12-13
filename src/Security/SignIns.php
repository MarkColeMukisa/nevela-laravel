<?php

namespace Nevela\Laravel\Security;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Nevela\Laravel\Access\Access;
use Nevela\Laravel\Auth\Account;
use Nevela\Laravel\Auth\AuthMail;
use Nevela\Laravel\Auth\Sessions;
use Nevela\Laravel\Auth\Web;
use Nevela\Laravel\Notices\Notice;
use Nevela\Laravel\Notices\Notices;
use Nevela\Laravel\Support\SchemaFacts;

/**
 * Suspicious sign-ins (step 13), after Spatie's laravel-suspicious-login, whose package can't
 * be used here: it listens for a session guard's events and fingerprints devices with a cookie
 * a token API never sets. Its ideas, on what Nevela knows about each sign-in.
 *
 * Every sign-in, by every method, is scored before its session starts, from checks that add up:
 *
 * | Check | Adds |
 * |---|--:|
 * | a browser and system the account has never signed in from | 25 |
 * | a network it has never signed in from (IPv4, or IPv6 by its /64) | 20 |
 * | wrong passwords for it in the last hour, from anywhere: 3 or more / 10 or more | 20 / 35 |
 * | this address got 3 or more different accounts wrong in 10 minutes | 30 |
 * | a script or a headless browser rather than a person's browser or the phone app | 40 |
 *
 * At most 100. Medium from 30 and high from 60 (nevela.security.suspicious), lower for an account
 * holding a role in `roles` (administrators, by default). An account's first sign-in has nothing
 * to compare with, so it is never new anywhere. An app adds checks of its own with check().
 *
 * "monitor" records the scores and tells nobody. "on" tells the person of a medium or high one,
 * by email, in the bell and by push (tell()), with a "That wasn't me" link (answer()), and asks a
 * high one for a code emailed to the account before it is let in (asksForCode()), whether or not
 * the account has two-factor on. A sign-in that began with an emailed code or link has already
 * shown it can read that mailbox, so it isn't asked again.
 */
final class SignIns
{
    public const TABLE = 'nevela_sign_ins';

    /** Where the app's own checks are kept: in the container, so each app (and each test) has its own. */
    private const CHECKS = 'nevela.sign-in-checks';

    /**
     * A check of the app's own, scored with the built-in ones. It is given the account, the
     * request and the method, and answers how much to add (0 for nothing). Its name is what
     * `php nevela security sign-ins` lists as the reason. In a service provider's boot():
     *
     *     SignIns::check('outside-hours', fn ($user, $request) => now()->hour < 6 ? 20 : 0);
     *
     * One that throws adds nothing: a bug in a check mustn't stop people signing in.
     */
    public static function check(string $name, \Closure $check): void
    {
        $checks = app()->bound(self::CHECKS) ? app(self::CHECKS) : [];
        $checks[mb_substr($name, 0, 40)] = $check;
        app()->instance(self::CHECKS, $checks);
    }

    /** Clients that are scripts, not people: headless browsers, HTTP libraries, command-line tools. */
    private const AUTOMATED = '/HeadlessChrome|PhantomJS|Puppeteer|Playwright|Selenium|WebDriver|python-requests|python-urllib|aiohttp|httpx|Scrapy|curl\/|Wget\/|Go-http-client|libwww-perl|Java\/|okhttp\/[0-2]\.|node-fetch|axios\//i';

    public static function ready(): bool
    {
        return self::mode() !== 'off' && SchemaFacts::hasTable(self::TABLE);
    }

    /** "on", "monitor" or "off". Anything else is read as "monitor": a typo must neither switch it off nor start emailing. */
    public static function mode(): string
    {
        $mode = strtolower(trim((string) config('nevela.security.suspicious.mode', 'monitor')));

        return in_array($mode, ['on', 'off'], true) ? $mode : 'monitor';
    }

    /** How long a "That wasn't me" link works. */
    public const ANSWER_DAYS = 7;

    /** The most times one person is told in an hour: someone signing in again and again mustn't flood their inbox. */
    public const TELLS_PER_HOUR = 5;

    /** Another country this soon after the last sign-in can't be the same person travelling. */
    public const HOP_SECONDS = 3600;

    /**
     * How risky this sign-in looks, before it is let in.
     *
     * @return array{user: string, method: string, ip: string|null, network: string|null, browser: string, platform: string, country: string|null, score: int, level: string, reasons: list<string>}
     */
    public static function assess(mixed $user, Request $request, string $method): array
    {
        [$ip, $agent] = Account::caller($request);
        $network = Addresses::of($request);
        [$browser, $platform] = self::device($agent);
        $userId = (string) $user->getAuthIdentifier();
        $country = Geo::country($request);
        $reasons = [];

        // A sign-in that was asked for a code and never gave it doesn't make its device known.
        $before = DB::table(self::TABLE)->where('user_id', $userId)
            ->when(SchemaFacts::hasColumn(self::TABLE, 'step'), fn ($query) => $query->where(fn ($query) => $query->whereNull('step')->orWhere('step', 'passed')));
        if ((clone $before)->exists()) {
            if (! (clone $before)->where('browser', $browser)->where('platform', $platform)->exists()) {
                $reasons['new-device'] = 25;
            }
            if ($network !== null && ! (clone $before)->where('network', $network)->exists()) {
                $reasons['new-network'] = 20;
            }
            if ($country !== null) {
                // Only against sign-ins whose country was known: switching countries on mustn't make everyone new.
                $known = (clone $before)->whereNotNull('country');
                if ((clone $known)->exists() && ! (clone $known)->where('country', $country)->exists()) {
                    $reasons['new-country'] = 20;
                }
                // Another country within the hour: no one travels that fast, so one of the two isn't them.
                $last = (clone $known)->orderByDesc('created_at')->orderByDesc('id')->first(['country', 'created_at']);
                if ($last !== null && $last->country !== $country && Carbon::parse($last->created_at)->gt(now()->subSeconds(self::HOP_SECONDS))) {
                    $reasons['country-hop'] = 30;
                }
            }
        }
        $failures = is_string($user->email ?? null) ? SignInGuard::recentFailures($user->email) : 0;
        if ($failures >= 10) {
            $reasons['many-failures'] = 35;
        } elseif ($failures >= 3) {
            $reasons['recent-failures'] = 20;
        }
        if (SignInGuard::accountsTried($request) >= 3) {
            $reasons['many-accounts'] = 30;
        }
        if (self::automated($agent)) {
            $reasons['automated'] = 40;
        }
        foreach (app()->bound(self::CHECKS) ? app(self::CHECKS) : [] as $name => $check) {
            try {
                $points = (int) $check($user, $request, $method);
            } catch (\Throwable $e) {
                report($e);
                $points = 0;
            }
            if ($points > 0) {
                $reasons[$name] = min(100, $points);
            }
        }

        $score = min(100, array_sum($reasons));
        // From a country the app doesn't serve: as risky as a high one, whatever else it scored.
        $only = self::onlyCountries();
        if ($country !== null && $only !== [] && ! in_array($country, $only, true)) {
            $reasons['outside-countries'] = 0;
            $score = max($score, self::thresholds($user)[1]);
        }

        return [
            'user' => $userId,
            'method' => mb_substr($method, 0, 20),
            'ip' => $ip,
            'network' => $network,
            'browser' => $browser,
            'platform' => $platform,
            'country' => $country,
            'score' => $score,
            'level' => self::level($score, $user),
            'reasons' => array_keys($reasons),
        ];
    }

    /**
     * Keep an assessment, with the session the sign-in began.
     *
     * @param  array{user: string, method: string, ip: string|null, network: string|null, browser: string, platform: string, country: string|null, score: int, level: string, reasons: list<string>}  $verdict
     */
    public static function record(array $verdict, ?string $session, ?string $step = null): string
    {
        // Time-ordered, so the newest of one second is still the last.
        $id = (string) Str::uuid7();
        DB::table(self::TABLE)->insert([
            'id' => $id,
            'user_id' => $verdict['user'],
            'session_id' => $session,
            'method' => $verdict['method'],
            'ip_address' => $verdict['ip'],
            'network' => $verdict['network'],
            'browser' => $verdict['browser'],
            'platform' => $verdict['platform'],
            'country' => $verdict['country'],
            'score' => $verdict['score'],
            'level' => $verdict['level'],
            'reasons' => json_encode($verdict['reasons']),
            'created_at' => now(),
            ...($step !== null && SchemaFacts::hasColumn(self::TABLE, 'step') ? ['step' => $step] : []),
        ]);

        return $id;
    }

    /**
     * Whether this sign-in must give a code emailed to the account before it is let in: a high
     * one, in "on" mode, that didn't itself begin with the mailbox (`$byEmail`).
     */
    public static function asksForCode(array $verdict, bool $byEmail): bool
    {
        return ! $byEmail && self::mode() === 'on' && $verdict['level'] === 'high';
    }

    /** A sign-in that was asked for a code gave it: it is let in, with its session. */
    public static function passed(string $id, ?string $session): void
    {
        DB::table(self::TABLE)->where('id', $id)->update([
            'session_id' => $session,
            ...(SchemaFacts::hasColumn(self::TABLE, 'step') ? ['step' => 'passed'] : []),
        ]);
    }

    /**
     * Email the code a high-risk sign-in is asked for. The email is also the warning: whoever
     * got this far knows the password, or holds the Google or GitHub account, or the passkey.
     *
     * @param  array{browser: string, platform: string, ip: string|null, country: string|null}  $seen
     */
    public static function sendCode(mixed $user, string $code, string $method, array $seen): void
    {
        $with = match ($method) {
            'password' => ' with your password',
            'passkey' => ' with a passkey',
            'google' => ' with your Google account',
            'github' => ' with your GitHub account',
            default => '',
        };
        $lines = [
            'Someone is signing in to your '.AuthMail::app()." account{$with}, using {$seen['browser']} on {$seen['platform']}, ".self::where($seen).". It doesn't look like your usual sign-in, so we're asking for a code first.",
            "If it's you, your code is {$code}. It expires in 10 minutes.",
            $method === 'password'
                ? "If it isn't you, don't share this code with anyone, and choose a new password: whoever is signing in knows yours."
                : "If it isn't you, don't share this code with anyone.",
        ];
        $action = $method === 'password' && Web::exists() ? ['Choose a new password', Web::urlFor(Account::staff($user), '/forgot-password')] : null;
        AuthMail::send($user->email, 'Is this you signing in to '.AuthMail::app().'?', $lines, $action, $code);
    }

    /**
     * Tell the person about a medium or high sign-in, in "on" mode: an email, and a notice in the
     * bell that is a push too. Both carry a "That wasn't me" link. The email goes to the account's
     * own address, which is what makes the link safe to act on: the bell is seen by whoever is
     * signed in, the intruder included, so the link ends that sign-in and emails a way to choose
     * a new password, and never hands a reset to whoever pressed it.
     *
     * @param  array{user: string, method: string, ip: string|null, network: string|null, browser: string, platform: string, country: string|null, score: int, level: string, reasons: list<string>}  $verdict
     */
    public static function tell(mixed $user, array $verdict, string $id): bool
    {
        if (self::mode() !== 'on' || $verdict['level'] === 'low' || ! is_string($user->email ?? null)) {
            return false;
        }
        $limit = 'nevela-signin-told:'.$verdict['user'];
        if (RateLimiter::tooManyAttempts($limit, self::TELLS_PER_HOUR)) {
            return false;
        }
        RateLimiter::hit($limit, 3600);

        $token = Str::random(48);
        DB::table(self::TABLE)->where('id', $id)->update(['answer_hash' => hash('sha256', $token), 'told_at' => now()]);
        $where = self::where($verdict);
        $when = now()->utc()->format('j F Y, H:i').' UTC';
        $path = '/not-me?'.http_build_query(['token' => $token]);

        $lines = ["Someone signed in to your ".AuthMail::app()." account from {$verdict['browser']} on {$verdict['platform']}, {$where}, on {$when}."];
        if (Web::exists()) {
            $lines[] = "If that was you, there's nothing to do. If it wasn't, choose That wasn't me: that sign-in ends, and we email you a way to choose a new password.";
            $action = ["That wasn't me", Web::urlFor(Account::staff($user), $path)];
        } else {
            $lines[] = "If that was you, there's nothing to do. If it wasn't, open the app's notifications and choose That wasn't me, then choose a new password.";
            $action = null;
        }
        AuthMail::send($user->email, 'A new sign-in to your '.AuthMail::app().' account', $lines, $action);
        Notices::send($user, new Notice(
            "A new sign-in from {$verdict['browser']} on {$verdict['platform']}",
            body: ucfirst($where).", on {$when}. If it wasn't you, choose this.",
            url: $path,
            tone: 'warning',
            kind: 'account.sign-in',
        ));

        return true;
    }

    /**
     * The sign-in a "That wasn't me" link is about, or null for a link that is wrong or too old.
     *
     * @return array{id: string, user: string, session: string|null, at: string, device: string, address: string|null, country: string|null, method: string, answered: bool, ended: bool}|null
     */
    public static function byAnswer(string $token): ?array
    {
        if ($token === '' || ! SchemaFacts::hasTable(self::TABLE)) {
            return null;
        }
        $row = DB::table(self::TABLE)->where('answer_hash', hash('sha256', $token))
            ->where('created_at', '>=', now()->subDays(self::ANSWER_DAYS))->first();
        if ($row === null) {
            return null;
        }
        $session = $row->session_id === null ? null : DB::table(Sessions::TABLE)->where('id', $row->session_id)->first();

        return [
            'id' => (string) $row->id,
            'user' => (string) $row->user_id,
            'session' => $row->session_id,
            'at' => Carbon::parse($row->created_at)->toAtomString(),
            'device' => $row->browser.' on '.$row->platform,
            'address' => $row->ip_address,
            'country' => $row->country,
            'method' => $row->method,
            'answered' => $row->answered_at !== null,
            'ended' => $session === null || $session->revoked_at !== null,
        ];
    }

    /** "That wasn't me": that sign-in ends. Returns false when it had already been answered. */
    public static function answer(array $signIn): bool
    {
        $marked = DB::table(self::TABLE)->where('id', $signIn['id'])->whereNull('answered_at')->update(['answered_at' => now()]);
        if ($signIn['session'] !== null && Sessions::ready()) {
            Sessions::revoke((string) $signIn['session']);
        }

        return $marked > 0;
    }

    /** "from 203.0.113.7 in Kenya", as much of it as is known. */
    public static function where(array $verdict): string
    {
        $where = $verdict['ip'] !== null ? "from {$verdict['ip']}" : 'from an address we could not see';

        return $verdict['country'] !== null ? "{$where} in ".Geo::name((string) $verdict['country']) : $where;
    }

    /**
     * The only countries the app serves, from security.countries.only: a sign-in from anywhere
     * else counts as high. Empty: every country.
     *
     * @return list<string>
     */
    public static function onlyCountries(): array
    {
        $only = config('nevela.security.countries.only', []);
        $only = is_string($only) ? explode(',', $only) : (array) $only;

        return array_values(array_unique(array_filter(array_map(fn ($code) => strtoupper(trim((string) $code)), $only), fn ($code) => preg_match('/^[A-Z]{2}$/', $code) === 1)));
    }

    /** Low, medium or high, by the account's roles when it is given. */
    public static function level(int $score, mixed $user = null): string
    {
        [$medium, $high] = self::thresholds($user);

        return match (true) {
            $score >= $high => 'high',
            $score >= $medium => 'medium',
            default => 'low',
        };
    }

    /**
     * Where medium and high start for this account: the defaults, or the strictest of its roles'.
     *
     * @return array{0: int, 1: int}
     */
    public static function thresholds(mixed $user = null): array
    {
        $medium = (int) config('nevela.security.suspicious.medium_from', 30);
        $high = (int) config('nevela.security.suspicious.high_from', 60);
        $byRole = config('nevela.security.suspicious.roles', []);
        if ($user === null || ! is_array($byRole) || $byRole === [] || ! Access::ready()) {
            return [$medium, $high];
        }
        $held = Access::rolesOf($user)->pluck('name')->map(fn ($name) => strtoupper((string) $name))->all();
        foreach ($byRole as $role => $levels) {
            if (is_array($levels) && in_array(strtoupper((string) $role), $held, true)) {
                $medium = min($medium, (int) ($levels['medium_from'] ?? $medium));
                $high = min($high, (int) ($levels['high_from'] ?? $high));
            }
        }

        return [$medium, $high];
    }

    /**
     * The newest sign-ins, the riskiest first when asked, for `php nevela security sign-ins`.
     *
     * @return list<array<string, mixed>>
     */
    public static function recent(int $days = 7, ?string $level = null, int $limit = 100): array
    {
        $levels = match ($level) {
            'high' => ['high'],
            'medium' => ['medium', 'high'],
            default => null,
        };

        $rows = DB::table(self::TABLE)
            ->where('created_at', '>=', now()->subDays($days))
            ->when($levels !== null, fn ($query) => $query->whereIn('level', $levels))
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get();
        // Looked up apart, not joined: a user id is text here and may be a number in users.
        $emails = Account::model()::query()->whereIn('id', $rows->pluck('user_id')->unique()->values()->all())
            ->pluck('email', 'id')->mapWithKeys(fn ($email, $id) => [(string) $id => $email]);

        return $rows->map(fn ($row) => [
                'at' => Carbon::parse($row->created_at)->toAtomString(),
                'email' => $emails[$row->user_id] ?? null,
                'method' => $row->method,
                'device' => trim($row->browser.' on '.$row->platform),
                'address' => $row->ip_address,
                'country' => $row->country,
                'score' => (int) $row->score,
                'level' => $row->level,
                'reasons' => json_decode((string) $row->reasons, true) ?: [],
                'step' => $row->step ?? null,
            ])->all();
    }

    /** Sign-ins older than keep_days, removed in the nightly run. */
    public static function prune(): int
    {
        if (! SchemaFacts::hasTable(self::TABLE)) {
            return 0;
        }
        $days = max(1, (int) config('nevela.security.suspicious.keep_days', 180));

        return DB::table(self::TABLE)->where('created_at', '<', now()->subDays($days))->delete();
    }

    /**
     * A browser and a system by family, never by version: "Chrome" on "Windows". The phone app
     * is "App" on "iOS" or "Android".
     *
     * @return array{0: string, 1: string}
     */
    public static function device(?string $agent): array
    {
        $agent = (string) $agent;
        $browser = match (true) {
            $agent === '' => 'Unknown',
            (bool) preg_match('/Edg(e|A|iOS)?\//', $agent) => 'Edge',
            (bool) preg_match('/OPR\/|Opera/', $agent) => 'Opera',
            str_contains($agent, 'SamsungBrowser') => 'Samsung Internet',
            (bool) preg_match('/Firefox\/|FxiOS/', $agent) => 'Firefox',
            (bool) preg_match('/Chrome\/|CriOS|Chromium/', $agent) => 'Chrome',
            (bool) preg_match('/Version\/[\d.]+.*Safari\//', $agent) => 'Safari',
            (bool) preg_match('/okhttp|CFNetwork|Expo|Dalvik/i', $agent) => 'App',
            default => 'Other',
        };
        $platform = match (true) {
            $agent === '' => 'Unknown',
            str_contains($agent, 'Windows') => 'Windows',
            (bool) preg_match('/iPhone|iPad|iPod|iOS|CFNetwork|Darwin/', $agent) && ! str_contains($agent, 'Macintosh') => 'iOS',
            (bool) preg_match('/Android|okhttp|Dalvik/i', $agent) => 'Android',
            (bool) preg_match('/Macintosh|Mac OS X/', $agent) => 'macOS',
            str_contains($agent, 'CrOS') => 'ChromeOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => 'Other',
        };

        return [$browser, $platform];
    }

    /** A script rather than a person: no browser named at all, or a tool that says what it is. */
    public static function automated(?string $agent): bool
    {
        $agent = trim((string) $agent);

        return $agent === '' || (bool) preg_match(self::AUTOMATED, $agent);
    }
}
