<?php

namespace Nevela\Laravel\Http\Auth;

use Illuminate\Auth\Events\Failed;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Nevela\Laravel\Access\ClosedAccounts;
use Nevela\Laravel\Auth\Account;
use Nevela\Laravel\Auth\AuthMail;
use Nevela\Laravel\Auth\Challenges;
use Nevela\Laravel\Auth\Passkeys;
use Nevela\Laravel\Auth\Social;
use Nevela\Laravel\Auth\Web;
use Nevela\Laravel\Models\TwoFactor;
use Nevela\Laravel\Security\CodeGuard;
use Nevela\Laravel\Security\SignInGuard;
use Nevela\Laravel\Security\SignIns;
use RuntimeException;
use Throwable;

/**
 * Getting signed in: with a password (and a second step when one is set up), a passkey,
 * an emailed link or an emailed code. Each ends the same way, with a Sanctum token.
 *
 * Errors carry a `code` beside the message, so a client can say something more useful
 * than the message, in its own words.
 */
final class SignInController
{
    use Answers;

    /** How long a sign-in waits for its second step, and an emailed code or link lasts. */
    private const SECOND_STEP = 600;

    private const EMAILED = 300;

    /** Which ways of signing in are switched on, for a client drawing the sign-in page. */
    public function config(Request $request): JsonResponse
    {
        return response()->json([...self::methods(), 'proxySecret' => self::proxySecret($request)]);
    }

    /**
     * Whether the secret the dashboard sent is this app's (NEVELA_PROXY_SECRET), so the
     * dashboard can say when the two differ: nothing else shows it, except that every device
     * gets the dashboard server's address. It gives a guess nothing to go on: the secret is
     * long and compared in constant time.
     */
    private static function proxySecret(Request $request): string
    {
        $mine = (string) config('nevela.auth.proxy_secret', '');
        $sent = (string) $request->header('X-Nevela-Proxy-Secret', '');

        return match (true) {
            $mine === '' && $sent === '' => 'none',
            $mine === '' => 'missingInApi',
            $sent === '' => 'missingInDashboard',
            hash_equals($mine, $sent) => 'ok',
            default => 'different',
        };
    }

    /** @return array<string, mixed> */
    public static function methods(): array
    {
        return [
            'registration' => (bool) config('nevela.auth.registration', false),
            // The role someone who signs up starts with, so an app can tell its customers from its staff.
            'defaultRole' => config('nevela.auth.default_role', 'USER') ?: null,
            'magicLink' => (bool) config('nevela.auth.magic_link', true) && Web::exists(),
            'emailCode' => (bool) config('nevela.auth.email_code', true),
            'passkeys' => (bool) config('nevela.auth.passkeys', true),
            'twoFactor' => [
                'authenticator' => (bool) config('nevela.auth.two_factor.authenticator', true),
                'email' => (bool) config('nevela.auth.two_factor.email', true),
            ],
            'requireEmailVerification' => (bool) config('nevela.auth.require_email_verification', false),
            'closeAccount' => (bool) config('nevela.auth.close_account', true),
            // Whether the admin app asks staff to have two-step sign-in on first.
            'staffTwoFactor' => Account::staffTwoFactorRequired(),
            // Switched on, and with their keys: the buttons to draw.
            'social' => Social::available(),
            // Switched on and no provider has its keys. Outside production the sign-in page
            // says so, rather than quietly showing no buttons.
            'socialNeedsKeys' => Social::enabled() && Social::available() === [] && ! app()->isProduction(),
        ];
    }

    /** POST auth/token: email and password. */
    public function password(Request $request): JsonResponse
    {
        $input = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'deviceName' => ['nullable', 'string', 'max:255'],
            'turnstile' => ['nullable', 'string', 'max:2048'],
            'canCheck' => ['sometimes', 'boolean'],
        ]);

        // Locked out from here, or a person check owed, before the password is looked at: a right
        // guess during a lockout must not get through (Security\SignInGuard).
        if ($refused = SignInGuard::before($request, $input['email'])) {
            return $refused;
        }

        $user = Account::findByEmail($input['email']);
        // A password is checked even when there is no such account, against a hash of
        // nothing: otherwise "no such account" would answer faster than "wrong password",
        // and the difference tells a visitor which addresses have accounts.
        $right = Hash::check($input['password'], $user ? (string) $user->getAuthPassword() : self::decoy());
        if (! $user || ! $right) {
            SignInGuard::failed($request, $input['email']);
            // Laravel's Failed event, for anything that listens: the email only, never the password.
            event(new Failed('sanctum', $user instanceof Authenticatable ? $user : null, ['email' => $input['email']]));

            return $this->refuse('INVALID_EMAIL_OR_PASSWORD', "That email and password don't match.", 401);
        }
        SignInGuard::succeeded($request, $input['email']);
        if (config('nevela.auth.require_email_verification', false) && $user->email_verified_at === null) {
            AccountController::sendVerification($user, $request);

            return $this->refuse('EMAIL_NOT_VERIFIED', "Verify your email first: we've sent you a new link.", 403);
        }

        return self::finish($user, $request);
    }

    /**
     * The first step is done: sign the person in, or ask for the second step.
     *
     * When the first step was an email (a sign-in link, a sign-in code, a verification
     * code), an emailed code is not offered as the second: it would be the same thing
     * twice, and someone who had only got into the mailbox would be let in. So an account
     * with an authenticator app is asked for the app or a backup code, and an account
     * whose only second step is email is signed in, which is all its owner asked for.
     *
     * Without a second step of its own, a sign-in that looks high-risk is asked for a code
     * emailed to the account (enter()).
     */
    public static function finish(mixed $user, Request $request, bool $byEmail = false, string $method = 'password'): JsonResponse
    {
        $second = Account::twoFactor($user);
        $app = $second?->usesAuthenticator() && config('nevela.auth.two_factor.authenticator', true);
        if ($second?->enabled_at === null || ($byEmail && ! $app)) {
            return self::enter($user, $request, $method, $byEmail);
        }

        $methods = array_values(array_filter([
            $app ? 'totp' : null,
            ! $byEmail && config('nevela.auth.two_factor.email', true) ? 'email' : null,
            ($second->backup_codes ?? []) !== [] ? 'backup' : null,
        ]));

        return response()->json([
            'twoFactor' => true,
            'challenge' => Challenges::start('two-factor', ['user' => (string) $user->getAuthIdentifier(), 'device' => $request->input('deviceName'), 'methods' => $methods, 'by' => $method], self::SECOND_STEP),
            'methods' => $methods,
        ]);
    }

    /**
     * Let the person in, unless the sign-in looks high-risk (Security\SignIns, mode "on"): then
     * a code goes to the account's email and the answer is the same challenge as a second step,
     * with "reason": "risk", so the web and the phone ask for it on the screen they already have.
     * It is kept as "asked" until the code comes.
     */
    private static function enter(mixed $user, Request $request, string $method, bool $byEmail = false): JsonResponse
    {
        Account::admit($user);
        $verdict = SignIns::ready() ? SignIns::assess($user, $request, $method) : null;
        if ($verdict === null || ! is_string($user->email ?? null) || ! SignIns::asksForCode($verdict, $byEmail)) {
            return response()->json(Account::signIn($user, $request, $method, $verdict), 201);
        }

        $id = SignIns::record($verdict, null, 'asked');
        $seen = ['browser' => $verdict['browser'], 'platform' => $verdict['platform'], 'ip' => $verdict['ip'], 'country' => $verdict['country']];
        $challenge = Challenges::start('two-factor', [
            'user' => (string) $user->getAuthIdentifier(),
            'device' => $request->input('deviceName'),
            'methods' => ['email'],
            'by' => $method,
            'risk' => $id,
            'seen' => $seen,
        ], self::SECOND_STEP);

        return response()->json([
            'twoFactor' => true,
            'challenge' => $challenge,
            'methods' => ['email'],
            'reason' => 'risk',
            'sent' => self::sendRiskCode($user, $challenge, $method, $seen),
        ]);
    }

    /** The code for a high-risk sign-in, within the same limit as any second step's codes. */
    private static function sendRiskCode(mixed $user, string $challenge, string $method, array $seen): bool
    {
        if (CodeGuard::stopped($user) !== null || ! Challenges::mayIssue('two-factor', (string) $user->getAuthIdentifier())) {
            return false;
        }
        [$code, $hash] = Challenges::code();
        Challenges::update('two-factor', $challenge, ['code' => $hash]);
        try {
            SignIns::sendCode($user, $code, $method, $seen);
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        return true;
    }

    /** A password hash that matches nothing, made once per process with the app's own hashing settings. */
    private static function decoy(): string
    {
        static $hash = null;

        return $hash ??= Hash::make(bin2hex(random_bytes(16)));
    }

    /** POST auth/two-factor/send: email a code for a sign-in that is waiting for its second step. */
    public function sendSecondStep(Request $request): JsonResponse
    {
        $challenge = (string) $request->input('challenge');
        $pending = Challenges::get('two-factor', $challenge);
        // A high-risk sign-in's code is asked for whether or not two-factor by email is offered.
        if (! isset($pending['risk'])) {
            $this->enabled('two_factor.email');
        }
        $user = $pending ? Account::model()::query()->find($pending['user']) : null;
        if (! $user) {
            return $this->refuse('SESSION_EXPIRED', 'That sign-in has expired. Start again.', 401);
        }
        if (($wait = CodeGuard::stopped($user)) !== null) {
            return CodeGuard::refusal($wait);
        }
        if (isset($pending['risk'])) {
            return self::sendRiskCode($user, $challenge, (string) ($pending['by'] ?? 'password'), (array) ($pending['seen'] ?? []) + ['browser' => 'a browser', 'platform' => 'a device', 'ip' => null, 'country' => null])
                ? response()->json(['sent' => true])
                : $this->refuse('TOO_MANY_ATTEMPTS', 'Too many codes were asked for. Try again in an hour.', 429);
        }
        if (! in_array('email', $pending['methods'] ?? [], true)) {
            return $this->refuse('METHOD_NOT_ALLOWED', "An emailed code can't be the second step for this sign-in. Use your authenticator app or a backup code.", 422);
        }

        if (! Challenges::mayIssue('two-factor', (string) $pending['user'])) {
            return $this->refuse('TOO_MANY_ATTEMPTS', 'Too many codes were asked for. Try again in an hour, or use another method.', 429);
        }
        [$code, $hash] = Challenges::code();
        Challenges::update('two-factor', $challenge, ['code' => $hash]);
        AuthMail::send($user->email, 'Your '.AuthMail::app().' sign-in code', ["Your sign-in code is {$code}.", 'It expires in 10 minutes.'], null, $code);

        return response()->json(['sent' => true]);
    }

    /** POST auth/two-factor/verify: finish a password sign-in with a code. */
    public function secondStep(Request $request): JsonResponse
    {
        $input = $request->validate([
            'challenge' => ['required', 'string'],
            'method' => ['required', 'in:totp,email,backup'],
            'code' => ['required', 'string', 'max:64'],
        ]);
        $pending = Challenges::get('two-factor', $input['challenge']);
        $user = $pending ? Account::model()::query()->find($pending['user']) : null;
        $second = $user ? Account::twoFactor($user) : null;
        // A high-risk sign-in's code (enter()) needs no second step set up.
        $risk = isset($pending['risk']) ? (string) $pending['risk'] : null;
        if (! $user || ($risk === null && $second?->enabled_at === null)) {
            return $this->refuse('SESSION_EXPIRED', 'That sign-in has expired. Start again.', 401);
        }

        if (! in_array($input['method'], $pending['methods'] ?? [], true)) {
            return $this->refuse('METHOD_NOT_ALLOWED', "That isn't a way to finish this sign-in. Use your authenticator app or a backup code.", 422);
        }
        // Too many wrong codes for this account today: not even a right one is let through.
        if (($wait = CodeGuard::stopped($user)) !== null) {
            return CodeGuard::refusal($wait);
        }
        $right = match ($input['method']) {
            'totp' => $second?->usesAuthenticator() && $second->spendCode($input['code']),
            'email' => isset($pending['code']) && hash_equals($pending['code'], Challenges::hash($input['code'])),
            'backup' => $second !== null && self::spendBackupCode($second, $input['code']),
        };
        if (! $right) {
            CodeGuard::missed($user);

            return Challenges::miss('two-factor', $input['challenge'])
                ? $this->refuse('INVALID_TWO_FACTOR_CODE', "That code isn't right. Check it and try again.", 401)
                : $this->refuse('TOO_MANY_ATTEMPTS', 'Too many attempts. Sign in again.', 429);
        }

        Challenges::forget('two-factor', $input['challenge']);
        $request->merge(['deviceName' => $pending['device'] ?? null]);

        // Scored as the first step it followed: the password, the provider. One that was asked
        // for a code because it looked risky is let in as the sign-in that was kept then.
        return response()->json(Account::signIn($user, $request, (string) ($pending['by'] ?? 'password'), stepped: $risk), 201);
    }

    /**
     * A backup code works once. The row is locked while it is read and written, so two
     * requests arriving together with the same code can't both be let in.
     */
    private static function spendBackupCode(TwoFactor $second, string $code): bool
    {
        $hash = Challenges::hash(strtolower($code));

        return DB::transaction(function () use ($second, $hash) {
            $row = TwoFactor::query()->whereKey($second->getKey())->lockForUpdate()->first();
            $codes = $row?->backup_codes ?? [];
            foreach ($codes as $index => $stored) {
                if (hash_equals($stored, $hash)) {
                    unset($codes[$index]);
                    $row->forceFill(['backup_codes' => array_values($codes)])->save();

                    return true;
                }
            }

            return false;
        });
    }

    /** POST auth/magic-link: email a link that signs the person in. */
    public function sendLink(Request $request): JsonResponse
    {
        $this->enabled('magic_link');
        $input = $request->validate(['email' => ['required', 'email'], 'next' => ['nullable', 'string', 'max:2000']]);

        // The answer is the same whether or not the address has an account. A closed one gets no link.
        if (($user = Account::findByEmail($input['email'])) && ! ClosedAccounts::isClosed($user)) {
            $token = Challenges::start('magic-link', ['user' => (string) $user->getAuthIdentifier()], self::EMAILED);
            $url = Web::url('/api/auth/magic-link', ['token' => $token, 'next' => Web::path($input['next'] ?? null, Web::home(Account::staff($user)))], $request);
            AuthMail::send($user->email, 'Sign in to '.AuthMail::app(), ['Use this link to sign in. It works once and expires in 5 minutes.'], ['Sign in', $url], $url);
        }

        return response()->json(['sent' => true]);
    }

    /** POST auth/magic-link/verify */
    public function link(Request $request): JsonResponse
    {
        $this->enabled('magic_link');
        $pending = Challenges::take('magic-link', (string) $request->input('token'));
        $user = $pending ? Account::model()::query()->find($pending['user']) : null;
        if (! $user) {
            return $this->refuse('INVALID_TOKEN', 'That sign-in link has expired or was already used. Ask for a new one.', 401);
        }
        // Opening a link sent to the address proves the address, and stands in for an emailed
        // second step. One `nevela user --link` printed was never sent there, so it does neither.
        $handed = ($pending['handed'] ?? false) === true;
        if (! $handed && $user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        return self::finish($user, $request, byEmail: ! $handed, method: 'link');
    }

    /** POST auth/email-code: email a six-digit sign-in code. */
    public function sendCode(Request $request): JsonResponse
    {
        $this->enabled('email_code');
        $input = $request->validate(['email' => ['required', 'email']]);

        // Not while codes are stopped for the account; answered the same, as for no account.
        if (($user = Account::findByEmail($input['email'])) && ! ClosedAccounts::isClosed($user) && CodeGuard::stopped($user) === null && Challenges::mayIssue('email-code', mb_strtolower($user->email))) {
            [$code, $hash] = Challenges::code();
            Challenges::put('email-code', mb_strtolower($user->email), ['user' => (string) $user->getAuthIdentifier(), 'code' => $hash], self::EMAILED);
            AuthMail::send($user->email, 'Your '.AuthMail::app().' sign-in code', ["Your sign-in code is {$code}.", 'It expires in 5 minutes.'], null, $code);
        }

        return response()->json(['sent' => true]);
    }

    /** POST auth/email-code/verify */
    public function code(Request $request): JsonResponse
    {
        $this->enabled('email_code');
        $input = $request->validate(['email' => ['required', 'email'], 'code' => ['required', 'string', 'max:16']]);
        $id = mb_strtolower(trim($input['email']));
        $pending = Challenges::get('email-code', $id);
        if ($pending === null) {
            return $this->refuse('OTP_EXPIRED', 'That code has expired. Ask for a new one.', 401);
        }
        $user = Account::model()::query()->find($pending['user']);
        if (($wait = CodeGuard::stopped($user)) !== null) {
            return CodeGuard::refusal($wait);
        }
        if (! hash_equals($pending['code'], Challenges::hash($input['code']))) {
            CodeGuard::missed($user);

            return Challenges::miss('email-code', $id)
                ? $this->refuse('INVALID_OTP', "That code isn't right. Check it and try again.", 401)
                : $this->refuse('TOO_MANY_ATTEMPTS', 'Too many attempts. Ask for a new code.', 429);
        }
        Challenges::forget('email-code', $id);
        if (! $user) {
            return $this->refuse('OTP_EXPIRED', 'That code has expired. Ask for a new one.', 401);
        }
        if ($user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        return self::finish($user, $request, byEmail: true, method: 'code');
    }

    /** POST auth/passkey/options: what the browser needs to ask the device for a passkey. */
    public function passkeyOptions(Request $request): JsonResponse
    {
        $this->enabled('passkeys');

        return response()->json(Passkeys::requestOptions($request));
    }

    /** POST auth/passkey: sign in with the passkey the device answered with. */
    public function passkey(Request $request): JsonResponse
    {
        $this->enabled('passkeys');
        $input = $request->validate(['challenge' => ['required', 'string'], 'response' => ['required', 'array']]);
        try {
            $passkey = Passkeys::verify($input['challenge'], $input['response'], $request);
        } catch (RuntimeException $e) {
            return $this->refuse('PASSKEY_FAILED', $e->getMessage(), 401);
        }
        $user = Account::model()::query()->find($passkey->user_id);
        if (! $user) {
            return $this->refuse('PASSKEY_FAILED', "This passkey's account no longer exists.", 401);
        }

        return self::enter($user, $request, 'passkey');
    }
}
