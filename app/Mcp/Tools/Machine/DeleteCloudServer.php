<?php

namespace App\Mcp\Tools\Machine;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\BackupDestination;
use App\Support\Integrations\Capability;
use App\Support\Integrations\IntegrationFailed;
use App\Support\Integrations\Servers\CloudServers;
use App\Support\Integrations\Servers\ServerOperations;
use App\Support\Machines\MachineMoves;

final class DeleteCloudServer extends Tool
{
    public function name(): string
    {
        return 'delete_cloud_server';
    }

    public function title(): string
    {
        return 'Delete a machine and its cloud server';
    }

    public function description(): string
    {
        return 'Deletes a machine’s server at its cloud provider, with everything on its disk, and removes the machine from ServerOS. Only for machines linked to a server in a connected cloud account; remove_machine disconnects any machine and leaves its server running. Can’t be undone: ask the person first, then pass confirm set to the machine’s name exactly. With confirm empty ("") it changes nothing and says what would go.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'machine' => Schema::machine(),
            'confirm' => Schema::confirm('the machine’s name'),
        ], ['machine', 'confirm']);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function destructive(): bool
    {
        return true;
    }

    public function openWorld(): bool
    {
        return true;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, [
            'machine' => ['required', ServerWork::reference()],
            'confirm' => ['nullable', 'string', 'max:200'],
        ]);
        $machine = $context->machine($data['machine']);
        [$server, $manager] = CloudServers::able($machine, Capability::DeleteServers)
            ?? throw new ToolError("{$machine->name} isn’t linked to a cloud server that can be deleted from here. remove_machine takes it off ServerOS and leaves its server running.");
        if (ServerOperations::busy($machine)) {
            throw new ToolError('Something else is changing this server. Wait for it to finish.');
        }
        if (($moving = MachineMoves::blocksRemoval($machine)) !== null) {
            throw new ToolError($moving.' Nothing was changed.');
        }

        $provider = $server->integration->provider()->name();
        $destinations = BackupDestination::query()->where('workspace_id', $context->workspace->id)->where('machine_id', $machine->id)->pluck('name');
        ServerWork::confirm($data, $machine->name, 'machine', "This deletes the server at {$provider} with everything on it, and removes the machine from ServerOS. This can’t be undone."
            .($destinations->isEmpty() ? '' : ' The backups other machines keep on it go too: '.$destinations->map(fn (string $name) => "“{$name}”")->implode(', ').'.'));

        try {
            $manager->delete($server->integration, $server->server_id);
        } catch (IntegrationFailed $e) {
            throw new ToolError($e->getMessage().' Nothing was removed.');
        }

        $deleted = ['id' => $machine->id, 'name' => $machine->name];
        $context->record('machine.server_delete', $machine->name, meta: ['provider' => $provider, 'kept' => false]);
        $server->delete();
        $machine->delete();

        return [
            'deleted' => $deleted,
            'server' => ['id' => $server->server_id, 'account' => $server->integration_id, 'provider' => $provider],
            'note' => "Deleted {$deleted['name']} and its server at {$provider}.",
        ];
    }
}
