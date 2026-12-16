<?php

namespace Nevela\Laravel\Mcp;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Nevela\Laravel\Access\Access;
use Nevela\Laravel\Auth\Account;

/**
 * Agent keys: what an AI agent (Claude, ChatGPT, Cursor, any MCP client) connects to the app
 * with, at the MCP endpoint (Mcp\NevelaServer).
 *
 * A key is a Sanctum token of the person who made it, named "nevela-agent:<name>", so it can
 * do what they can and no more, and the activity log says who. Three things set it apart
 * from a sign-in's token:
 *
 * - **Only at the MCP endpoint.** Anywhere else in the API it is refused (Sessions::accepts),
 *   so a leaked key can't change a password, manage roles or make more keys. The tools reach
 *   the API through Mcp\Dispatcher, which marks its requests so they are let through.
 * - **Read-only unless it says otherwise.** Without the `mcp:write` ability, the dispatcher
 *   sends nothing but reads, whatever a tool asks for.
 * - **Staff only.** Customers can't make keys, and a key stops working if its person stops being staff.
 * - **Its own expiry**, not a sign-in's idle and absolute limits: a key an agent uses once a
 *   week would otherwise stop after seven days. Administrators' keys last at most
 *   `admin_key_days`, as their sign-ins are shorter too.
 *
 * Ending sessions ends keys as well (Auth\Account::revokeTokens): changing or resetting the
 * password, signing out other devices, closing the account, an administrator switching it off.
 */
final class AgentKeys
{
    public const PREFIX = 'nevela-agent:';

    public const READ = 'mcp';

    public const WRITE = 'mcp:write';

    /** Set on the requests the MCP tools make, so an agent key is let through to the API's routes. */
    public const ATTRIBUTE = 'nevela.mcp';

    /** The route name of the MCP endpoint. */
    public const ROUTE = 'nevela.mcp';

    /**
     * A new key. The secret is in what this returns and nowhere else: only its hash is kept.
     *
     * @return array{key: array<string, mixed>, secret: string}
     */
    public static function create(mixed $user, string $name, bool $writes, ?int $days): array
    {
        $days = self::days($user, $days);
        $abilities = $writes && self::writesAllowed() ? [self::READ, self::WRITE] : [self::READ];
        $token = $user->createToken(self::PREFIX.Str::limit(trim($name), 60, ''), $abilities, $days === null ? null : now()->addDays($days));

        return ['key' => self::present($token->accessToken), 'secret' => $token->plainTextToken];
    }

    /**
     * A person's keys, newest first, as the dashboard and the phone show them.
     *
     * @return list<array<string, mixed>>
     */
    public static function of(mixed $user): array
    {
        return DB::table('personal_access_tokens')
            ->where('tokenable_type', $user->getMorphClass())
            ->where('tokenable_id', $user->getAuthIdentifier())
            ->where('name', 'like', self::PREFIX.'%')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->get()->map(fn (object $row) => self::present($row))->values()->all();
    }

    /** Revoke one of a person's keys. False when they have no such key. */
    public static function revoke(mixed $user, string $id): bool
    {
        return DB::table('personal_access_tokens')
            ->where('tokenable_type', $user->getMorphClass())
            ->where('tokenable_id', $user->getAuthIdentifier())
            ->where('name', 'like', self::PREFIX.'%')
            ->where('id', $id)->delete() > 0;
    }

    /** End every one of a person's keys: when they say a sign-in wasn't them, whoever it was may have made one. */
    public static function revokeAll(mixed $user): int
    {
        return DB::table('personal_access_tokens')
            ->where('tokenable_type', $user->getMorphClass())
            ->where('tokenable_id', $user->getAuthIdentifier())
            ->where('name', 'like', self::PREFIX.'%')->delete();
    }

    /** Whether this token is an agent key. */
    public static function isKey(mixed $token): bool
    {
        return is_object($token) && str_starts_with((string) ($token->name ?? ''), self::PREFIX);
    }

    /** The key's own name, without the prefix. */
    public static function nameOf(mixed $token): string
    {
        return substr((string) ($token->name ?? ''), strlen(self::PREFIX));
    }

    /** Whether this key may change records: its ability, and the app's switch. */
    public static function canWrite(mixed $token): bool
    {
        if (! self::writesAllowed()) {
            return false;
        }
        $abilities = $token->abilities ?? [];
        $abilities = is_string($abilities) ? (array) json_decode($abilities, true) : (array) $abilities;

        return in_array(self::WRITE, $abilities, true) || in_array('*', $abilities, true);
    }

    /**
     * Whether Sanctum may accept an agent key on this request: at the MCP endpoint, or on a
     * request the MCP tools made. Expiry is Sanctum's, from the key's own expires_at.
     */
    public static function acceptedOn(?Request $request): bool
    {
        if ($request === null) {
            return false;
        }

        // By its path as well as its name: GET and DELETE there (each a 405) have none, and a client asks them with its key.
        return $request->attributes->get(self::ATTRIBUTE) === true
            || $request->route()?->getName() === self::ROUTE
            || $request->is(trim(trim((string) config('nevela.prefix', 'api'), '/').'/mcp', '/'));
    }

    /** Whether this person may have keys: staff only, for now. A customer, or someone no longer staff, has none that work. */
    public static function mayHave(mixed $user): bool
    {
        return $user !== null && Account::staff($user);
    }

    /** Whether the MCP endpoint is on: NEVELA_MCP. */
    public static function enabled(): bool
    {
        return (bool) config('nevela.mcp.enabled', true);
    }

    /** Whether any key may change records: NEVELA_MCP_WRITES. Off, every key is read-only. */
    /**
     * The MCP server's address as an AI app outside reaches it: NEVELA_MCP_URL when set, else the
     * API's APP_URL with /api/mcp. Never the host of the request asking, which for the dashboard
     * is the web app calling Laravel from inside, maybe on an address nothing outside can reach.
     */
    public static function address(): string
    {
        $set = trim((string) config('nevela.mcp.url', ''));
        if ($set !== '') {
            return rtrim($set, '/');
        }

        return rtrim((string) config('app.url'), '/').'/'.OAuth::path();
    }

    public static function writesAllowed(): bool
    {
        return (bool) config('nevela.mcp.writes', true);
    }

    /** How long a new key lasts: what was asked for, held to the most a key may last for this person. */
    public static function days(mixed $user, ?int $asked): ?int
    {
        $most = Access::ready() && Access::isAdmin($user)
            ? (int) config('nevela.mcp.admin_key_days', 30)
            : (int) config('nevela.mcp.key_days', 90);
        if ($most <= 0) {
            return $asked !== null && $asked > 0 ? $asked : null; // 0: no limit, unless the person sets one
        }

        return $asked !== null && $asked > 0 ? min($asked, $most) : $most;
    }

    /** @return array<string, mixed> */
    private static function present(object $token): array
    {
        $abilities = $token->abilities ?? [];
        $abilities = is_string($abilities) ? (array) json_decode($abilities, true) : (array) $abilities;
        $at = fn ($value) => $value === null ? null : Carbon::parse((string) $value)->toJSON();

        return [
            'id' => (string) $token->id,
            'name' => substr((string) $token->name, strlen(self::PREFIX)),
            'writes' => in_array(self::WRITE, $abilities, true),
            'createdAt' => $at($token->created_at ?? null),
            'lastUsedAt' => $at($token->last_used_at ?? null),
            'expiresAt' => $at($token->expires_at ?? null),
        ];
    }
}
