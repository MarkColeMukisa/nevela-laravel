<?php

namespace Nevela\Laravel\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Nevela\Laravel\Assistant\Assistant;
use Nevela\Laravel\Assistant\Instructions;
use Nevela\Laravel\Auth\Confirmation;
use Nevela\Laravel\Mcp\AgentKeys;
use Nevela\Laravel\Support\Settings;

/**
 * What the assistant and AI agents are told about the business (Assistant\Instructions): staff
 * read them, an administrator changes them, after confirming it's them, since the text steers
 * every staff member's assistant and every connected agent.
 */
final class InstructionsController extends Controller
{
    /** GET _nevela/assistant/instructions */
    public function show(Request $request): JsonResponse
    {
        $this->allowed($request);

        return response()->json(['data' => Instructions::describe($request->user())]);
    }

    /** PUT _nevela/assistant/instructions */
    public function update(Request $request): JsonResponse
    {
        $this->allowed($request);
        abort_unless(Settings::ready(), 503, 'Run php nevela migrate first: the table these are kept in is missing.');
        abort_unless(Instructions::mayChange($request->user()), 403, 'Only an administrator changes what the assistant is told.');
        $values = $request->validate(['text' => ['present', 'nullable', 'string', 'max:'.Instructions::MAX_CHARACTERS]]);
        Confirmation::requireForRequest($request);
        Instructions::change((string) ($values['text'] ?? ''), $request->user());

        return response()->json(['data' => Instructions::describe($request->user())]);
    }

    private function allowed(Request $request): void
    {
        // Told to the assistant and to agents over MCP, so here while either one is on.
        abort_unless(Assistant::enabled() || AgentKeys::enabled(), 404);
        abort_unless(Assistant::mayUse($request->user()), 403, 'These are for staff.');
    }
}
