<?php

namespace App\Mcp\Tools\Machine;

use App\Enums\WorkspacePermission;
use App\Mcp\McpContext;
use App\Mcp\Tool;
use App\Support\Extensions\Extensions;
use App\Support\Servers\SetupProfile;

final class ListSetupProfiles extends Tool
{
    public function __construct(private readonly Extensions $extensions) {}

    public function name(): string
    {
        return 'list_setup_profiles';
    }

    public function title(): string
    {
        return 'List setup profiles';
    }

    public function description(): string
    {
        return 'Lists the setup profiles this panel has: things a new cloud server can install on its first start, after ServerOS. Each has its key, label, description and the fields it takes (name, description, required). Give one to create_cloud_server as setup. The list is empty when the panel has none.';
    }

    public function permission(): WorkspacePermission
    {
        return WorkspacePermission::ManageMachines;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        return ['profiles' => array_map(fn (SetupProfile $profile) => $profile->toArray(), array_values($this->extensions->setupProfiles()))];
    }
}
