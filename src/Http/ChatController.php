<?php

namespace Nevela\Laravel\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Laravel\Converse\Facades\Converse;
use Nevela\Laravel\Assistant\Assistant;
use Nevela\Laravel\Auth\Confirmation;
use Nevela\Laravel\Chat\Chat;

/**
 * Account → Chat apps: which chat apps the assistant answers in, and the person's own
 * connection to each. Connecting is by a code made here, sent to the bot in a direct
 * message (Telegram opens with it filled in); it works once and lasts a few minutes.
 */
final class ChatController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->allowed($request);
        $links = Chat::links($request->user());
        $apps = [];
        foreach (array_keys(Chat::APPS) as $app) {
            $apps[] = [
                'app' => $app,
                'label' => Chat::label($app),
                'configured' => Chat::configured($app),
                'missing' => Chat::missing($app),
                'bot' => $app === 'telegram' && filled($name = config('converse.connections.telegram.bot_username')) ? '@'.ltrim((string) $name, '@') : null,
                'linked' => $links[$app] ?? null,
            ];
        }

        return response()->json([
            'data' => $apps,
            'meta' => ['channels' => Chat::channels(), 'writes' => Assistant::writesAllowed(), 'configured' => Assistant::configured()],
        ]);
    }

    /** A code to send the bot. */
    public function code(Request $request, string $app): JsonResponse
    {
        $this->allowed($request);
        abort_unless(isset(Chat::APPS[$app]), 404);
        abort_unless(Chat::configured($app), 409, Chat::label($app).' is not set up for this app yet: '.implode(', ', Chat::missing($app)).'.');
        // A connected chat account acts as you, like an agent key: whoever has your session can't make one without you.
        Confirmation::requireForRequest($request);
        $code = Converse::linkCode($request->user(), $app);

        return response()->json(['data' => [
            'code' => $code->code(),
            'url' => $code->url(),
            'expiresAt' => $code->expiresAt()->toIso8601String(),
        ]]);
    }

    public function destroy(Request $request, string $app): JsonResponse
    {
        $this->allowed($request);
        abort_unless(isset(Chat::APPS[$app]), 404);
        abort_unless(Chat::unlink($request->user(), $app), 404);

        return response()->json(['data' => ['disconnected' => true]]);
    }

    private function allowed(Request $request): void
    {
        abort_unless(Chat::ready(), 404);
        abort_unless(Assistant::mayUse($request->user()), 403, 'Chat apps are for staff.');
    }
}
