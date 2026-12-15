<?php

namespace Nevela\Laravel\Http\Auth;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Nevela\Laravel\Access\ClosedAccounts;
use Nevela\Laravel\Auth\Account;
use Nevela\Laravel\Auth\Web;
use Nevela\Laravel\Mcp\AgentKeys;
use Nevela\Laravel\Notices\Announce;
use Nevela\Laravel\Security\SignIns;

/**
 * "That wasn't me" (step 13, part 2): the link in the email, the bell and the push about a risky
 * sign-in (Security\SignIns::tell()). Neither needs anyone signed in: the link's token is what
 * says which sign-in, and that is all it opens.
 *
 * The bell is seen by whoever is signed in, the intruder too, so the answer never hands over a
 * way into the account. It ends that sign-in and emails the account's own address a way to
 * choose a new password, which signs every device out once it is used.
 */
final class SignInAlertController
{
    use Answers;

    /** POST auth/sign-ins/alert: the sign-in a link is about, to ask "was this you?". */
    public function show(Request $request): JsonResponse
    {
        $signIn = SignIns::byAnswer((string) $request->input('token'));
        if ($signIn === null) {
            return $this->refuse('INVALID_TOKEN', 'This link has expired or is wrong. If someone else got in, reset your password.', 404);
        }

        return response()->json(['signIn' => self::shown($signIn)]);
    }

    /** POST auth/sign-ins/not-me: end that sign-in, and email a way to choose a new password. */
    public function notMe(Request $request): JsonResponse
    {
        $input = $request->validate(['token' => ['required', 'string', 'max:128'], 'method' => ['nullable', 'in:link,code']]);
        $signIn = SignIns::byAnswer($input['token']);
        $user = $signIn === null ? null : Account::model()::query()->find($signIn['user']);
        if ($signIn === null || ! $user || ClosedAccounts::isClosed($user)) {
            return $this->refuse('INVALID_TOKEN', 'This link has expired or is wrong. If someone else got in, reset your password.', 404);
        }

        $first = SignIns::answer($signIn);
        // A link (to a web page) where there is a web app and nobody asked for a code, as the phone does.
        $method = ! Web::exists() || ($input['method'] ?? null) === 'code' ? 'code' : 'link';
        // Once per answer: pressing it again ends nothing new and sends no second email.
        if ($first) {
            // Whoever it was could have made an AI agent a key: those end now, not at the reset.
            AgentKeys::revokeAll($user);
            AccountController::sendReset($user, $method, $request);
            Announce::toSelf($user, 'A sign-in you didn\'t make was ended', 'We emailed you a way to choose a new password. Choosing one signs out every device.', 'warning');
        }

        return response()->json(['ended' => true, 'sent' => $method, 'email' => self::masked((string) $user->email), 'signIn' => self::shown(SignIns::byAnswer($input['token']) ?? $signIn)]);
    }

    /** What the page shows: when, on what, from where. Never whose: the email is masked. */
    private static function shown(array $signIn): array
    {
        return [
            'at' => $signIn['at'],
            'device' => $signIn['device'],
            'address' => $signIn['address'],
            'country' => $signIn['country'],
            'ended' => $signIn['ended'],
            'answered' => $signIn['answered'],
        ];
    }

    /** "a***@example.com": enough to know which inbox to look in. */
    private static function masked(string $email): string
    {
        [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($name, 0, 1).'***@'.$domain;
    }
}
