<?php

namespace Nevela\Laravel\Mcp;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The MCP server answers agent keys only. A sign-in's token is the person themselves, with
 * no read-only to hold an agent to and nothing in the log to say an agent did it: an agent
 * connects with a key of its own. And only staff's keys: someone no longer staff has none that work.
 */
final class OnlyAgentKeys
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! AgentKeys::isKey($request->user()?->currentAccessToken())) {
            return response()->json(['error' => 'Connect with an agent key: make one under Account → AI agents.'], 403);
        }

        if (! AgentKeys::mayHave($request->user())) {
            return response()->json(['error' => 'AI agents are for staff.'], 403);
        }

        return $next($request);
    }
}
