<?php

namespace Nevela\Laravel\Mcp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\HttpFoundation\Response;

/**
 * How the MCP tools reach the app: by sending a request to the API's own routes, inside the
 * one the agent made, so all that guards them applies unchanged: the sign-in, the
 * permissions, the visibility rules, validation, the rate limit, the activity log.
 *
 * Only reads go through for a key without `mcp:write` (AgentKeys::canWrite), whatever a tool
 * asks for: the read-only promise doesn't rest on each tool remembering it.
 */
final class Dispatcher
{
    /** What a slug or a record's id may be, so neither can reach another route. */
    private const SEGMENT = '/^[A-Za-z0-9_-]{1,100}$/';

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|list<mixed>|null  $body
     * @return array{status: int, body: mixed}
     */
    public static function send(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $method = strtoupper($method);
        $outer = app('request');
        if ($method !== 'GET' && ! AgentKeys::canWrite($outer->user()?->currentAccessToken())) {
            return ['status' => 403, 'body' => ['message' => 'This agent key is read-only: it may look, not change anything. Make a key that may make changes to do this.']];
        }

        $server = $outer->server->all();
        foreach (['CONTENT_LENGTH', 'HTTP_CONTENT_LENGTH', 'CONTENT_TYPE', 'HTTP_CONTENT_TYPE', 'PATH_INFO', 'ORIG_PATH_INFO', 'REQUEST_URI', 'QUERY_STRING'] as $drop) {
            unset($server[$drop]);
        }
        foreach (array_keys($server) as $name) {
            if (str_starts_with($name, 'HTTP_MCP_')) {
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
        $inner->attributes->set(AgentKeys::ATTRIBUTE, true);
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
