<?php

namespace Nevela\Laravel\Auth;

use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Nevela\Laravel\Access\Access;
use Nevela\Laravel\Access\ClosedAccounts;
use Nevela\Laravel\Access\Permissions;
use Nevela\Laravel\Assistant\Assistant;
use Nevela\Laravel\Chat\Chat;
use Nevela\Laravel\Mcp\AgentKeys;
use Nevela\Laravel\Media\Uploads;
use Nevela\Laravel\Models\TwoFactor;
use Nevela\Laravel\Security\SignIns;
use Nevela\Laravel\Support\SchemaFacts;
use RuntimeException;
use Throwable;

/**
 * The signed-in person, as the API describes them, and the tokens that are their devices.
 */
final class Account
{
    /** The app's user model. */
    public static function model(): string
    {
        return (string) config('auth.providers.users.model');
    }

    /** Whoever has this email, a closed account included: an address belongs to one account, open or not. */
    public static function findByEmail(string $email): mixed
    {
        return self::model()::query()->whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])->first();
    }

    /**
     * What a client needs to know about a user.
     *
     * @return array<string, mixed>
     */
    public static function describe(mixed $user): array
    {
        $avatar = $user->avatar ?? null;
        $file = is_string($avatar) && $avatar !== '' ? Uploads::ref($avatar) : null;
        $roles = Access::ready() ? Access::rolesOf($user)->pluck('name')->all() : [];
        $grants = Access::grantsFor($user);

        return [
            'id' => (string) $user->getAuthIdentifier(),
            'name' => $user->name ?? null,
            'email' => $user->email ?? null,
            // The first role, for code written when an account had one; "roles" has them all.
            'role' => $roles[0] ?? ($user->role ?? null),
            'roles' => $roles,
            // Everything they may do, patterns already resolved, so a client only looks a
            // permission up. Laravel decides each request for itself whatever a client shows.
            'permissions' => Permissions::expand($grants),
            'isAdmin' => Permissions::hasAll($grants),
            // Staff or a customer (self::isStaff): which of the app's faces they are given.
            'staff' => $staff = self::isStaff($roles, Permissions::hasAll($grants)),
            // Whether the dashboard's assistant is theirs to use: staff, where the app has it on.
            'assistant' => $staff && Assistant::ready(),
            // Whether they may connect AI apps to the MCP server: staff, where the app has it on.
            'mcp' => $staff && AgentKeys::enabled(),
            'chat' => $staff && Chat::ready(),
            'emailVerified' => ($user->email_verified_at ?? null) !== null,
            'twoFactorEnabled' => self::twoFactor($user)?->enabled_at !== null,
            // The key is what is stored; "image" is the small rendition, ready for an <img>.
            'avatar' => $file ? $avatar : null,
            'avatarFile' => $file,
            'image' => $file ? ($file['renditions']->thumb['url'] ?? $file['url']) : null,
        ];
    }

    /**
     * Whether someone is staff, the one rule every app goes by: the phone's staff app, the
     * admin app that lets staff alone in, and the public site's customer area.
     *
     * An account that holds only the role people sign up with (nevela.auth.default_role,
     * USER unless the app sets it) is a customer. Anyone who holds another role as well, such
     * as an editor or a role of your own for staff, and every administrator, is staff. An app
     * that gives sign-ups no role has no customers: everyone is staff, as before there were any.
     *
     * Who may do what is still each permission, checked on every request.
     *
     * @param  list<string>  $roles
     */
    public static function isStaff(array $roles, bool $administrator): bool
    {
        $customer = config('nevela.auth.default_role', 'USER');
        if ($administrator || ! is_string($customer) || $customer === '') {
            return true;
        }

        return collect($roles)->contains(fn ($role) => strcasecmp((string) $role, $customer) !== 0);
    }

    /** Whether staff must have two-step sign-in on to use the admin app (nevela.auth.staff_two_factor; unset: in production). */
    public static function staffTwoFactorRequired(): bool
    {
        $setting = config('nevela.auth.staff_two_factor');
        if ($setting === null || $setting === '') {
            return app()->isProduction();
        }

        return filter_var($setting, FILTER_VALIDATE_BOOLEAN);
    }

    /** Whether this account is staff, by isStaff()'s rule. */
    public static function staff(mixed $user): bool
    {
        $roles = Access::ready() ? Access::rolesOf($user)->pluck('name')->all() : [];

        return self::isStaff($roles, Permissions::hasAll(Access::grantsFor($user)));
    }

    public static function twoFactor(mixed $user): ?TwoFactor
    {
        return TwoFactor::query()->where('user_id', (string) $user->getAuthIdentifier())->first();
    }

    /**
     * Sign someone in on this device: a session (see Sessions), with a short access token
     * and a refresh token. Before the app has run its migration, a plain Sanctum token.
     *
     * `$method` is how they proved who they are: password, code, link, passkey, google, github,
     * sign-up or verify. Every sign-in is scored (Security\SignIns) before its session starts,
     * and Laravel's Login event fires, for anything in the app that listens for it.
     *
     * `$verdict` is its score when the caller has already worked it out. `$stepped` is the
     * kept sign-in that was asked for an emailed code and has just given it: it is let in as
     * that one, and not told about again.
     *
     * @return array{token: string, expiresAt?: string, refreshToken?: string, refreshExpiresAt?: string|null, user: array<string, mixed>}
     */
    public static function signIn(mixed $user, Request $request, string $method = 'password', ?array $verdict = null, ?string $stepped = null): array
    {
        self::admit($user);
        if (! method_exists($user, 'createToken')) {
            throw new RuntimeException('Add Laravel\Sanctum\HasApiTokens to '.self::model().' to issue Nevela tokens.');
        }
        $name = (string) ($request->input('deviceName') ?: config('nevela.auth.token_name', 'nevela-web'));
        if ($stepped === null) {
            $verdict ??= SignIns::ready() ? SignIns::assess($user, $request, $method) : null;
        }
        if (Sessions::ready()) {
            $signedIn = Sessions::start($user, $request, $name);
            self::signedIn($user, $verdict, $signedIn['session'], $stepped);
            unset($signedIn['session']);

            return [...$signedIn, 'user' => self::describe($user)];
        }
        $token = $user->createToken(mb_substr($name, 0, 255));
        self::remember($token->accessToken->getKey(), $request);
        self::signedIn($user, $verdict, null, $stepped);

        return ['token' => $token->plainTextToken, 'user' => self::describe($user)];
    }

    /**
     * Turn away a closed or switched-off account. Every way of signing in comes through here
     * before anything else is said, so it is the one place, whichever way it came.
     */
    public static function admit(mixed $user): void
    {
        if (ClosedAccounts::isClosed($user)) {
            throw new HttpResponseException(response()->json(['error' => 'This account was closed. Ask an administrator to restore it.', 'code' => 'ACCOUNT_CLOSED'], 403));
        }
        if (! Access::active($user)) {
            throw new HttpResponseException(response()->json(['error' => 'This account has been switched off. Ask an administrator.', 'code' => 'ACCOUNT_DISABLED'], 403));
        }
    }

    /**
     * After a sign-in is let in: its score kept, the person told of a risky one, and Laravel's
     * Login event. One that gave an emailed code was kept when it was asked, and whoever has
     * the mailbox let it in, so there is nothing to tell.
     */
    private static function signedIn(mixed $user, ?array $verdict, ?string $session, ?string $stepped = null): void
    {
        if ($stepped !== null) {
            SignIns::passed($stepped, $session);
        } elseif ($verdict !== null) {
            $id = SignIns::record($verdict, $session);
            try {
                SignIns::tell($user, $verdict, $id);
            } catch (Throwable $e) {
                report($e); // a mail server that is down mustn't stop the person signing in
            }
        }
        if ($user instanceof Authenticatable) {
            event(new Login('sanctum', $user, false));
        }
    }

    /**
     * The address and browser a request is for. The dashboard's server makes the call to
     * Laravel, so it passes the person's own on; a direct API client is itself.
     *
     * @return array{0: string|null, 1: string|null}
     */
    public static function caller(Request $request): array
    {
        $dashboard = self::fromDashboard($request);
        $ip = $dashboard ? (string) $request->header('X-Nevela-Ip', '') : (self::throughTunnel($request) ?? '');
        $agent = $dashboard ? (string) $request->header('X-Nevela-User-Agent', '') : '';

        return [
            filter_var($ip, FILTER_VALIDATE_IP) ? $ip : $request->ip(),
            mb_substr($agent !== '' ? $agent : (string) $request->userAgent(), 0, 512) ?: null,
        ];
    }

    /**
     * The browser's address and name. The dashboard's server makes the call to Laravel,
     * so it passes these on from the person's own request; a direct API client is itself.
     */
    private static function remember(mixed $tokenId, Request $request): void
    {
        if (! SchemaFacts::hasColumn('personal_access_tokens', 'user_agent')) {
            return; // the migration hasn't been run yet; signing in still works
        }
        [$ip, $agent] = self::caller($request);
        DB::table('personal_access_tokens')->where('id', $tokenId)->update(['ip_address' => $ip, 'user_agent' => $agent]);
    }

    /**
     * Whether a request comes from the dashboard's server, and so may speak for a browser.
     *
     * Anyone can call the API directly and send the same headers, so they are believed only
     * with the secret the dashboard and Laravel share (NEVELA_PROXY_SECRET in both). Without
     * one configured they are believed from this machine while the app is in development,
     * and otherwise not at all: a device then shows the address the request really came from.
     */
    public static function fromDashboard(Request $request): bool
    {
        $secret = config('nevela.auth.proxy_secret');
        if (is_string($secret) && $secret !== '') {
            return hash_equals($secret, (string) $request->header('X-Nevela-Proxy-Secret', ''));
        }

        return app()->environment('local') && in_array($request->ip(), ['127.0.0.1', '::1'], true) && self::throughTunnel($request) === null;
    }

    /**
     * The visitor's address, for a request a tunnel on this machine carried in from the internet
     * (php nevela share: cloudflared adds Cf-Connecting-IP to each one). It arrives from 127.0.0.1,
     * so without this it would pass for the dashboard, and for this computer, which is never blocked.
     * Only believed of a request from this machine: anything else could send the header itself.
     */
    public static function throughTunnel(Request $request): ?string
    {
        if (! in_array($request->ip(), ['127.0.0.1', '::1'], true)) {
            return null;
        }
        $visitor = trim((string) $request->header('Cf-Connecting-IP', ''));

        return filter_var($visitor, FILTER_VALIDATE_IP) ? $visitor : null;
    }

    /**
     * The rules a new password has to meet. Length is what is required; the dashboard
     * shows the rest as advice. A password found in a breach is refused, because it is
     * in the lists attackers try first however strong it looks.
     *
     * @return list<mixed>
     */
    public static function passwordRules(): array
    {
        $rule = Password::min(8);
        if (config('nevela.auth.check_breached_passwords', true) && ! app()->runningUnitTests()) {
            $rule = $rule->uncompromised();
        }

        return ['required', 'string', 'max:128', $rule];
    }

    /**
     * Sign every device out, except the one asking when `$except` (the id of its access
     * token) is given. Its whole session is kept, and every other one ends. Returns how
     * many devices were signed out. AI agents' keys end too, unless `$keepAgentKeys`: signing
     * out of other devices leaves them, putting an account right doesn't.
     */
    public static function revokeTokens(mixed $user, mixed $except = null, bool $keepAgentKeys = false): int
    {
        $tokens = DB::table('personal_access_tokens')
            ->where('tokenable_type', $user->getMorphClass())
            ->where('tokenable_id', $user->getAuthIdentifier());
        $keep = $except === null ? null : Sessions::of((clone $tokens)->where('id', $except)->first());
        $sessions = Sessions::revokeAll($user, $keep);

        // AI agents' keys end too, unless kept: whoever is putting an account right would be let back in by one.
        if (! $keepAgentKeys) {
            (clone $tokens)->where('name', 'like', AgentKeys::PREFIX.'%')->delete();
            // So do chat accounts connected to it (Chat\Chat), which act as it the same way.
            if ($user instanceof Model) {
                Chat::unlinkAll($user);
            }
        }
        // Tokens that belong to no session (from before sessions, or the app's own) are devices too.
        $others = (clone $tokens)->where('name', 'not like', Sessions::TOKEN_PREFIX.'%')
            ->where('name', 'not like', AgentKeys::PREFIX.'%')
            ->when($except !== null, fn ($query) => $query->where('id', '!=', $except))->delete();
        // And any token left of a session that has ended.
        (clone $tokens)->where('name', 'like', Sessions::TOKEN_PREFIX.'%')
            ->when($keep !== null, fn ($query) => $query->where('name', '!=', Sessions::TOKEN_PREFIX.$keep))->delete();

        return $sessions + $others;
    }
}
