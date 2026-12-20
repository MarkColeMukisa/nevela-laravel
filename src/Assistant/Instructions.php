<?php

namespace Nevela\Laravel\Assistant;

use Nevela\Laravel\Access\Access;
use Nevela\Laravel\Support\Settings;

/**
 * What the assistant and connected AI agents are told about the business, beyond what the app
 * itself says: "Prices are in UGX. Never delete customers." Two places, both kept:
 *
 * - `NEVELA_MCP_INSTRUCTIONS` in .env, a developer's, first;
 * - the text an administrator writes on the dashboard's AI → Instructions or the phone's
 *   More → Assistant → Instructions, after it.
 *
 * Every staff member's assistant and every outside agent reads them, so only an administrator
 * changes them, and who did last is kept with them.
 */
final class Instructions
{
    public const KEY = 'assistant.instructions';

    /** Long enough for a page of house rules; short enough not to crowd out the conversation. */
    public const MAX_CHARACTERS = 4000;

    /** Both, as the model is given them. Empty when neither is set. */
    public static function text(): string
    {
        return trim(implode("\n", array_filter([self::fromEnvironment(), trim((string) Settings::get(self::KEY))], fn (string $part) => $part !== '')));
    }

    public static function fromEnvironment(): string
    {
        return trim((string) config('nevela.mcp.instructions', ''));
    }

    public static function mayChange(mixed $user): bool
    {
        return Settings::ready() && Access::isAdmin($user);
    }

    /** @return array<string, mixed> What the screens show. */
    public static function describe(mixed $user): array
    {
        $row = Settings::row(self::KEY);
        $by = null;
        if ($row['updatedBy'] !== null) {
            $model = config('auth.providers.users.model');
            $person = is_string($model) && class_exists($model) ? $model::query()->find($row['updatedBy']) : null;
            $by = $person?->name ?? $person?->email ?? null;
        }

        return [
            'text' => (string) ($row['value'] ?? ''),
            'environment' => self::fromEnvironment(),
            'updatedAt' => $row['updatedAt'],
            'updatedBy' => $by,
            'mayChange' => self::mayChange($user),
            'maxCharacters' => self::MAX_CHARACTERS,
        ];
    }

    public static function change(string $text, mixed $by): void
    {
        $text = trim(str_replace("\r\n", "\n", $text));
        Settings::put(self::KEY, $text === '' ? null : $text, $by);
    }
}
