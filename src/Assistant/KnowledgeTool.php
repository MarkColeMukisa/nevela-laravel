<?php

namespace Nevela\Laravel\Assistant;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

/**
 * search_knowledge: passages from the documents staff added to the knowledge base
 * (Assistant\Knowledge). Offered only when there are any. It reads, never changes anything,
 * so it needs no approval.
 */
final class KnowledgeTool implements Tool
{
    public function name(): string
    {
        return 'search_knowledge';
    }

    public function description(): string
    {
        return 'Search the documents staff added to the knowledge base (policies, handbooks, price lists, how things are done here) for passages about a question. '
            .'It matches keywords, not meaning: use the words the document itself would use, and try other words if nothing comes back. '
            .'Use it for anything the app\'s records don\'t hold, and say which document an answer came from.';
    }

    public function handle(Request $request): string
    {
        $hits = Knowledge::search((string) ($request['query'] ?? ''), (int) ($request['limit'] ?? 6));
        if ($hits === []) {
            return 'Nothing in the knowledge base matched. Try the words the document would use.';
        }

        return (string) json_encode(['passages' => array_map(fn ($hit) => ['document' => $hit['document'], 'text' => $hit['text']], $hits)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->description('Words to look for, as the document would put them.')->required(),
            'limit' => $schema->integer()->min(1)->max(20)->description('How many passages, 6 if not given.'),
        ];
    }
}
