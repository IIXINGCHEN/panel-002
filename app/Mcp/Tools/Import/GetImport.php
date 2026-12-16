<?php

namespace App\Mcp\Tools\Import;

use App\Enums\WorkspacePermission;
use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\Import;
use App\Support\Imports\Imports;

final class GetImport extends Tool
{
    public function name(): string
    {
        return 'get_import';
    }

    public function title(): string
    {
        return 'Get an import';
    }

    public function description(): string
    {
        return 'Shows an import from Dokploy or Coolify: whether it’s still reading, why it failed (on a read one, error is why reading it again didn’t work, and the services are what it read before; with errorField move, it’s why the last move stopped before it was through), or, once read, each service it read with what it becomes in ServerOS (target is the app name) and its state: ready, input (it needs something first, said in its notes, like connecting GitHub or joining a server) or skip (it can’t be imported yet). import.moving is true while a move is queued or running, before or between its services’ deploys. Leave out import for the workspace’s recent imports. Env values and passwords are never shown.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'import' => Schema::integer('The import’s id, as import_from_dokploy returned it.', minimum: 1),
        ]);
    }

    public function permission(): WorkspacePermission
    {
        return WorkspacePermission::ManageSettings;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, ['import' => ['sometimes', 'nullable', 'integer', 'min:1']]);
        if (! isset($data['import'])) {
            return ['imports' => Imports::recent($context->workspace)];
        }
        $import = Import::query()->where('workspace_id', $context->workspace->id)->whereKey($data['import'])->first();
        if ($import === null) {
            throw new ToolError('No import #'.$data['import'].' in this workspace. Leave out import to list recent ones.');
        }

        return [
            'import' => Imports::present($import),
            'preview' => Imports::preview($import),
            'moves' => Imports::moves($import),
            'url' => $context->url("/imports/{$import->id}"),
        ];
    }
}
