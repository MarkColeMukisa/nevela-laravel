<?php

namespace Nevela\Laravel\Security;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Nevela\Laravel\Auth\Account;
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
 * At most 100. Medium from 30 and high from 60 (nevela.security.suspicious). An account's first
 * sign-in has nothing to compare with, so it is never new anywhere.
 *
 * In "monitor" mode, the only one so far, scores are recorded and nobody is told or stopped.
 */
final class SignIns
{
    public const TABLE = 'nevela_sign_ins';

    /** Clients that are scripts, not people: headless browsers, HTTP libraries, command-line tools. */
    private const AUTOMATED = '/HeadlessChrome|PhantomJS|Puppeteer|Playwright|Selenium|WebDriver|python-requests|python-urllib|aiohttp|httpx|Scrapy|curl\/|Wget\/|Go-http-client|libwww-perl|Java\/|okhttp\/[0-2]\.|node-fetch|axios\//i';

    public static function ready(): bool
    {
        return self::mode() !== 'off' && SchemaFacts::hasTable(self::TABLE);
    }

    /** "monitor" or "off". Anything else is read as "monitor": a typo must not switch it off. */
    public static function mode(): string
    {
        return strtolower(trim((string) config('nevela.security.suspicious.mode', 'monitor'))) === 'off' ? 'off' : 'monitor';
    }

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
        $reasons = [];

        $before = DB::table(self::TABLE)->where('user_id', $userId);
        if ((clone $before)->exists()) {
            if (! (clone $before)->where('browser', $browser)->where('platform', $platform)->exists()) {
                $reasons['new-device'] = 25;
            }
            if ($network !== null && ! (clone $before)->where('network', $network)->exists()) {
                $reasons['new-network'] = 20;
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

        $score = min(100, array_sum($reasons));

        return [
            'user' => $userId,
            'method' => mb_substr($method, 0, 20),
            'ip' => $ip,
            'network' => $network,
            'browser' => $browser,
            'platform' => $platform,
            'country' => self::country($request),
            'score' => $score,
            'level' => self::level($score),
            'reasons' => array_keys($reasons),
        ];
    }

    /**
     * Keep an assessment, with the session the sign-in began.
     *
     * @param  array{user: string, method: string, ip: string|null, network: string|null, browser: string, platform: string, country: string|null, score: int, level: string, reasons: list<string>}  $verdict
     */
    public static function record(array $verdict, ?string $session): void
    {
        DB::table(self::TABLE)->insert([
            // Time-ordered, so the newest of one second is still the last.
            'id' => (string) Str::uuid7(),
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
        ]);
    }

    public static function level(int $score): string
    {
        $high = (int) config('nevela.security.suspicious.high_from', 60);
        $medium = (int) config('nevela.security.suspicious.medium_from', 30);

        return match (true) {
            $score >= $high => 'high',
            $score >= $medium => 'medium',
            default => 'low',
        };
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

    /**
     * The country, only where Cloudflare in front of this app says it, and only for a request
     * that came straight here: the web apps' server isn't where its visitor is.
     */
    private static function country(Request $request): ?string
    {
        if (Account::fromDashboard($request)) {
            return null;
        }
        $code = strtoupper(trim((string) $request->header('CF-IPCountry', '')));

        return preg_match('/^[A-Z]{2}$/', $code) && ! in_array($code, ['XX', 'T1'], true) ? $code : null;
    }
}
