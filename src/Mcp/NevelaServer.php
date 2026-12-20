<?php

namespace Nevela\Laravel\Mcp;

use Laravel\Mcp\Response;
use Laravel\Mcp\Server;
use Nevela\Laravel\Assistant\Assistant;
use Nevela\Laravel\Assistant\Instructions;
use Nevela\Laravel\Assistant\Knowledge;
use Nevela\Laravel\Nevela;
use Nevela\Laravel\Support\Descriptor;
use Nevela\Laravel\Support\Field;
use Nevela\Laravel\Support\ListQuery;

/**
 * The app's MCP server, at /api/mcp: what an AI agent (Claude, ChatGPT, Cursor, any MCP
 * client) uses to read and change the app's records, as the person whose agent key it holds.
 *
 * A few tools, each taking the resource by name, rather than a set per resource: an app
 * with twenty resources would otherwise list two hundred tools, and every one of them is
 * sent to the model with each message. The tools that change records are listed only for
 * a key that may change them.
 *
 * Every tool goes through the API's own routes (Dispatcher), so an agent can do no more
 * than its person could in the dashboard, and what it does is in the activity log as theirs.
 */
final class NevelaServer extends Server
{
    protected string $version = Nevela::VERSION;

    public int $maxPaginationLength = 50;

    public int $defaultPaginationLength = 50;

    protected function boot(): void
    {
        $this->name = (string) config('app.name', 'Nevela app');
        $user = request()->user();
        $knowledge = self::knowledge($user);
        $this->instructions = self::instructions($knowledge);
        $this->tools = [
            ...self::tools(AgentKeys::canWrite($user?->currentAccessToken())),
            ...($knowledge ? [self::knowledgeTool()] : []),
        ];
    }

    /**
     * Whether the agent gets search_knowledge: when staff have added documents to the knowledge
     * base (Assistant\Knowledge) and the key's person is someone the knowledge base is for.
     * Not part of tools(), which the dashboard's assistant shares: it has its own (KnowledgeTool).
     */
    private static function knowledge(mixed $user): bool
    {
        return Assistant::mayUse($user) && Knowledge::any();
    }

    public static function instructions(bool $knowledge = false): string
    {
        $own = Instructions::text();
        $app = (string) config('app.name', 'this app');

        return trim(<<<TEXT
            You are working in {$app}, as the person whose agent key you were given: you can see and do what they can, and no more.
            Start with list_resources to see what the app keeps, then describe_resource for a resource's fields before you create or change its records.
            Records are found with list_records (search, filters, sorting, pages) and read with get_record. Use count_records for "how many".
            Everything you change is in the app's activity log under the person's name. Ask before deleting, and before changing many records at once.
            Some things need the person to confirm it is them; you can't do those, so tell them to do it in the app.
            TEXT
            .($knowledge ? "\nFor anything the records don't hold (policies, handbooks, price lists, how things are done here), use search_knowledge, and say which document an answer came from." : '')
            ."\n".$own);
    }

    private static function knowledgeTool(): ApiTool
    {
        return new ApiTool('search_knowledge', 'Search the knowledge base', 'Search the documents staff added to the knowledge base (policies, handbooks, price lists, how things are done here) for passages about a question. '
            .'It matches keywords, not meaning: use the words the document itself would use, and try other words if nothing comes back.', [
                'query' => ['type' => 'string', 'description' => 'Words to look for, as the document would put them.'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'description' => 'How many passages, 6 if not given.'],
            ], ['query'], fn (array $a) => self::searchKnowledge($a));
    }

    private static function searchKnowledge(array $a): Response
    {
        $query = trim(is_string($a['query'] ?? null) ? $a['query'] : '');
        if ($query === '') {
            return Response::error('Give the words to look for, as "query".');
        }
        if (! self::knowledge(request()->user())) {
            return Response::error('The knowledge base is for staff.');
        }
        $limit = is_numeric($a['limit'] ?? null) ? max(1, min(20, (int) $a['limit'])) : 6;
        $hits = Knowledge::search(mb_substr($query, 0, 500), $limit);
        if ($hits === []) {
            return Response::text('Nothing in the knowledge base matched. Try the words the document would use.');
        }

        return Response::json(['passages' => array_map(fn (array $hit) => ['document' => $hit['document'], 'text' => $hit['text']], $hits)]);
    }

    /** @return list<ApiTool> */
    public static function tools(bool $writes): array
    {
        $resource = ['type' => 'string', 'description' => 'The resource: its name or slug, from list_resources.'];
        $id = ['type' => 'string', 'description' => "The record's id."];
        $filter = ['type' => 'object', 'description' => 'Only records where a field is this: {"status": "paid"}. With an operator: {"total": {"gt": 100}}, {"createdAt": {"between": "2026-01-01,2026-01-31"}}, {"status": {"in": "paid,sent"}}, {"name": {"contains": "blue"}}. "null" for an empty field. describe_resource lists the fields that can be filtered.'];
        $q = ['type' => 'string', 'description' => 'Words to look for in the fields that can be searched.'];

        $tools = [
            new ApiTool('whoami', 'Who am I', 'Who the agent key belongs to, what it is called, and whether it may change records.', [], [], fn () => self::whoami()),
            new ApiTool('list_resources', 'List resources', 'The kinds of records the app keeps (products, orders, ...) that you may see, with what you may do to each.', [], [], fn () => self::resources()),
            new ApiTool('describe_resource', 'Describe a resource', "A resource's fields (their kinds, which are required, the choices they allow), how its lists can be searched, filtered and sorted, and its actions.", ['resource' => $resource], ['resource'], fn (array $a) => self::describe($a)),
            new ApiTool('list_records', 'List records', 'Records of a resource, a page at a time, newest first unless sorted otherwise.', [
                'resource' => $resource,
                'q' => $q,
                'filter' => $filter,
                'sort' => ['type' => 'string', 'description' => 'A field to sort by, smallest or oldest first; "-" before it for largest or newest first. Default "-createdAt".'],
                'page' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Which page, from 1.'],
                'perPage' => ['type' => 'integer', 'minimum' => 1, 'maximum' => (int) config('nevela.max_per_page', 100), 'description' => 'How many on a page.'],
            ], ['resource'], fn (array $a) => self::list($a)),
            new ApiTool('get_record', 'Get a record', 'One record, by its id.', ['resource' => $resource, 'id' => $id], ['resource', 'id'], fn (array $a) => self::get($a)),
            new ApiTool('count_records', 'Count records', 'How many records of a resource there are, or how many match a search or filters.', ['resource' => $resource, 'q' => $q, 'filter' => $filter], ['resource'], fn (array $a) => self::count($a)),
        ];
        if (! $writes) {
            return $tools;
        }
        $data = ['type' => 'object', 'description' => "The record's fields, by the names describe_resource gives."];

        return [
            ...$tools,
            new ApiTool('create_record', 'Create a record', 'Create one record. Check the fields with describe_resource first.', ['resource' => $resource, 'data' => $data], ['resource', 'data'], fn (array $a) => self::create($a), changes: true),
            new ApiTool('create_records', 'Create records', 'Create several records of one resource at once (at most '.(int) config('nevela.bulk_max', 500).'): all of them, or none if any row is refused.', [
                'resource' => $resource,
                'items' => ['type' => 'array', 'items' => ['type' => 'object'], 'minItems' => 1, 'description' => 'The records to create, each with its fields.'],
            ], ['resource', 'items'], fn (array $a) => self::createMany($a), changes: true),
            new ApiTool('update_record', 'Update a record', 'Change some fields of one record. Fields left out are left as they are.', ['resource' => $resource, 'id' => $id, 'data' => $data], ['resource', 'id', 'data'], fn (array $a) => self::update($a), changes: true),
            new ApiTool('delete_record', 'Delete a record', 'Delete one record. Most resources keep it in the trash, where the person can restore it. Ask first.', ['resource' => $resource, 'id' => $id], ['resource', 'id'], fn (array $a) => self::delete($a), changes: true, destructive: true),
            new ApiTool('run_action', 'Run an action', "Do one of a resource's own actions (describe_resource lists them): to one record with \"id\", to several with \"ids\" when the action allows it, or to the resource as a whole.", [
                'resource' => $resource,
                'action' => ['type' => 'string', 'description' => "The action's name, as describe_resource gives it."],
                'id' => $id,
                'ids' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Several records, for an action that can be done to many at once.'],
                'input' => ['type' => 'object', 'description' => 'What the action asks for, when it has fields of its own.'],
            ], ['resource', 'action'], fn (array $a) => self::action($a), changes: true, destructive: true),
        ];
    }

    private static function whoami(): Response
    {
        $user = request()->user();
        $token = $user?->currentAccessToken();

        return Response::json([
            'app' => (string) config('app.name'),
            'user' => ['id' => (string) $user?->getAuthIdentifier(), 'name' => $user?->name, 'email' => $user?->email],
            'key' => ['name' => AgentKeys::nameOf($token), 'mayChange' => AgentKeys::canWrite($token)],
        ]);
    }

    private static function resources(): Response
    {
        $user = request()->user();
        $writes = Dispatcher::mayWrite();
        $found = [];
        foreach (Nevela::all() as $d) {
            if (! $user?->can("{$d->table}.view")) {
                continue;
            }
            $found[] = array_filter([
                'name' => $d->name,
                'slug' => $d->slug,
                'label' => $d->pluralLabel,
                'group' => $d->group,
                'mayCreate' => $writes && $user->can("{$d->table}.create"),
                'mayEdit' => $writes && $user->can("{$d->table}.edit"),
                'mayDelete' => $writes && $user->can("{$d->table}.delete"),
                'actions' => $d->actions ? array_keys($d->actions) : null,
            ], fn ($value) => $value !== null);
        }

        return Response::json(['resources' => $found]);
    }

    private static function describe(array $a): Response
    {
        $d = self::resource($a);
        if (! $d instanceof Descriptor) {
            return $d;
        }
        $described = array_values(array_filter(Nevela::described(), fn (array $one) => $one['name'] === $d->name))[0] ?? $d->toArray();
        unset($described['$schema'], $described['public'], $described['adopted'], $described['fixed']);
        $fields = $d->fields;
        $described['lists'] = [
            'search' => array_keys(array_filter($fields, fn (Field $f) => $f->searchable())),
            'sort' => ['createdAt', 'updatedAt', ...array_keys(array_filter($fields, fn (Field $f) => $f->sortable()))],
            'filter' => array_map(
                fn (Field $f) => ListQuery::OPERATORS[$f->kind] ?? [],
                array_filter($fields, fn (Field $f) => $f->filterable()),
            ) + ['createdAt' => ListQuery::OPERATORS['datetime'] ?? [], 'updatedAt' => ListQuery::OPERATORS['datetime'] ?? []],
        ];

        return Response::json($described);
    }

    private static function list(array $a): Response
    {
        $d = self::resource($a);
        if (! $d instanceof Descriptor) {
            return $d;
        }
        $query = array_filter([
            'q' => is_string($a['q'] ?? null) ? $a['q'] : null,
            'filter' => is_array($a['filter'] ?? null) ? self::flatFilter($a['filter']) : null,
            'sort' => is_string($a['sort'] ?? null) ? $a['sort'] : null,
            'page' => is_numeric($a['page'] ?? null) ? (int) $a['page'] : null,
            'perPage' => is_numeric($a['perPage'] ?? null) ? (int) $a['perPage'] : null,
        ], fn ($value) => $value !== null && $value !== []);

        return self::answer(Dispatcher::send('GET', $d->slug, $query));
    }

    private static function get(array $a): Response
    {
        $d = self::resource($a);
        if (! $d instanceof Descriptor) {
            return $d;
        }
        if (! Dispatcher::segment($a['id'] ?? null)) {
            return Response::error('Give the record\'s "id".');
        }

        return self::answer(Dispatcher::send('GET', "{$d->slug}/{$a['id']}"));
    }

    private static function count(array $a): Response
    {
        $d = self::resource($a);
        if (! $d instanceof Descriptor) {
            return $d;
        }
        $query = array_filter([
            'q' => is_string($a['q'] ?? null) ? $a['q'] : null,
            'filter' => is_array($a['filter'] ?? null) ? self::flatFilter($a['filter']) : null,
            'perPage' => 1,
        ], fn ($value) => $value !== null && $value !== []);
        $sent = Dispatcher::send('GET', $d->slug, $query);
        if ($sent['status'] >= 300) {
            return self::answer($sent);
        }

        return Response::json(['resource' => $d->name, 'count' => (int) ($sent['body']['meta']['total'] ?? 0)]);
    }

    private static function create(array $a): Response
    {
        $d = self::resource($a);
        if (! $d instanceof Descriptor) {
            return $d;
        }

        return self::answer(Dispatcher::send('POST', $d->slug, [], is_array($a['data'] ?? null) ? $a['data'] : []));
    }

    private static function createMany(array $a): Response
    {
        $d = self::resource($a);
        if (! $d instanceof Descriptor) {
            return $d;
        }

        return self::answer(Dispatcher::send('POST', "{$d->slug}/_bulk", [], ['items' => is_array($a['items'] ?? null) ? array_values($a['items']) : []]));
    }

    private static function update(array $a): Response
    {
        $d = self::resource($a);
        if (! $d instanceof Descriptor) {
            return $d;
        }
        if (! Dispatcher::segment($a['id'] ?? null)) {
            return Response::error('Give the record\'s "id".');
        }

        return self::answer(Dispatcher::send('PATCH', "{$d->slug}/{$a['id']}", [], is_array($a['data'] ?? null) ? $a['data'] : []));
    }

    private static function delete(array $a): Response
    {
        $d = self::resource($a);
        if (! $d instanceof Descriptor) {
            return $d;
        }
        if (! Dispatcher::segment($a['id'] ?? null)) {
            return Response::error('Give the record\'s "id".');
        }
        $sent = Dispatcher::send('DELETE', "{$d->slug}/{$a['id']}");

        return $sent['status'] === 204 ? Response::json(['deleted' => true, 'resource' => $d->name, 'id' => (string) $a['id']]) : self::answer($sent);
    }

    private static function action(array $a): Response
    {
        $d = self::resource($a);
        if (! $d instanceof Descriptor) {
            return $d;
        }
        $action = $a['action'] ?? null;
        if (! Dispatcher::segment($action) || ! isset($d->actions[$action])) {
            return Response::error("{$d->pluralLabel} have no action called \"".(is_string($action) ? $action : '').'". describe_resource lists them.');
        }
        $body = ['input' => is_array($a['input'] ?? null) ? $a['input'] : (object) []];
        if (($a['id'] ?? null) !== null) {
            if (! Dispatcher::segment($a['id'])) {
                return Response::error('That is not a record\'s id.');
            }

            return self::answer(Dispatcher::send('POST', "{$d->slug}/{$a['id']}/_actions/{$action}", [], $body));
        }
        if (is_array($a['ids'] ?? null)) {
            $body['ids'] = array_values($a['ids']);
        }

        return self::answer(Dispatcher::send('POST', "{$d->slug}/_actions/{$action}", [], $body));
    }

    /** The resource the arguments name, by its name, slug or label; or the error to answer with. */
    private static function resource(array $a): Descriptor|Response
    {
        $asked = strtolower(trim((string) (is_string($a['resource'] ?? null) ? $a['resource'] : '')));
        if ($asked === '') {
            return Response::error('Say which resource, by its name from list_resources.');
        }
        $user = request()->user();
        foreach (Nevela::all() as $d) {
            if (in_array($asked, array_map('strtolower', [$d->name, $d->slug, $d->label, $d->pluralLabel, $d->table]), true)) {
                return $user?->can("{$d->table}.view") ? $d : Response::error("You don't have access to {$d->pluralLabel}.");
            }
        }

        return Response::error("There is no resource called \"{$asked}\". list_resources lists them.");
    }

    /**
     * Filters as the API's query takes them: each value a string, "null" for empty, a list joined by commas.
     *
     * @param  array<string, mixed>  $filter
     * @return array<string, mixed>
     */
    private static function flatFilter(array $filter): array
    {
        $flat = function (mixed $value) use (&$flat): mixed {
            return match (true) {
                is_array($value) && array_is_list($value) => implode(',', array_map(fn ($one) => is_bool($one) ? ($one ? 'true' : 'false') : (string) $one, $value)),
                is_array($value) => array_map($flat, $value),
                $value === null => 'null',
                is_bool($value) => $value ? 'true' : 'false',
                default => (string) $value,
            };
        };

        return array_map($flat, $filter);
    }

    /** @param  array{status: int, body: mixed}  $sent */
    private static function answer(array $sent): Response
    {
        ['status' => $status, 'body' => $body] = $sent;
        if ($status < 300) {
            return Response::json($body ?? ['done' => true]);
        }
        $message = is_array($body) ? ($body['error'] ?? $body['message'] ?? null) : null;
        $message = is_string($message) && $message !== '' ? $message : match ($status) {
            401 => 'The agent key was not accepted.',
            403 => "You don't have access to this.",
            404 => 'There is no such record, or you may not see it.',
            429 => 'Too many requests: wait a minute and try again.',
            default => "The app answered {$status}.",
        };
        if ($status === 428) {
            $message = 'This needs the person to confirm it is them, which an agent can\'t do. Ask them to do it in the app.';
        }
        $issues = is_array($body) ? ($body['issues'] ?? $body['errors'] ?? $body['rows'] ?? null) : null;

        return Response::error($issues ? $message."\n".json_encode($issues, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $message);
    }
}
