<?php

namespace Nevela\Laravel\Http\Auth;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Nevela\Laravel\Access\Access;
use Nevela\Laravel\Access\ClosedAccounts;
use Nevela\Laravel\Access\Permissions;
use Nevela\Laravel\Auth\Account;
use Nevela\Laravel\Security\CodeGuard;
use Nevela\Laravel\Security\SignInGuard;
use Nevela\Laravel\Auth\AuthMail;
use Nevela\Laravel\Auth\Challenges;
use Nevela\Laravel\Auth\Sessions;
use Nevela\Laravel\Auth\Web;
use Nevela\Laravel\Http\TokenController;
use Nevela\Laravel\Http\UploadController;
use Nevela\Laravel\Models\Role;
use Nevela\Laravel\Models\Upload;
use Nevela\Laravel\Notices\Announce;
use Nevela\Laravel\Rules\UploadKey;
use Nevela\Laravel\Support\Descriptor;
use Nevela\Laravel\Support\Field;
use Nevela\Laravel\Support\Key;
use Nevela\Laravel\Support\SchemaFacts;

/**
 * An account and what its owner can do with it: create it, prove the email address,
 * change the name, the picture and the password, see and sign out its devices, and
 * close it.
 */
final class AccountController
{
    use Answers;

    private const VERIFY_SECONDS = 3600;

    private const RESET_SECONDS = 3600;

    /** POST auth/register */
    public function register(Request $request): JsonResponse
    {
        $this->enabled('registration');
        $model = Account::model();
        $input = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'password' => Account::passwordRules(),
        ]);
        // An email that had an account here doesn't get a second one by signing up again:
        // not the address itself, and not another spelling of the same mailbox.
        $holder = Account::findByEmail($input['email']);
        $standing = $holder && ClosedAccounts::isClosed($holder) ? 'closed' : ClosedAccounts::standing($input['email']);
        if ($standing === 'closed') {
            return $this->refuse('ACCOUNT_CLOSED', 'An account with this email was closed. Ask an administrator to restore it.', 422);
        }
        if ($standing === 'blocked') {
            return $this->refuse('EMAIL_BLOCKED', "This email can't be used for a new account. Ask an administrator.", 422);
        }
        if ($holder) {
            return $this->refuse('USER_ALREADY_EXISTS', 'An account with this email already exists. Sign in instead.', 422);
        }

        $user = new $model;
        $attributes = ['name' => $input['name'], 'email' => mb_strtolower(trim($input['email'])), 'password' => Hash::make($input['password'])];
        $role = config('nevela.auth.default_role', 'USER');
        if ($role !== null && SchemaFacts::hasColumn($user->getTable(), 'role')) {
            $attributes['role'] = $role;
        }
        $user->forceFill($attributes)->save();
        if (is_string($role) && $role !== '') {
            Access::grant($user, $role);
        }
        Announce::accountCreated($user);
        self::sendVerification($user, $request);

        if (config('nevela.auth.require_email_verification', false)) {
            return response()->json(['verify' => true, 'user' => Account::describe($user)], 201);
        }

        return response()->json(Account::signIn($user, $request, 'sign-up'), 201);
    }

    /** Email a code, and a link that carries it, to prove an address. */
    public static function sendVerification(mixed $user, Request $request, ?string $next = null): void
    {
        if (! Challenges::mayIssue('verify-email', mb_strtolower($user->email))) {
            return;
        }
        [$code, $hash] = Challenges::code();
        Challenges::put('verify-email', mb_strtolower($user->email), ['user' => (string) $user->getAuthIdentifier(), 'code' => $hash], self::VERIFY_SECONDS);
        if (! Web::exists()) {
            // No dashboard page to link to: the code is typed into the app.
            AuthMail::send($user->email, 'Verify your email for '.AuthMail::app(), ["Your verification code is {$code}.", 'Enter it in the app. It expires in an hour.'], null, $code);

            return;
        }
        // Their own account's page, with no other asked for: the site's for a customer of the triple tier.
        $account = Web::home(Account::staff($user)) === '/account' ? '/account' : '/dashboard/account';
        $url = Web::url('/verify-email', ['email' => $user->email, 'code' => $code, 'next' => Web::path($next, $account)], $request);
        AuthMail::send($user->email, 'Verify your email for '.AuthMail::app(), ["Your verification code is {$code}.", 'Or use the button. Both expire in an hour.'], ['Verify email', $url], "{$code}  {$url}");
    }

    /** POST auth/email/send: send the verification email again. */
    public function resendVerification(Request $request): JsonResponse
    {
        $input = $request->validate(['email' => ['nullable', 'email'], 'next' => ['nullable', 'string', 'max:2000']]);
        $user = $request->user('sanctum') ?? (isset($input['email']) ? Account::findByEmail($input['email']) : null);
        if ($user && $user->email_verified_at === null) {
            self::sendVerification($user, $request, $input['next'] ?? null);
        }

        return response()->json(['sent' => true]);
    }

    /** POST auth/email/verify */
    public function verifyEmail(Request $request): JsonResponse
    {
        $input = $request->validate(['email' => ['required', 'email'], 'code' => ['required', 'string', 'max:16']]);
        $id = mb_strtolower(trim($input['email']));
        $pending = Challenges::get('verify-email', $id);
        if ($pending === null) {
            return $this->refuse('OTP_EXPIRED', 'That code has expired. Ask for a new one.', 401);
        }
        if (! hash_equals($pending['code'], Challenges::hash($input['code']))) {
            return Challenges::miss('verify-email', $id)
                ? $this->refuse('INVALID_OTP', "That code isn't right. Check it and try again.", 401)
                : $this->refuse('TOO_MANY_ATTEMPTS', 'Too many attempts. Ask for a new code.', 429);
        }
        Challenges::forget('verify-email', $id);
        $user = Account::model()::query()->find($pending['user']);
        if (! $user) {
            return $this->refuse('OTP_EXPIRED', 'That code has expired. Ask for a new one.', 401);
        }
        $user->forceFill(['email_verified_at' => $user->email_verified_at ?? now()])->save();

        // Someone verifying from the email on a new device is signed in there; someone
        // already signed in just gets their account back, verified.
        return $request->user('sanctum')
            ? response()->json(['user' => Account::describe($user)])
            : SignInController::finish($user, $request, byEmail: true, method: 'verify');
    }

    /** PATCH auth/me: the name, and the picture (the key of an image uploaded with PUT auth/avatar). */
    public function update(Request $request): JsonResponse
    {
        $user = $request->user();
        $input = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'avatar' => ['sometimes', 'nullable', 'string', 'max:512', new UploadKey('User', 'avatar')],
        ]);
        if (array_key_exists('avatar', $input) && $input['avatar'] !== null) {
            // Only a picture this person uploaded: a key is not a secret between users.
            $own = Upload::query()->where('key', $input['avatar'])->where('uploaded_by', (string) $user->getAuthIdentifier())->exists();
            if (! $own) {
                return $this->refuse('INVALID_AVATAR', 'Upload the picture again.', 422);
            }
        }
        if (array_key_exists('avatar', $input) && ! SchemaFacts::hasColumn($user->getTable(), 'avatar')) {
            return $this->refuse('MIGRATION_NEEDED', 'Profile pictures need a migration that has not been run: php artisan migrate', 409);
        }
        $user->forceFill($input)->save();

        return response()->json(['user' => Account::describe($user)]);
    }

    /**
     * PUT auth/avatar?name=me.jpg: the picture is the request body. It goes through the
     * same optimiser as any image field, with the "avatar" profile: a 400×400 square
     * and an 80×80 thumbnail. The account is pointed at it straight away.
     */
    public function avatar(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! SchemaFacts::hasColumn($user->getTable(), 'avatar')) {
            return $this->refuse('MIGRATION_NEEDED', 'Profile pictures need a migration that has not been run: php artisan migrate', 409);
        }
        $field = new Field('avatar', 'file', required: false, accept: ['image'], profile: 'avatar');
        $upload = UploadController::receive($request, new Descriptor('User', ['avatar' => $field], $user->getTable(), 'users', 'User', 'Users'), $field);
        if ($upload instanceof JsonResponse) {
            return $upload;
        }
        $user->forceFill(['avatar' => $upload->key])->save();

        return response()->json(['user' => Account::describe($user)], 201);
    }

    /** POST auth/password: change it, knowing the current one. */
    public function changePassword(Request $request): JsonResponse
    {
        $user = $request->user();
        $input = $request->validate([
            'currentPassword' => ['required', 'string'],
            'newPassword' => Account::passwordRules(),
            'revokeOtherSessions' => ['nullable', 'boolean'],
        ]);
        if (! Hash::check($input['currentPassword'], (string) $user->getAuthPassword())) {
            return $this->refuse('INVALID_PASSWORD', "That isn't your current password.", 422);
        }
        $user->forceFill(['password' => Hash::make($input['newPassword'])])->save();
        if ($input['revokeOtherSessions'] ?? false) {
            Account::revokeTokens($user, $user->currentAccessToken()?->getKey());
        }
        AuthMail::send($user->email, 'Your '.AuthMail::app().' password was changed', ['The password for your account was just changed.', "If that wasn't you, reset it now and check the devices signed in to your account."]);
        Announce::toSelf($user, 'Your password was changed', "If that wasn't you, reset it now and check the devices signed in to your account.", url: '/dashboard/account/sessions');

        return response()->json(['changed' => true]);
    }

    /** POST auth/password/forgot: email a link to choose a new password. */
    /**
     * POST auth/password/forgot: email a way to choose a new password.
     *
     * A link to the dashboard's page, or a 6-digit code to type into the app: a code where
     * there is no dashboard, or where the app asks for one (`"method": "code"`, as the phone
     * app does). The answer is the same whether or not the address has an account.
     */
    public function forgotPassword(Request $request): JsonResponse
    {
        $input = $request->validate(['email' => ['required', 'email'], 'method' => ['nullable', 'in:link,code']]);
        $method = ! Web::exists() || ($input['method'] ?? null) === 'code' ? 'code' : 'link';
        $id = mb_strtolower(trim($input['email']));
        if (($user = Account::findByEmail($input['email'])) && ! ClosedAccounts::isClosed($user)) {
            self::sendReset($user, $method, $request);
        } elseif ($method === 'code' && Challenges::mayIssue('reset-password-code', $id)) {
            // No account (or a closed one): a code is waiting all the same, sent to nobody. The
            // reset that follows then answers as it would for a real account (a wrong code, then
            // too many tries), so it can't tell anyone which addresses have one.
            [, $hash] = Challenges::code();
            Challenges::put('reset-password-code', $id, ['user' => null, 'code' => $hash], self::RESET_SECONDS);
        }

        return response()->json(['sent' => true, 'method' => $method]);
    }

    /**
     * Email an account a way to choose a new password: a link to the web app's page, or a 6-digit
     * code to type into the app. Also sent after "That wasn't me" (SignInAlertController).
     *
     * @param  'link'|'code'  $method
     */
    public static function sendReset(mixed $user, string $method, Request $request): void
    {
        $id = mb_strtolower(trim((string) $user->email));
        if ($method === 'link') {
            $token = Challenges::start('reset-password', ['user' => (string) $user->getAuthIdentifier()], self::RESET_SECONDS);
            $url = Web::url('/reset-password', ['token' => $token], $request);
            AuthMail::send($user->email, 'Reset your '.AuthMail::app().' password', ['Use this link to choose a new password. It works once and expires in an hour.'], ['Choose a new password', $url], $url);
        } elseif (Challenges::mayIssue('reset-password-code', $id)) {
            [$code, $hash] = Challenges::code();
            Challenges::put('reset-password-code', $id, ['user' => (string) $user->getAuthIdentifier(), 'code' => $hash], self::RESET_SECONDS);
            AuthMail::send($user->email, 'Reset your '.AuthMail::app().' password', ["Your code to choose a new password is {$code}.", 'Enter it in the app. It works once and expires in an hour.'], null, $code);
        }
    }

    /**
     * POST auth/password/reset: choose a new password, with the link's `token`, or with the
     * `email` and the `code` that was sent to it.
     */
    public function resetPassword(Request $request): JsonResponse
    {
        $input = $request->validate([
            'token' => ['required_without:code', 'nullable', 'string'],
            'email' => ['required_with:code', 'nullable', 'email'],
            'code' => ['required_without:token', 'nullable', 'string', 'max:16'],
            'newPassword' => Account::passwordRules(),
        ]);
        if (($input['token'] ?? null) !== null) {
            $pending = Challenges::take('reset-password', $input['token']);
            $user = $pending ? Account::model()::query()->find($pending['user']) : null;
            if (! $user) {
                return $this->refuse('INVALID_TOKEN', 'That reset link has expired or was already used. Ask for a new one.', 401);
            }
        } else {
            $id = mb_strtolower(trim((string) $input['email']));
            $pending = Challenges::get('reset-password-code', $id);
            if ($pending === null) {
                return $this->refuse('OTP_EXPIRED', 'That code has expired. Ask for a new one.', 401);
            }
            if (! hash_equals($pending['code'], Challenges::hash((string) $input['code']))) {
                return Challenges::miss('reset-password-code', $id)
                    ? $this->refuse('INVALID_OTP', "That code isn't right. Check it and try again.", 401)
                    : $this->refuse('TOO_MANY_ATTEMPTS', 'Too many attempts. Ask for a new code.', 429);
            }
            // Taken the moment it matches, so the code is used once: a second reset with it finds it gone.
            $pending = Challenges::take('reset-password-code', $id);
            $user = ($pending['user'] ?? null) === null ? null : Account::model()::query()->find($pending['user']);
            if (! $user || ClosedAccounts::isClosed($user)) {
                return $this->refuse('OTP_EXPIRED', 'That code has expired. Ask for a new one.', 401);
            }
        }
        // Whoever opened the link owns the address, and every device is signed out:
        // a reset is what someone does when they think another person has got in.
        $user->forceFill(['password' => Hash::make($input['newPassword']), 'email_verified_at' => $user->email_verified_at ?? now()])->save();
        Account::revokeTokens($user);
        // Locked out by wrong passwords from here? Not any more: the reset proved it's them.
        SignInGuard::reset($request, (string) $user->email);
        // And codes stopped for too many wrong ones work again (Security\CodeGuard).
        CodeGuard::clear($user);
        Announce::toSelf($user, 'Your password was reset', 'Every device was signed out. If that wasn\'t you, reset it again and turn on two-step sign-in.', url: '/dashboard/account/sessions');

        return response()->json(['reset' => true]);
    }

    /**
     * POST auth/close: close your own account. It takes the password again.
     *
     * The account is signed out everywhere and kept: an administrator can restore it, with
     * everything it had, or remove it for good. Its email can't sign up again meanwhile.
     */
    public function close(Request $request): JsonResponse
    {
        $this->enabled('close_account');
        if (! ClosedAccounts::ready()) {
            return $this->refuse('MIGRATION_NEEDED', 'Closing an account needs a migration that has not been run: php nevela migrate', 409);
        }
        $user = $request->user();
        if (! $this->passwordConfirmed($request)) {
            return $this->refuse('INVALID_PASSWORD', "That isn't your password.", 422);
        }
        // Nobody would be left who could restore it, or run the app.
        $administrator = Access::ready() && Access::rolesOf($user)->contains(fn (Role $role) => Permissions::hasAll($role->grants));
        if ($administrator && Access::active($user) && Access::otherAdmins($user) === 0) {
            return $this->refuse('LAST_ADMIN', 'You are the only administrator. Make someone else an administrator before closing your account.', 409);
        }

        ClosedAccounts::close($user, $user);
        Announce::accountClosed($user);
        AuthMail::send($user->email, 'Your '.AuthMail::app().' account was closed', ['You closed your account, and have been signed out everywhere.', 'To have it back, ask an administrator: it can be restored with everything it had.']);

        return response()->json(['closed' => true]);
    }

    /**
     * GET auth/sessions: the devices signed in to this account. Each is a sign-in (see
     * Auth\Sessions), with when it ends if it isn't used again; or a token from before
     * sign-ins ended, or made by the app's own code, which is a device of its own.
     */
    public function sessions(Request $request): JsonResponse
    {
        $user = $request->user();
        $current = TokenController::deviceOf($user->currentAccessToken());
        $date = fn ($value) => $value ? date(DATE_ATOM, strtotime((string) $value)) : null;

        $devices = array_map(fn ($row) => [
            'id' => (string) $row->id,
            'name' => $row->name,
            'userAgent' => $row->user_agent,
            'ipAddress' => $row->ip_address,
            'createdAt' => $date($row->created_at),
            'lastUsedAt' => $date($row->last_seen_at),
            'endsAt' => Sessions::endsAt($row)?->toAtomString(),
        ], Sessions::live($user));

        $tracked = SchemaFacts::hasColumn('personal_access_tokens', 'user_agent');
        $tokens = DB::table('personal_access_tokens')
            ->where('tokenable_type', $user->getMorphClass())->where('tokenable_id', $user->getAuthIdentifier())
            ->where('name', 'not like', Sessions::TOKEN_PREFIX.'%')
            ->orderByDesc('last_used_at')->orderByDesc('created_at')->get();
        foreach ($tokens as $row) {
            if (! Sessions::accepts($row)) {
                continue;
            }
            $devices[] = [
                'id' => (string) $row->id,
                'name' => $row->name,
                'userAgent' => $tracked ? $row->user_agent : null,
                'ipAddress' => $tracked ? $row->ip_address : null,
                'createdAt' => $date($row->created_at),
                'lastUsedAt' => $date($row->last_used_at),
                'endsAt' => null,
            ];
        }

        return response()->json([
            'current' => $current,
            'data' => array_map(fn ($device) => [...$device, 'current' => $device['id'] === $current], $devices),
        ]);
    }

    /** DELETE auth/sessions/{id}: sign one device out. */
    public function revokeSession(Request $request, string $id): Response
    {
        $user = $request->user();
        if (Key::isUuid($id) && Sessions::ready()) {
            $mine = DB::table(Sessions::TABLE)->where('id', $id)->where('user_id', (string) $user->getAuthIdentifier())->exists();
            if ($mine) {
                Sessions::revoke($id);
            }
        } elseif (Key::isInt($id)) {
            DB::table('personal_access_tokens')
                ->where('tokenable_type', $user->getMorphClass())->where('tokenable_id', $user->getAuthIdentifier())
                ->where('id', $id)->delete();
        }

        return response()->noContent();
    }

    /** DELETE auth/sessions: sign every other device out. AI agents' keys are kept: they are revoked one by one, under Account → AI agents. */
    public function revokeOtherSessions(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['revoked' => Account::revokeTokens($user, $user->currentAccessToken()?->getKey(), keepAgentKeys: true)]);
    }
}
