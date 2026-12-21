<?php

namespace App\Mcp\Tools\Machine;

use App\Enums\WorkspacePermission;
use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\IntegrationOperation;
use App\Support\Integrations\Servers\ServerOperations;

final class GetCloudServerOperation extends Tool
{
    public function name(): string
    {
        return 'get_cloud_server_operation';
    }

    public function title(): string
    {
        return 'Check on a cloud server being made';
    }

    public function description(): string
    {
        return 'Follows a server being made with create_cloud_server, by its operation’s id. state is queued, running, done (it joined; machineId is its machine) or failed (error says why). steps has each part (create, boot, install) as todo, current, done or failed. A server that failed after it was made is still in the cloud account, and billed: tell the person to look at it there.';
    }

    public function inputSchema(): array
    {
        return Schema::object(['operation' => Schema::integer('The operation’s id, from create_cloud_server.', 1)], ['operation']);
    }

    public function permission(): WorkspacePermission
    {
        return WorkspacePermission::ManageMachines;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, ['operation' => ['required', 'integer', 'min:1']]);
        ServerOperations::expireLost();

        $operation = IntegrationOperation::query()
            ->where('kind', ServerOperations::CREATE)
            ->whereHas('integration', fn ($query) => $query->where('workspace_id', $context->workspace->id))
            ->find((int) $data['operation']);

        return CloudServerView::operation($operation ?? throw new ToolError("No cloud server operation #{$data['operation']} in {$context->workspace->name}. create_cloud_server starts one."));
    }
}
