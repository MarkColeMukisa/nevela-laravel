<?php

namespace Nevela\Laravel\Security;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\RateLimiter;
use Nevela\Laravel\Auth\Account;
use Nevela\Laravel\Auth\AuthMail;
use Nevela\Laravel\Auth\Web;
use Nevela\Laravel\Notices\Announce;
use Throwable;

/**
 * A daily cap on wrong sign-in codes per account (step 13, part 4).
 *
 * Each code takes 5 tries and an account gets at most 6 codes an hour, which keeps a guesser
 * slow, not stopped: someone with the password can still try about 700 codes a day for its
 * second step. Past `daily_limit` wrong ones in a day, sign-in codes for that account stop until
 * the day is out: emailed codes, authenticator codes and backup codes, for a second step or a
 * risky sign-in, and the emailed sign-in codes. The owner is told once, by email and in the
 * bell (a push too), and told what to do: choose a new password, which only the mailbox's owner
 * can, and which lets codes work again at once.
 *
 * Counted by account, from anywhere. Codes for a password reset aren't counted or stopped: a
 * reset is the way out.
 */
final class CodeGuard
{
    /** How long a stop lasts, counted from the first wrong code of the day. */
    public const DAY = 86400;

    /** Wrong codes in a day before codes stop. 0 switches the cap off. */
    public static function limit(): int
    {
        return max(0, (int) config('nevela.security.codes.daily_limit', 20));
    }

    /** Seconds until codes work again for this account, or null when they work. */
    public static function stopped(mixed $user): ?int
    {
        $limit = self::limit();
        if ($limit === 0 || $user === null) {
            return null;
        }
        $key = self::key($user);

        return RateLimiter::tooManyAttempts($key, $limit) ? max(1, RateLimiter::availableIn($key)) : null;
    }

    /** The answer to a code while codes are stopped for its account. */
    public static function refusal(int $seconds): JsonResponse
    {
        return response()->json([
            'error' => 'Too many wrong codes for this account today, so codes are stopped for now. Try again in '.self::inWords($seconds).', or choose a new password to use them again.',
            'code' => 'CODES_STOPPED',
            'retryAfter' => $seconds,
        ], 429, ['Retry-After' => (string) $seconds]);
    }

    /** A wrong code for this account. The one that reaches the limit stops codes and tells the owner. */
    public static function missed(mixed $user): void
    {
        $limit = self::limit();
        if ($limit === 0 || $user === null) {
            return;
        }
        $key = self::key($user);
        RateLimiter::hit($key, self::DAY);
        if (RateLimiter::attempts($key) === $limit) {
            try {
                self::tell($user, $limit);
            } catch (Throwable $e) {
                report($e); // a mail server that is down mustn't change the answer
            }
        }
    }

    /** A new password was chosen: codes work again. */
    public static function clear(mixed $user): void
    {
        RateLimiter::clear(self::key($user));
    }

    private static function tell(mixed $user, int $limit): void
    {
        if (is_string($user->email ?? null)) {
            $lines = [
                "Someone entered {$limit} wrong sign-in codes for your ".AuthMail::app().' account today, so codes for it are stopped for a day. Until then, signing in with a code, or with a second step, waits.',
                "If it was you, there's nothing to do: codes work again tomorrow. If it wasn't, choose a new password: whoever is trying may know yours. A new password also lets codes work again at once.",
            ];
            $action = Web::exists() ? ['Choose a new password', Web::urlFor(Account::staff($user), '/forgot-password')] : null;
            AuthMail::send($user->email, 'Sign-in codes for your '.AuthMail::app().' account are stopped for a day', $lines, $action);
        }
        Announce::toSelf($user, 'Sign-in codes are stopped for a day', "{$limit} wrong codes were entered for your account. If it wasn't you, choose a new password.", 'warning');
    }

    private static function key(mixed $user): string
    {
        return 'nevela-wrong-codes:'.$user->getAuthIdentifier();
    }

    private static function inWords(int $seconds): string
    {
        $hours = (int) ceil($seconds / 3600);

        return $hours <= 1 ? 'an hour' : "{$hours} hours";
    }
}
