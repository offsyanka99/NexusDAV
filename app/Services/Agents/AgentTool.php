<?php

namespace App\Services\Agents;

use Closure;

/**
 * One tool of the agent endpoint: its MCP description, the scope it needs
 * (calendars, contacts or files), whether it changes data, and the handler
 * that takes the session and the checked arguments.
 */
final class AgentTool
{
    /**
     * @param  array<string, mixed>  $properties  JSON Schema properties of the arguments
     * @param  list<string>  $required
     * @param  Closure(AgentSession, Args): array<string, mixed>  $handler
     */
    public function __construct(
        public readonly string $name,
        public readonly string $title,
        public readonly string $description,
        public readonly string $scope,
        public readonly bool $writes,
        public readonly array $properties,
        public readonly array $required,
        public readonly Closure $handler,
        public readonly bool $destructive = false,
    ) {}

    /**
     * The entry of tools/list.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return [
            'name' => $this->name,
            'title' => $this->title,
            'description' => $this->description,
            'inputSchema' => [
                'type' => 'object',
                'properties' => $this->properties === [] ? new \stdClass : $this->properties,
                'required' => $this->required,
                'additionalProperties' => false,
            ],
            'annotations' => [
                'title' => $this->title,
                'readOnlyHint' => ! $this->writes,
                'destructiveHint' => $this->destructive,
                'idempotentHint' => ! $this->writes,
                'openWorldHint' => false,
            ],
        ];
    }
}
