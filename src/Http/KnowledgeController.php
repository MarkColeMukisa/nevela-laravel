<?php

namespace Nevela\Laravel\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Nevela\Laravel\Assistant\Assistant;
use Nevela\Laravel\Assistant\Knowledge;

/**
 * The assistant's knowledge base (Assistant\Knowledge), as the dashboard's AI → Knowledge page
 * asks it. Staff only, as the assistant is. Files are read to text in the browser, so what is
 * kept is what the person saw before saving.
 */
final class KnowledgeController extends Controller
{
    /** GET _nevela/knowledge */
    public function index(Request $request): JsonResponse
    {
        $this->allowed($request);

        return response()->json(['data' => Knowledge::documents(), 'meta' => ['maxCharacters' => Knowledge::MAX_CHARACTERS]]);
    }

    /** POST _nevela/knowledge: a document, as a title and its text. */
    public function store(Request $request): JsonResponse
    {
        $this->allowed($request);
        $values = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'text' => ['required', 'string', 'max:'.Knowledge::MAX_CHARACTERS],
            'source' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);
        if (trim($values['text']) === '') {
            return response()->json(['error' => 'The document has no text.', 'code' => 'EMPTY'], 422);
        }
        $id = Knowledge::add($values['title'], $values['text'], $values['source'] ?? null);

        return response()->json(['data' => collect(Knowledge::documents())->firstWhere('id', $id)], 201);
    }

    /** DELETE _nevela/knowledge/{id} */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->allowed($request);
        abort_unless(Knowledge::remove($id), 404);

        return response()->json(null, 204);
    }

    /** GET _nevela/knowledge/search?q=: the same search the assistant's tool runs, so a miss here is a miss there. */
    public function search(Request $request): JsonResponse
    {
        $this->allowed($request);
        $question = (string) $request->query('q', '');

        return response()->json(['data' => mb_strlen($question) > 500 ? [] : Knowledge::search($question)]);
    }

    private function allowed(Request $request): void
    {
        abort_unless(Knowledge::ready(), 404);
        abort_unless(Assistant::mayUse($request->user()), 403, 'The knowledge base is for staff.');
    }
}
