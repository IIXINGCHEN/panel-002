<?php

namespace App\Mcp\Tools\Machine;

use App\Enums\WorkspacePermission;
use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Support\Integrations\IntegrationFailed;
use App\Support\Integrations\Servers\CloudServers;
use App\Support\Integrations\Servers\ServerImage;
use App\Support\Integrations\Servers\ServerLocation;
use App\Support\Integrations\Servers\ServerType;
use App\Support\Integrations\Servers\SshKey;

final class GetCloudAccountOptions extends Tool
{
    public function name(): string
    {
        return 'get_cloud_account_options';
    }

    public function title(): string
    {
        return 'See what a cloud account can make';
    }

    public function description(): string
    {
        return 'Says what create_cloud_server can make in a cloud account, as the provider has it now: locations, types, images (systems) and the SSH keys kept at the provider. A type lists the locations it can be made in, with prices by location (price is the lowest of them). A type and an image must have the same architecture.';
    }

    public function inputSchema(): array
    {
        return Schema::object(['account' => self::accountSchema()], ['account']);
    }

    /** @return array<string, mixed> */
    public static function accountSchema(): array
    {
        return Schema::string('The cloud account: its id or name, from list_cloud_accounts.', maxLength: 120);
    }

    public function permission(): WorkspacePermission
    {
        return WorkspacePermission::ManageMachines;
    }

    public function openWorld(): bool
    {
        return true;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, ['account' => ['required', ServerWork::reference()]]);
        ServerWork::throttle($context, 'cloud-options', 30);
        $account = CloudAccounts::find($context, $data['account']);

        try {
            $plans = CloudServers::manager($account)?->plans($account) ?? throw new ToolError('This account can’t make servers.');
        } catch (IntegrationFailed $e) {
            throw new ToolError($e->getMessage());
        }

        return [
            'locations' => array_map(fn (ServerLocation $location) => ['id' => $location->name, 'name' => $location->city, 'country' => $location->country], $plans->locations),
            'types' => array_map(fn (ServerType $type) => self::type($type, $plans->currency), $plans->types),
            'images' => array_map(fn (ServerImage $image) => ['id' => $image->id, 'name' => $image->label, 'architecture' => $image->architecture], $plans->images),
            'sshKeys' => array_map(fn (SshKey $key) => ['id' => $key->id, 'name' => $key->name], $plans->keys),
        ];
    }

    /** @return array<string, mixed> */
    private static function type(ServerType $type, string $currency): array
    {
        $prices = array_map(fn (array $price) => [...$price, 'currency' => $currency], array_intersect_key($type->prices, array_flip($type->locations)));

        return [
            'id' => $type->name,
            'name' => $type->label,
            'cpus' => $type->cores,
            'memoryMb' => (int) round($type->memoryGb * 1024),
            'diskGb' => $type->diskGb,
            'architecture' => $type->architecture,
            'price' => collect($prices)->sortBy('monthly')->first(),
            'prices' => (object) $prices,
            'locations' => $type->locations,
        ];
    }
}
