<?php

namespace Nevela\Laravel\Mcp;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The MCP server's sign-in: agent keys only, and only staff's.
 *
 * A sign-in's token is the person themselves, with no read-only to hold an agent to and nothing
 * in the log to say an agent did it, so it is refused: an agent connects with a key of its own,
 * pasted, or given when the person connected the app (Mcp\OAuth).
 *
 * Without a key, the answer is 401 with where to read how to connect (RFC 9728), which is how
 * claude.ai and the like find the way to sign in. Done here rather than by auth:sanctum, which
 * would answer before anything could add that. laravel/mcp's AddWwwAuthenticateHeader writes the
 * same header again, pointed the same way (NevelaServiceProvider).
 */
final class OnlyAgentKeys
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = auth('sanctum')->user();
        if ($user === null) {
            $header = OAuth::ready()
                ? 'Bearer realm="mcp", resource_metadata="'.OAuth::base($request).'/.well-known/oauth-protected-resource/'.OAuth::path().'"'
                : 'Bearer realm="mcp", error="invalid_token"';

            return response()->json(['error' => 'Connect with an agent key, or sign in.'], 401, ['WWW-Authenticate' => $header]);
        }
        auth()->shouldUse('sanctum');

        if (! AgentKeys::isKey($user->currentAccessToken())) {
            return response()->json(['error' => 'Connect with an agent key: make one under Account → AI agents.'], 403);
        }
        if (! AgentKeys::mayHave($user)) {
            return response()->json(['error' => 'AI agents are for staff.'], 403);
        }

        return $next($request);
    }
}
