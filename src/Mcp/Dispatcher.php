<?php

namespace Nevela\Laravel\Mcp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Nevela\Laravel\Auth\Confirmation;
use Symfony\Component\HttpFoundation\Response;

/**
 * How the MCP tools reach the app: by sending a request to the API's own routes, inside the
 * one the agent made, so all that guards them applies unchanged: the sign-in, the
 * permissions, the visibility rules, validation, the rate limit, the activity log.
 *
 * Only reads go through for a key without `mcp:write` (AgentKeys::canWrite), whatever a tool
 * asks for: the read-only promise doesn't rest on each tool remembering it.
 *
 * The dashboard's assistant (Assistant\Assistant) uses the same tools, marking its request
 * with ASSISTANT: then the person is signed in as themselves, changes are for the assistant's
 * switch to allow (and each one for the person to approve in the chat), and the activity log
 * says "via" the assistant.
 *
 * "Confirm it's you" never carries over: an inner request has no confirmation, so what needs
 * one is the person's to do in the app, not the agent's.
 */
final class Dispatcher
{
    /** What a slug or a record's id may be, so neither can reach another route. */
    private const SEGMENT = '/^[A-Za-z0-9_-]{1,100}$/';

    /** On the request the assistant answers: what the activity log says it was done via, and whether it may change records. */
    public const ASSISTANT = 'nevela.assistant';

    /** On an inner request: who it was done via, for the activity log. */
    public const VIA = 'nevela.via';

    /** Whether the agent behind this request may change records. */
    public static function mayWrite(?Request $request = null): bool
    {
        $request ??= request();
        $assistant = $request->attributes->get(self::ASSISTANT);
        if (is_array($assistant)) {
            return (bool) ($assistant['writes'] ?? false);
        }

        return AgentKeys::canWrite($request->user()?->currentAccessToken());
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|list<mixed>|null  $body
     * @return array{status: int, body: mixed}
     */
    public static function send(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $method = strtoupper($method);
        $outer = app('request');
        $assistant = $outer->attributes->get(self::ASSISTANT);
        if ($method !== 'GET' && ! self::mayWrite($outer)) {
            return ['status' => 403, 'body' => ['message' => is_array($assistant)
                ? 'The assistant may only look in this app, not change anything.'
                : 'This agent key is read-only: it may look, not change anything. Make a key that may make changes to do this.']];
        }

        $server = $outer->server->all();
        foreach (['CONTENT_LENGTH', 'HTTP_CONTENT_LENGTH', 'CONTENT_TYPE', 'HTTP_CONTENT_TYPE', 'PATH_INFO', 'ORIG_PATH_INFO', 'REQUEST_URI', 'QUERY_STRING'] as $drop) {
            unset($server[$drop]);
        }
        foreach (array_keys($server) as $name) {
            if (str_starts_with($name, 'HTTP_MCP_') || $name === 'HTTP_'.strtoupper(str_replace('-', '_', Confirmation::HEADER))) {
                unset($server[$name]);
            }
        }
        $server['HTTP_ACCEPT'] = 'application/json';
        if ($body !== null) {
            $server['CONTENT_TYPE'] = 'application/json';
        }

        $uri = '/'.trim(trim((string) config('nevela.prefix', 'api'), '/').'/'.ltrim($path, '/'), '/');
        $inner = Request::create($uri, $method, $method === 'GET' ? $query : [], [], [], $server, $body === null ? null : (string) json_encode($body));
        if ($method !== 'GET' && $query !== []) {
            $inner->query->add($query);
        }
        if (is_array($assistant)) {
            $inner->attributes->set(self::VIA, (string) ($assistant['via'] ?? 'Assistant'));
        } else {
            $inner->attributes->set(AgentKeys::ATTRIBUTE, true);
        }
        $inner->setUserResolver($outer->getUserResolver());

        app()->instance('request', $inner);
        Facade::clearResolvedInstance('request');
        try {
            $response = app('router')->dispatch($inner);
        } finally {
            app()->instance('request', $outer);
            Facade::clearResolvedInstance('request');
        }

        return ['status' => $response->getStatusCode(), 'body' => self::bodyOf($response)];
    }

    /** Whether this can be a slug or a record's id in a path. */
    public static function segment(mixed $value): bool
    {
        return (is_string($value) || is_int($value)) && preg_match(self::SEGMENT, (string) $value) === 1;
    }

    private static function bodyOf(Response $response): mixed
    {
        if ($response instanceof JsonResponse) {
            return $response->getData(true);
        }
        $content = (string) $response->getContent();
        $decoded = json_decode($content, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $content;
    }
}
