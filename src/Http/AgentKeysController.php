<?php

namespace Nevela\Laravel\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Nevela\Laravel\Auth\AuthMail;
use Nevela\Laravel\Auth\Confirmation;
use Nevela\Laravel\Mcp\AgentKeys;

/**
 * A person's agent keys (Mcp\AgentKeys), under Account → AI agents on the web and the phone:
 * the keys an AI agent connects to the app's MCP server with. Each person manages their own, and
 * only staff have any. Revoking is open to anyone, so a key left from staff days can still go.
 */
final class AgentKeysController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless(AgentKeys::enabled(), 404);
        abort_unless(AgentKeys::mayHave($request->user()), 403, 'AI agents are for staff.');

        return response()->json(['data' => AgentKeys::of($request->user()), 'meta' => self::meta($request)]);
    }

    /** A new key, shown this once. Confirmed first, each time: a key is a way in, for as long as it lasts. */
    public function store(Request $request): JsonResponse
    {
        abort_unless(AgentKeys::enabled(), 404);
        abort_unless(AgentKeys::mayHave($request->user()), 403, 'AI agents are for staff.');
        $values = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'writes' => ['sometimes', 'boolean'],
            'days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
        ]);
        Confirmation::requireForRequest($request);

        $user = $request->user();
        $made = AgentKeys::create($user, $values['name'], (bool) ($values['writes'] ?? false), $values['days'] ?? null);
        if (is_string($user->email ?? null) && $user->email !== '') {
            AuthMail::send($user->email, 'An agent key was made for your '.AuthMail::app().' account', [
                "An AI agent key called \"{$made['key']['name']}\" was just made for your account. ".($made['key']['writes'] ? 'It may change records.' : 'It may only read.'),
                "If that wasn't you, revoke it under Account → AI agents, and change your password.",
            ]);
        }

        return response()->json(['data' => $made['key'], 'secret' => $made['secret'], 'meta' => self::meta($request)], 201);
    }

    public function destroy(Request $request, string $id): Response
    {
        abort_unless(AgentKeys::enabled(), 404);
        abort_unless(AgentKeys::revoke($request->user(), $id), 404);

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private static function meta(Request $request): array
    {
        return [
            // The public address, not this request's host: the web app asks from inside.
            'url' => AgentKeys::address(),
            'writes' => AgentKeys::writesAllowed(),
            'mostDays' => AgentKeys::days($request->user(), null),
        ];
    }
}
