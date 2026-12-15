<?php

namespace Nevela\Laravel\Mcp;

use Closure;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

/**
 * One of the MCP server's tools (NevelaServer::tools): its name, what it says it does, the
 * arguments it takes as a JSON schema, and what it does with them.
 */
final class ApiTool extends Tool
{
    /**
     * @param  array<string, array<string, mixed>>  $properties  The arguments, as JSON schema
     * @param  list<string>  $required
     * @param  Closure(array<string, mixed>): Response  $run
     */
    public function __construct(
        string $name,
        string $title,
        string $description,
        private readonly array $properties,
        private readonly array $required,
        private readonly Closure $run,
        private readonly bool $changes = false,
        private readonly bool $destructive = false,
    ) {
        $this->name = $name;
        $this->title = $title;
        $this->description = $description;
    }

    public function handle(Request $request): Response
    {
        return ($this->run)($request->all());
    }

    /** The arguments, as JSON schema, for the assistant (Assistant\AssistantTool). @return array<string, array<string, mixed>> */
    public function properties(): array
    {
        return $this->properties;
    }

    /** @return list<string> */
    public function requiredArguments(): array
    {
        return $this->required;
    }

    /** @param  array<string, mixed>  $arguments */
    public function run(array $arguments): Response
    {
        return ($this->run)($arguments);
    }

    public function changes(): bool
    {
        return $this->changes;
    }

    public function annotations(): array
    {
        return [
            'readOnlyHint' => ! $this->changes,
            'destructiveHint' => $this->destructive,
            'openWorldHint' => false,
        ];
    }

    public function toArray(): array
    {
        $array = parent::toArray();
        $array['inputSchema'] = array_filter([
            'type' => 'object',
            'properties' => $this->properties === [] ? (object) [] : $this->properties,
            'required' => $this->required ?: null,
        ], fn ($value) => $value !== null);

        return $array;
    }
}
