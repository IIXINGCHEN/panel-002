<?php

namespace App\Mcp;

use App\Enums\WorkspacePermission;
use Illuminate\Support\Facades\Validator;

abstract class Tool
{
    abstract public function name(): string;

    abstract public function title(): string;

    abstract public function description(): string;

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>|list<mixed>|string
     */
    abstract public function handle(McpContext $context, array $arguments): array|string;

    /**
     * What one call does, as Ask AI shows it in its steps and when it asks for approval.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function callTitle(array $arguments): string
    {
        return $this->title();
    }

    /**
     * What a call that changes something would do, shown to whoever is asked
     * to approve it. A call that can't work throws a ToolError here, so it's
     * put right before anyone is asked. A `check` is a list of doubts about it,
     * which go back to whoever wrote it once each: one with a name counts as
     * the same doubt however it's put. With an `instead`, those are the
     * arguments to ask the person about if whoever wrote it says no more.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>|null
     */
    public function preview(McpContext $context, array $arguments): ?array
    {
        return null;
    }

    /** How much of its answer Ask AI's model reads, in characters. */
    public function readable(): int
    {
        return 6_000;
    }

    /** @return array<string, mixed> */
    public function inputSchema(): array
    {
        return Schema::object();
    }

    /** @return list<string> arguments not in the schema that the tool still answers with a helpful error */
    public function helpfulArguments(): array
    {
        return [];
    }

    public function scope(): string
    {
        return Scopes::READ;
    }

    /** Whether the tool is switched on here at all: off, it isn't listed and can't be called. */
    public function enabled(): bool
    {
        return true;
    }

    public function permission(): ?WorkspacePermission
    {
        return $this->scope() === Scopes::READ ? null : WorkspacePermission::ManageMachines;
    }

    public function destructive(): bool
    {
        return false;
    }

    public function idempotent(): bool
    {
        return $this->scope() === Scopes::READ;
    }

    public function openWorld(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'title' => $this->title(),
            'description' => $this->description(),
            'inputSchema' => $this->inputSchema(),
            'annotations' => [
                'title' => $this->title(),
                'readOnlyHint' => $this->scope() === Scopes::READ,
                'destructiveHint' => $this->destructive(),
                'idempotentHint' => $this->idempotent(),
                'openWorldHint' => $this->openWorld(),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $rules
     * @param  array<string, string>  $messages
     * @return array<string, mixed>
     */
    protected function validate(array $arguments, array $rules, array $messages = []): array
    {
        $validator = Validator::make($arguments, $rules, $messages);
        if ($validator->fails()) {
            throw new ToolError('Invalid arguments: '.implode(' ', $validator->errors()->all()));
        }

        return $validator->validated();
    }
}
