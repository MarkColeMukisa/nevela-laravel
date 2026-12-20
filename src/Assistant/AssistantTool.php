<?php

namespace Nevela\Laravel\Assistant;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Nevela\Laravel\Mcp\ApiTool;
use Nevela\Laravel\Mcp\Dispatcher;

/**
 * One of the MCP server's tools (Mcp\NevelaServer), as the assistant's model is given it.
 *
 * The same tool, through the same API routes, so the assistant can do no more than the person
 * could. Two differences:
 *
 * - A free-form object or a list of objects (a record's fields, filters, many records) is asked
 *   for as JSON text: providers send nested objects with additionalProperties false, which would
 *   leave the model no way to name a field.
 * - Anything that changes records waits for the person to approve it in the chat, with what it
 *   will do shown to them. Records hold what other people typed, which can tell a model to do
 *   things; the person's yes is what stands between that and a change.
 *
 * In a chat app (Chat\Chat) there is no request of the person's to run in: the turn is on the
 * queue. There each call runs as the person the chat account is connected to (Dispatcher::
 * actingAs), and only while they are still staff.
 */
final class AssistantTool implements Approvable, Tool
{
    use InteractsWithApprovals;

    /** @param  array{person: ?object, via: string, writes: bool}|null  $chat  In a chat app: who it acts as, which app, and whether changes are allowed */
    public function __construct(private readonly ApiTool $tool, private readonly ?array $chat = null) {}

    public function name(): string
    {
        return $this->tool->name();
    }

    public function description(): string
    {
        return $this->tool->description();
    }

    public function changes(): bool
    {
        return $this->tool->changes();
    }

    public function handle(Request $request): string
    {
        $arguments = $request->all();
        foreach ($this->tool->properties() as $name => $property) {
            if (self::asText($property) && is_string($arguments[$name] ?? null)) {
                $decoded = json_decode($arguments[$name], true);
                if (! is_array($decoded)) {
                    return "\"{$name}\" must be JSON: ".(($property['type'] ?? '') === 'array' ? 'a list.' : 'an object.');
                }
                $arguments[$name] = $decoded;
            }
        }
        if ($this->chat !== null) {
            $person = $this->chat['person'];
            if ($person === null || ! Assistant::mayUse($person)) {
                return 'Error: this chat account is not connected to a member of staff, so nothing in the app can be looked at or changed from here.';
            }
            $response = Dispatcher::actingAs($person, $this->chat['via'], $this->chat['writes'], fn () => $this->tool->run($arguments));
        } else {
            $response = $this->tool->run($arguments);
        }
        $text = (string) $response->content();

        return $response->isError() ? "Error: {$text}" : $text;
    }

    public function schema(JsonSchema $schema): array
    {
        $required = $this->tool->requiredArguments();
        $types = [];
        foreach ($this->tool->properties() as $name => $property) {
            $description = (string) ($property['description'] ?? '');
            $type = match (true) {
                self::asText($property) => $schema->string()->description(trim($description.' As JSON text.')),
                ($property['type'] ?? null) === 'integer' => $schema->integer()->description($description),
                ($property['type'] ?? null) === 'array' => $schema->array()->items($schema->string())->description($description),
                default => $schema->string()->description($description),
            };
            if (isset($property['minimum']) && ($property['type'] ?? null) === 'integer') {
                $type->min((int) $property['minimum']);
            }
            if (isset($property['maximum']) && ($property['type'] ?? null) === 'integer') {
                $type->max((int) $property['maximum']);
            }
            $types[$name] = in_array($name, $required, true) ? $type->required() : $type;
        }

        return $types;
    }

    protected function needsApproval(Request $request): Approval|bool
    {
        return $this->tool->changes() ? Approval::required($this->tool->title()) : false;
    }

    /** @param  array<string, mixed>  $property */
    private static function asText(array $property): bool
    {
        return ($property['type'] ?? null) === 'object'
            || (($property['type'] ?? null) === 'array' && ($property['items']['type'] ?? null) === 'object');
    }
}
