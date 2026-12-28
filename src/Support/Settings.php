<?php

namespace Nevela\Laravel\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Settings changed in the app rather than in .env: a key, its value, and who changed it last.
 * Read on every assistant turn, so kept in the cache until changed. Until `php nevela migrate`
 * makes the table, every setting is unset and nothing can be saved.
 */
final class Settings
{
    public const TABLE = 'nevela_settings';

    private const CACHE = 'nevela:settings:';

    public static function ready(): bool
    {
        return SchemaFacts::hasTable(self::TABLE);
    }

    public static function get(string $key): ?string
    {
        return self::row($key)['value'];
    }

    /**
     * The value with who set it and when.
     *
     * @return array{value: ?string, updatedBy: ?string, updatedAt: ?string}
     */
    public static function row(string $key): array
    {
        if (! self::ready()) {
            return ['value' => null, 'updatedBy' => null, 'updatedAt' => null];
        }

        return Cache::rememberForever(self::CACHE.$key, function () use ($key) {
            $row = DB::table(self::TABLE)->where('key', $key)->first();

            return [
                'value' => $row->value ?? null,
                'updatedBy' => isset($row->updated_by) ? (string) $row->updated_by : null,
                'updatedAt' => isset($row->updated_at) ? Carbon::parse((string) $row->updated_at)->toJSON() : null,
            ];
        });
    }

    /** Read it from the table again next time: after the table was changed some other way, such as a restore. */
    public static function forget(string $key): void
    {
        Cache::forget(self::CACHE.$key);
    }

    /** Set a value, or clear it with null, as the person who changed it. */
    public static function put(string $key, ?string $value, mixed $by = null): void
    {
        DB::table(self::TABLE)->updateOrInsert(
            ['key' => $key],
            ['value' => $value, 'updated_by' => $by?->getAuthIdentifier() === null ? null : (string) $by->getAuthIdentifier(), 'updated_at' => now()],
        );
        Cache::forget(self::CACHE.$key);
    }
}
