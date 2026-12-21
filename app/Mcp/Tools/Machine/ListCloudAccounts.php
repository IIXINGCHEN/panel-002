<?php

namespace App\Mcp\Tools\Machine;

use App\Enums\WorkspacePermission;
use App\Mcp\McpContext;
use App\Mcp\Tool;
use App\Models\Integration;

final class ListCloudAccounts extends Tool
{
    public function name(): string
    {
        return 'list_cloud_accounts';
    }

    public function title(): string
    {
        return 'List cloud accounts';
    }

    public function description(): string
    {
        return 'Lists the workspace’s connected cloud accounts that create_cloud_server can make servers in, like a Hetzner Cloud project. Each has its id, provider, name and status (connected, or failing when the provider refused its sign-in the last time it was checked). Accounts whose servers are sized by hand (Proxmox VE) aren’t listed: make those in the dashboard. People connect accounts on the Integrations page.';
    }

    public function permission(): WorkspacePermission
    {
        return WorkspacePermission::ManageMachines;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        return [
            'accounts' => CloudAccounts::all($context)->map(fn (Integration $account) => [
                'id' => $account->id,
                'provider' => $account->provider,
                'name' => $account->label,
                'status' => $account->status,
            ])->all(),
            'url' => $context->url('/integrations'),
        ];
    }
}
