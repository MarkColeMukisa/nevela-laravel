<?php

namespace Nevela\Laravel\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Storage\StoredMessage;
use Nevela\Laravel\Assistant\Assistant;
use Nevela\Laravel\Mcp\Dispatcher;
use Throwable;

/**
 * The dashboard's assistant (Assistant\Assistant), as the web and the phone ask it: plain JSON,
 * a whole turn per request. Each answer is the conversation as it now stands, and what is
 * waiting for the person to approve.
 */
final class AssistantController extends Controller
{
    /** How many of a person's conversations are listed. */
    private const LISTED = 30;

    /** GET _nevela/assistant: whether it can be used, and the person's conversations. */
    public function index(Request $request): JsonResponse
    {
        $this->allowed($request);
        $user = $request->user();
        $conversations = DB::table(self::conversations())
            ->where('participant_type', Conversation::participantType($user))
            ->where('participant_id', Conversation::participantKey($user))
            ->orderByDesc('updated_at')
            ->limit(self::LISTED)
            ->get(['id', 'title', 'updated_at'])
            ->map(fn ($row) => ['id' => $row->id, 'title' => $row->title, 'updatedAt' => self::time($row->updated_at)]);

        return response()->json(['data' => $conversations, 'meta' => self::meta()]);
    }

    /** GET _nevela/assistant/{conversation} */
    public function show(Request $request, string $conversation): JsonResponse
    {
        $this->allowed($request, $conversation);

        return response()->json(self::conversation($conversation));
    }

    /** POST _nevela/assistant: a message, in a new conversation or one of the person's own. */
    public function send(Request $request): JsonResponse
    {
        $this->allowed($request);
        $values = $request->validate([
            'message' => ['required', 'string', 'max:4000'],
            'conversation' => ['sometimes', 'nullable', 'string', 'max:36'],
        ]);
        $conversation = $values['conversation'] ?? null;
        $this->allowed($request, $conversation);
        if (! Assistant::configured()) {
            return self::notConfigured();
        }
        if ($conversation !== null && app(ConversationStore::class)->pendingApprovalsFor($conversation) !== []) {
            return response()->json(['error' => 'Approve or turn down what the assistant asked first.', 'code' => 'PENDING_APPROVAL'], 409);
        }

        return $this->run($request, $conversation, fn (Assistant $agent) => $agent->prompt(
            $values['message'],
            provider: Assistant::provider(),
            model: Assistant::model(),
        ));
    }

    /** POST _nevela/assistant/{conversation}/decide: yes or no to each change the assistant asked to make. */
    public function decide(Request $request, string $conversation): JsonResponse
    {
        $this->allowed($request, $conversation);
        $values = $request->validate(['decisions' => ['required', 'array', 'min:1'], 'decisions.*' => ['boolean']]);
        if (! Assistant::configured()) {
            return self::notConfigured();
        }
        $pending = array_map(fn ($approval) => $approval->id, app(ConversationStore::class)->pendingApprovalsFor($conversation));
        $decisions = array_intersect_key(array_map(fn ($yes) => (bool) $yes, $values['decisions']), array_flip($pending));
        if ($pending === [] || count($decisions) !== count($pending)) {
            return response()->json(['error' => 'Answer each change the assistant is waiting on.', 'code' => 'BAD_DECISIONS', 'pending' => $pending], 422);
        }

        return $this->run($request, $conversation, fn (Assistant $agent) => $agent->prompt(
            Decisions::from($decisions),
            provider: Assistant::provider(),
            model: Assistant::model(),
        ));
    }

    /** DELETE _nevela/assistant/{conversation} */
    public function destroy(Request $request, string $conversation): JsonResponse
    {
        $this->allowed($request, $conversation);
        DB::table(self::messages())->where('conversation_id', $conversation)->delete();
        DB::table(self::conversations())->where('id', $conversation)->delete();

        return response()->json(null, 204);
    }

    /** One turn, as the person, with the tools marked as the assistant's: the log says so, and writes follow the switch. */
    private function run(Request $request, ?string $conversation, \Closure $turn): JsonResponse
    {
        $user = $request->user();
        // A turn is several calls to the model and the API, more than PHP's usual 30 seconds. Only
        // ever raised: where there is no limit (the command line, Octane), none is added.
        $limit = (int) ini_get('max_execution_time');
        if ($limit > 0 && $limit < 120) {
            set_time_limit(120);
        }
        $writes = Assistant::writesAllowed();
        $request->attributes->set(Dispatcher::ASSISTANT, ['via' => 'Assistant', 'writes' => $writes]);
        $agent = (new Assistant($writes))->continueOrStart($conversation, $user);
        try {
            $response = $turn($agent);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => "The assistant's model couldn't answer just now. Try again in a moment.", 'code' => 'MODEL_FAILED'], 502);
        } finally {
            $request->attributes->remove(Dispatcher::ASSISTANT);
        }
        $id = $response->conversationId ?? $agent->currentConversation();

        return response()->json($id === null ? ['messages' => [], 'pending' => []] : self::conversation($id));
    }

    /** Staff only, when it is on; a conversation only its own person's. */
    private function allowed(Request $request, ?string $conversation = null): void
    {
        abort_unless(Assistant::ready(), 404);
        abort_unless(Assistant::mayUse($request->user()), 403, 'The assistant is for staff.');
        if ($conversation !== null) {
            abort_unless(Assistant::owns($request->user(), $conversation), 404);
        }
    }

    /** @return array<string, mixed> */
    private static function conversation(string $id): array
    {
        $store = app(ConversationStore::class);
        $title = DB::table(self::conversations())->where('id', $id)->value('title');
        $messages = DB::table(self::messages())
            ->where('conversation_id', $id)
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->reverse()
            ->values()
            ->map(function ($row) {
                $message = StoredMessage::fromArray((array) $row);

                return [
                    'id' => $message->id,
                    'role' => $message->role,
                    'text' => $message->content,
                    'tools' => array_map(fn (array $call) => array_filter([
                        'name' => (string) ($call['name'] ?? ''),
                        'arguments' => $call['arguments'] ?? [],
                        'denied' => ($call['denied'] ?? false) ?: null,
                        'failed' => ($call['failed'] ?? false) ?: null,
                    ], fn ($value) => $value !== null), $message->role === 'assistant' ? $message->toolCalls() : []),
                    'createdAt' => $message->createdAt?->toJSON(),
                ];
            });

        return [
            'id' => $id,
            'title' => $title,
            'messages' => $messages,
            'pending' => array_map(fn ($approval) => [
                'id' => $approval->id,
                'tool' => $approval->tool,
                'arguments' => $approval->arguments,
                'reason' => $approval->reason,
            ], $store->pendingApprovalsFor($id)),
            'meta' => self::meta(),
        ];
    }

    /** @return array<string, mixed> */
    private static function meta(): array
    {
        return [
            'configured' => Assistant::configured(),
            'provider' => Assistant::provider(),
            'model' => Assistant::model(),
            'keyVariable' => Assistant::keyVariable(),
            'writes' => Assistant::writesAllowed(),
        ];
    }

    private static function notConfigured(): JsonResponse
    {
        $variable = Assistant::keyVariable();

        return response()->json([
            'error' => $variable
                ? "The assistant needs a key: set {$variable} in the API's .env."
                : 'The assistant needs its provider set up in config/ai.php.',
            'code' => 'NOT_CONFIGURED',
        ], 503);
    }

    private static function time(mixed $value): ?string
    {
        return $value === null ? null : \Illuminate\Support\Carbon::parse((string) $value)->toJSON();
    }

    private static function conversations(): string
    {
        return (string) config('ai.conversations.tables.conversations', 'agent_conversations');
    }

    private static function messages(): string
    {
        return (string) config('ai.conversations.tables.messages', 'agent_conversation_messages');
    }
}
