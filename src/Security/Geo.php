<?php

namespace Nevela\Laravel\Security;

use Illuminate\Http\Request;
use MaxMind\Db\Reader;
use Nevela\Laravel\Auth\Account;
use Throwable;

/**
 * Which country a sign-in comes from (step 13, part 4).
 *
 * Two ways to tell, and neither is needed: with no way, there are no country checks and
 * everything else works as before.
 *
 * - A country database beside the app: MaxMind's free GeoLite2 Country, fetched by
 *   `php artisan nevela:countries` once MAXMIND_ACCOUNT_ID and MAXMIND_LICENSE_KEY are set,
 *   and kept current by the scheduler. It works wherever the app is hosted, and from the
 *   web apps too, since it looks up the address their server passes on.
 * - A header set by the network in front of the app: Cloudflare's CF-IPCountry, where the
 *   domain is proxied through Cloudflare. Only for a request that came straight here: the
 *   web apps' server isn't where its visitor is.
 *
 * The database is asked first. A header is only as true as what is in front of the app: an
 * app reached directly would believe whatever a caller wrote in it.
 */
final class Geo
{
    /** MaxMind's download for GeoLite2 Country. Basic auth: the account ID and the licence key. */
    public const SOURCE = 'https://download.maxmind.com/geoip/databases/GeoLite2-Country/download?suffix=tar.gz';

    private static ?Reader $reader = null;

    private static ?string $readerFor = null;

    /** The two-letter country of this request's caller, or null when there is no way to tell. */
    public static function country(Request $request): ?string
    {
        [$ip] = Account::caller($request);
        if (is_string($ip) && ($code = self::lookUp($ip)) !== null) {
            return $code;
        }
        if (Account::fromDashboard($request)) {
            return null;
        }
        $header = (string) config('nevela.security.countries.header', 'CF-IPCountry');

        return $header !== '' ? self::code((string) $request->header($header, '')) : null;
    }

    /** The country of an address from the database, or null: no database, a private address, or not in it. */
    public static function lookUp(string $ip): ?string
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) || ($reader = self::reader()) === null) {
            return null;
        }
        try {
            $record = $reader->get($ip);
        } catch (Throwable) {
            return null;
        }

        return self::code((string) ($record['country']['iso_code'] ?? $record['registered_country']['iso_code'] ?? ''));
    }

    /** Where the database is kept. */
    public static function path(): string
    {
        $path = config('nevela.security.countries.database');

        return is_string($path) && $path !== '' ? $path : storage_path('app/nevela/GeoLite2-Country.mmdb');
    }

    /** Whether the database can be fetched: both MaxMind settings are there. */
    public static function canFetch(): bool
    {
        return self::account() !== '' && self::licenceKey() !== '';
    }

    public static function account(): string
    {
        return trim((string) config('nevela.security.countries.maxmind.account', ''));
    }

    public static function licenceKey(): string
    {
        return trim((string) config('nevela.security.countries.maxmind.key', ''));
    }

    /** How countries are told here, for `nevela status`: "database", "header" or "off". */
    public static function source(): string
    {
        if (is_file(self::path())) {
            return 'database';
        }

        return (string) config('nevela.security.countries.header', 'CF-IPCountry') !== '' ? 'header' : 'off';
    }

    /** "Uganda" for UG, where PHP's intl extension is there to say; the code otherwise. */
    public static function name(string $code): string
    {
        if (class_exists(\Locale::class)) {
            $name = \Locale::getDisplayRegion('-'.$code, 'en');
            if (is_string($name) && $name !== '' && $name !== $code) {
                return $name;
            }
        }

        return $code;
    }

    /** The database was replaced: open the new one on the next look-up. */
    public static function forget(): void
    {
        self::$reader?->close();
        self::$reader = null;
        self::$readerFor = null;
    }

    private static function reader(): ?Reader
    {
        $path = self::path();
        if (! is_file($path)) {
            return null;
        }
        // Keyed by the file's time too, so a long-running server (Octane) picks up a new copy.
        $for = $path.'@'.(string) filemtime($path);
        if (self::$readerFor !== $for) {
            self::forget();
            try {
                self::$reader = new Reader($path);
                self::$readerFor = $for;
            } catch (Throwable $e) {
                report($e);

                return null;
            }
        }

        return self::$reader;
    }

    private static function code(string $code): ?string
    {
        $code = strtoupper(trim($code));

        // XX: Cloudflare couldn't tell. T1: Tor. Neither is a country.
        return preg_match('/^[A-Z]{2}$/', $code) && ! in_array($code, ['XX', 'T1'], true) ? $code : null;
    }
}
