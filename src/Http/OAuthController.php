<?php

namespace Nevela\Laravel\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Nevela\Laravel\Auth\AuthMail;
use Nevela\Laravel\Auth\Confirmation;
use Nevela\Laravel\Auth\Web;
use Nevela\Laravel\Mcp\AgentKeys;
use Nevela\Laravel\Mcp\OAuth;

/**
 * Connecting an AI app by signing in (Mcp\OAuth): what the app reads and calls, and what the
 * dashboard's Connect page asks.
 */
final class OAuthController extends Controller
{
    public function resourceMetadata(): JsonResponse
    {
        abort_unless(OAuth::ready(), 404);

        return response()->json(OAuth::resourceMetadata());
    }

    public function serverMetadata(): JsonResponse
    {
        abort_unless(OAuth::ready(), 404);

        return response()->json(OAuth::serverMetadata());
    }

    public function register(Request $request): JsonResponse
    {
        abort_unless(OAuth::ready(), 404);
        [$status, $body] = OAuth::register($request->json()->all() ?: $request->all());

        return response()->json($body, $status, ['Cache-Control' => 'no-store']);
    }

    /**
     * GET oauth/authorize. Decides nothing: checks the app and where it sends people back to,
     * then hands the browser to the dashboard's Connect page, where the person signs in and
     * says yes or no. An app or address that doesn't check out is never redirected to.
     */
    public function authorize(Request $request): RedirectResponse|Response
    {
        $q = $request->query();
        if (! OAuth::ready()) {
            return self::page('Connecting AI apps is switched off for this app.', 404);
        }
        if (! Web::exists()) {
            return self::page('This app has no dashboard to approve a connection in. Make an agent key instead, with `nevela agent-key`.', 404);
        }
        if (OAuth::client($q['client_id'] ?? null, $q['redirect_uri'] ?? null) === null) {
            return self::page('This app is not registered here, or the address it sends you back to is not one it registered. Try connecting again from the app.', 400);
        }
        if (($problem = OAuth::problem($q)) !== null) {
            return redirect()->away(OAuth::back((string) $q['redirect_uri'], ['error' => $problem[0], 'error_description' => $problem[1]], $q['state'] ?? null));
        }

        return redirect()->away(OAuth::consentUrl($q));
    }

    /** POST oauth/token: form-encoded, as RFC 6749 has it. */
    public function token(Request $request): JsonResponse
    {
        [$status, $body] = OAuth::token($request->all());

        return response()->json($body, $status, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }

    /** GET _nevela/oauth/consent: what the Connect page shows. */
    public function details(Request $request): JsonResponse
    {
        [$client, $q] = $this->asked($request);

        return response()->json(OAuth::details($client, $q));
    }

    /**
     * POST _nevela/oauth/consent: the person's answer, and where their browser goes next. A yes
     * is confirmed first, as making a key is, and they are emailed about it.
     */
    public function decide(Request $request): JsonResponse
    {
        [$client, $q] = $this->asked($request);
        $values = $request->validate(['approve' => ['required', 'boolean'], 'writes' => ['sometimes', 'boolean']]);
        if (! $values['approve']) {
            return response()->json(['redirect' => OAuth::back((string) $q['redirect_uri'], ['error' => 'access_denied', 'error_description' => 'The person said no.'], $q['state'] ?? null)]);
        }
        Confirmation::requireForRequest($request);

        $user = $request->user();
        $redirect = OAuth::approve($client, $q, $user, (bool) ($values['writes'] ?? false));
        if (is_string($user->email ?? null) && $user->email !== '') {
            $details = OAuth::details($client, $q);
            AuthMail::send($user->email, "{$client->name} was connected to your ".AuthMail::app().' account', [
                "\"{$client->name}\", which sends you back to {$details['redirectHost']}, was just given a key to your account.",
                "If that wasn't you, revoke it under Account → AI agents, and change your password.",
            ]);
        }

        return response()->json(['redirect' => $redirect]);
    }

    /**
     * The request the Connect page carries, checked again: the app, its redirect address, and the
     * rest. Only staff may connect an app, as only staff have agent keys.
     *
     * @return array{0: object, 1: array<string, mixed>}
     */
    private function asked(Request $request): array
    {
        abort_unless(OAuth::ready(), 404);
        abort_unless(AgentKeys::mayHave($request->user()), 403, 'AI agents are for staff.');
        $q = array_map(fn ($value) => is_scalar($value) ? (string) $value : null, $request->only(['response_type', 'client_id', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'scope', 'resource']));
        $client = OAuth::client($q['client_id'] ?? null, $q['redirect_uri'] ?? null);
        if ($client === null) {
            abort(response()->json(['error' => 'This app is not registered here, or the address it sends you back to is not one it registered.', 'code' => 'UNKNOWN_CLIENT'], 400));
        }
        if (($problem = OAuth::problem($q)) !== null) {
            abort(response()->json(['error' => $problem[1], 'code' => 'BAD_REQUEST'], 400));
        }

        return [$client, $q];
    }

    /** A plain page, for what can't be sent back to the app. */
    private static function page(string $message, int $status): Response
    {
        $text = e($message);
        $app = e((string) config('app.name'));

        return response("<!doctype html><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width\"><title>{$app}</title><body style=\"font:16px system-ui;max-width:32rem;margin:4rem auto;padding:0 1rem\"><h1 style=\"font-size:1.25rem\">Can't connect</h1><p>{$text}</p></body>", $status)
            ->header('Content-Type', 'text/html; charset=utf-8');
    }
}
