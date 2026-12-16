<?php

namespace Nevela\Laravel\Mcp;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Nevela\Laravel\Auth\Account;
use Nevela\Laravel\Auth\Web;
use Nevela\Laravel\Support\SchemaFacts;

/**
 * Connecting an AI app (claude.ai, ChatGPT, …) by signing in, instead of pasting a key: OAuth 2.1
 * with PKCE, as the MCP standard asks for, and only as much of it as MCP clients use.
 *
 * - The app registers itself (dynamic client registration): a public client, no secret, its
 *   redirect addresses kept exactly. Any https address, or http on this machine.
 * - It sends the person to /api/oauth/authorize, which checks the app and its redirect address
 *   and hands the browser to the dashboard's Connect page. There the person signs in as they
 *   always do, sees which app and which site it sends them back to, and says yes or no.
 * - Yes is a one-time code, good for a few minutes, bound to the app, the redirect address and
 *   the PKCE challenge. The app exchanges it at /api/oauth/token for an **agent key** (AgentKeys),
 *   so a connection is a key like any other: only at the MCP server, staff only, read-only unless
 *   the person allowed changes, its own expiry, in the AI agents list to revoke, "via" in the log.
 */
final class OAuth
{
    public const CLIENTS = 'nevela_oauth_clients';

    public const CODES = 'nevela_oauth_codes';

    /** How long a code waits to be exchanged. */
    private const CODE_MINUTES = 5;

    /** Apps that register and never connect are forgotten after this. */
    private const UNUSED_CLIENT_DAYS = 30;

    public static function ready(): bool
    {
        return AgentKeys::enabled() && SchemaFacts::hasTable(self::CLIENTS) && SchemaFacts::hasTable(self::CODES);
    }

    /**
     * "https://api.example.com": this API as the AI app reaches it. NEVELA_MCP_URL's host when it
     * is set, so sign-in agrees with the address the Connector page shows; else the host the app
     * arrived on, https when a proxy in front says so.
     */
    public static function base(?Request $request = null): string
    {
        $set = parse_url(trim((string) config('nevela.mcp.url', '')));
        if (is_array($set) && isset($set['scheme'], $set['host'])) {
            return $set['scheme'].'://'.$set['host'].(isset($set['port']) ? ':'.$set['port'] : '');
        }
        $request ??= request();
        $https = $request->isSecure() || strtolower((string) $request->header('X-Forwarded-Proto', '')) === 'https';

        return ($https ? 'https' : $request->getScheme()).'://'.$request->getHttpHost();
    }

    public static function resource(?Request $request = null): string
    {
        return self::base($request).'/'.self::path();
    }

    /** "api/mcp" */
    public static function path(): string
    {
        return trim(trim((string) config('nevela.prefix', 'api'), '/').'/mcp', '/');
    }

    /** @return array<string, mixed> RFC 9728 */
    public static function resourceMetadata(): array
    {
        return [
            'resource' => self::resource(),
            'authorization_servers' => [self::base()],
            'scopes_supported' => [AgentKeys::READ, AgentKeys::WRITE],
            'bearer_methods_supported' => ['header'],
            'resource_name' => (string) config('app.name'),
        ];
    }

    /** @return array<string, mixed> RFC 8414 */
    public static function serverMetadata(): array
    {
        $api = self::base().'/'.trim((string) config('nevela.prefix', 'api'), '/');

        return [
            'issuer' => self::base(),
            'authorization_endpoint' => "{$api}/oauth/authorize",
            'token_endpoint' => "{$api}/oauth/token",
            'registration_endpoint' => "{$api}/oauth/register",
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => [AgentKeys::READ, AgentKeys::WRITE],
        ];
    }

    /**
     * An app registering itself. Answered as RFC 7591 asks, or with the error to send.
     *
     * @param  array<string, mixed>  $input
     * @return array{0: int, 1: array<string, mixed>}
     */
    public static function register(array $input): array
    {
        $uris = $input['redirect_uris'] ?? null;
        if (! is_array($uris) || $uris === [] || count($uris) > 10) {
            return [400, ['error' => 'invalid_redirect_uri', 'error_description' => 'Send redirect_uris: from 1 to 10 addresses.']];
        }
        foreach ($uris as $uri) {
            if (! is_string($uri) || ! self::redirectAllowed($uri)) {
                return [400, ['error' => 'invalid_redirect_uri', 'error_description' => 'A redirect address must be https, or http on this machine, with no fragment.']];
            }
        }
        $method = $input['token_endpoint_auth_method'] ?? 'none';
        if ($method !== 'none') {
            return [400, ['error' => 'invalid_client_metadata', 'error_description' => 'Only public clients: token_endpoint_auth_method "none", with PKCE.']];
        }
        $name = trim(strip_tags((string) (is_string($input['client_name'] ?? null) ? $input['client_name'] : '')));
        $name = $name === '' ? 'AI app' : Str::limit($name, 120, '');

        $id = 'nvl_'.Str::random(40);
        DB::table(self::CLIENTS)->insert(['id' => $id, 'name' => $name, 'redirect_uris' => json_encode(array_values($uris)), 'created_at' => now()]);
        self::forgetUnused();

        return [201, [
            'client_id' => $id,
            'client_name' => $name,
            'redirect_uris' => array_values($uris),
            'grant_types' => ['authorization_code'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'client_id_issued_at' => now()->getTimestamp(),
        ]];
    }

    /** https anywhere, or http on this machine (Claude Code, Cursor and the like listen there). No fragment. */
    public static function redirectAllowed(string $uri): bool
    {
        $parts = parse_url($uri);
        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || isset($parts['fragment']) || strlen($uri) > 1024) {
            return false;
        }
        $host = strtolower(trim($parts['host'], '[]'));

        return match (strtolower($parts['scheme'])) {
            'https' => true,
            'http' => in_array($host, ['localhost', '127.0.0.1', '::1'], true),
            default => false,
        };
    }

    /**
     * The registered app an authorization request names, when its redirect address is one of its
     * own. Null otherwise: then nothing may be sent to that address.
     */
    public static function client(mixed $id, mixed $redirect): ?object
    {
        if (! is_string($id) || ! is_string($redirect) || $id === '' || ! self::ready()) {
            return null;
        }
        $client = DB::table(self::CLIENTS)->where('id', $id)->first();
        if ($client === null || ! in_array($redirect, (array) json_decode((string) $client->redirect_uris, true), true)) {
            return null;
        }

        return $client;
    }

    /**
     * What is wrong with an authorization request whose app and redirect address are fine, as an
     * OAuth error code and description; null when nothing is.
     *
     * @param  array<string, mixed>  $q
     * @return array{0: string, 1: string}|null
     */
    public static function problem(array $q): ?array
    {
        if (($q['response_type'] ?? null) !== 'code') {
            return ['unsupported_response_type', 'Only response_type=code.'];
        }
        if (($q['code_challenge_method'] ?? null) !== 'S256' || ! is_string($q['code_challenge'] ?? null) || preg_match('/^[A-Za-z0-9_-]{43,128}$/', $q['code_challenge']) !== 1) {
            return ['invalid_request', 'PKCE is required: a code_challenge with code_challenge_method=S256.'];
        }
        $scopes = self::scopes($q['scope'] ?? null);
        if ($scopes === null) {
            return ['invalid_scope', 'The scopes are "mcp", and "mcp:write" to change records.'];
        }
        if (is_string($q['resource'] ?? null) && $q['resource'] !== '' && trim((string) parse_url($q['resource'], PHP_URL_PATH), '/') !== self::path()) {
            return ['invalid_target', 'This server is '.self::resource().'.'];
        }

        return null;
    }

    /** The scopes asked for, or null when one isn't this server's. None asked for: reading. @return list<string>|null */
    public static function scopes(mixed $scope): ?array
    {
        $asked = array_values(array_filter(preg_split('/\s+/', is_string($scope) ? trim($scope) : '') ?: []));
        foreach ($asked as $one) {
            if (! in_array($one, [AgentKeys::READ, AgentKeys::WRITE], true)) {
                return null;
            }
        }

        return $asked === [] ? [AgentKeys::READ] : $asked;
    }

    /** The redirect address with an answer on it: the code, or the error, and the app's own state. */
    public static function back(string $redirect, array $answer, mixed $state): string
    {
        if (is_string($state) && $state !== '') {
            $answer['state'] = $state;
        }

        return $redirect.(str_contains($redirect, '?') ? '&' : '?').http_build_query($answer);
    }

    /** The dashboard's Connect page, with the request on it. On the admin app where there is one. */
    public static function consentUrl(array $q): string
    {
        $keep = array_intersect_key($q, array_flip(['response_type', 'client_id', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'scope', 'resource']));

        return Web::urlFor(true, '/dashboard/connect', $keep);
    }

    /**
     * What the Connect page shows: which app, where it sends the person back to, and what it asks for.
     *
     * @return array<string, mixed>
     */
    public static function details(object $client, array $q): array
    {
        $scopes = self::scopes($q['scope'] ?? null) ?? [AgentKeys::READ];

        return [
            'client' => ['id' => $client->id, 'name' => $client->name],
            'redirectHost' => self::hostOf((string) $q['redirect_uri']),
            'asksToWrite' => in_array(AgentKeys::WRITE, $scopes, true),
            'writesAllowed' => AgentKeys::writesAllowed(),
            'server' => self::resource(),
        ];
    }

    /**
     * The person's yes: a one-time code on the redirect address. The key it becomes is named for
     * the app and where it sends people, since an app's name is only what it says it is.
     */
    public static function approve(object $client, array $q, mixed $user, bool $writes): string
    {
        $code = Str::random(64);
        $writes = $writes && AgentKeys::writesAllowed() && in_array(AgentKeys::WRITE, self::scopes($q['scope'] ?? null) ?? [], true);
        DB::table(self::CODES)->insert([
            'code_hash' => hash('sha256', $code),
            'client_id' => $client->id,
            'user_id' => (string) $user->getAuthIdentifier(),
            'redirect_uri' => (string) $q['redirect_uri'],
            'challenge' => (string) $q['code_challenge'],
            'writes' => $writes,
            'key_name' => Str::limit($client->name.' ('.self::hostOf((string) $q['redirect_uri']).')', 60, ''),
            'expires_at' => now()->addMinutes(self::CODE_MINUTES),
            'created_at' => now(),
        ]);
        DB::table(self::CODES)->where('expires_at', '<', now()->subDay())->delete();

        return self::back((string) $q['redirect_uri'], ['code' => $code], $q['state'] ?? null);
    }

    /**
     * POST /api/oauth/token: a code for an agent key. Answered as RFC 6749 asks.
     *
     * @param  array<string, mixed>  $form
     * @return array{0: int, 1: array<string, mixed>}
     */
    public static function token(array $form): array
    {
        $fail = fn (string $error, string $description, int $status = 400) => [$status, ['error' => $error, 'error_description' => $description]];
        if (! self::ready()) {
            return $fail('temporarily_unavailable', 'Connecting AI apps is switched off.', 503);
        }
        if (($form['grant_type'] ?? null) !== 'authorization_code') {
            return $fail('unsupported_grant_type', 'Only grant_type=authorization_code.');
        }
        foreach (['code', 'client_id', 'redirect_uri', 'code_verifier'] as $needed) {
            if (! is_string($form[$needed] ?? null) || $form[$needed] === '') {
                return $fail('invalid_request', "Send {$needed}.");
            }
        }
        $hash = hash('sha256', $form['code']);
        $row = DB::table(self::CODES)->where('code_hash', $hash)->first();
        if ($row === null) {
            return $fail('invalid_grant', 'That code is not one this server gave.');
        }
        // Used once, and only once: a second try ends what the first was given, as someone else has the code.
        $taken = DB::table(self::CODES)->where('code_hash', $hash)->whereNull('used_at')->update(['used_at' => now()]);
        if ($taken === 0) {
            if ($row->token_id !== null) {
                DB::table('personal_access_tokens')->where('id', $row->token_id)->delete();
            }

            return $fail('invalid_grant', 'That code has been used. The connection it made has been ended.');
        }
        if (Carbon::parse((string) $row->expires_at)->isPast()) {
            return $fail('invalid_grant', 'That code has expired. Connect again.');
        }
        if (! hash_equals((string) $row->client_id, $form['client_id']) || ! hash_equals((string) $row->redirect_uri, $form['redirect_uri'])) {
            return $fail('invalid_grant', 'That code was given to another app, or for another redirect address.');
        }
        $verifier = $form['code_verifier'];
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        if (preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier) !== 1 || ! hash_equals((string) $row->challenge, $challenge)) {
            return $fail('invalid_grant', 'The code_verifier does not match the challenge.');
        }
        $user = Account::model()::query()->find($row->user_id);
        if ($user === null || ! AgentKeys::mayHave($user)) {
            return $fail('invalid_grant', 'That account can no longer connect AI apps.');
        }

        $made = AgentKeys::create($user, (string) $row->key_name, (bool) $row->writes, null);
        DB::table(self::CODES)->where('code_hash', $hash)->update(['token_id' => $made['key']['id']]);
        DB::table(self::CLIENTS)->where('id', $row->client_id)->update(['last_used_at' => now()]);
        $expires = $made['key']['expiresAt'] === null ? null : max(0, Carbon::parse($made['key']['expiresAt'])->getTimestamp() - now()->getTimestamp());

        return [200, array_filter([
            'access_token' => $made['secret'],
            'token_type' => 'Bearer',
            'expires_in' => $expires,
            'scope' => $made['key']['writes'] ? AgentKeys::READ.' '.AgentKeys::WRITE : AgentKeys::READ,
        ], fn ($value) => $value !== null)];
    }

    private static function hostOf(string $uri): string
    {
        $host = (string) parse_url($uri, PHP_URL_HOST);
        $port = parse_url($uri, PHP_URL_PORT);

        return $host.(in_array($host, ['localhost', '127.0.0.1', '::1'], true) && $port ? ":{$port}" : '');
    }

    private static function forgetUnused(): void
    {
        $before = now()->subDays(self::UNUSED_CLIENT_DAYS);
        DB::table(self::CLIENTS)->whereNull('last_used_at')->where('created_at', '<', $before)->delete();
    }
}
