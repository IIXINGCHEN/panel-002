<?php

namespace App\Mcp\Tools\Machine;

use App\Mcp\McpContext;
use App\Mcp\ToolError;
use App\Models\Integration;
use App\Support\Integrations\Capability;
use App\Support\Integrations\Servers\CloudServers;
use App\Support\Integrations\Servers\ServerRules;
use Illuminate\Support\Collection;

final class CloudAccounts
{
    /** @return Collection<int, Integration> the accounts whose servers are made from the provider's own types */
    public static function all(McpContext $context): Collection
    {
        return $context->workspace->integrations()->orderBy('id')->get()
            ->filter(fn (Integration $account) => $account->provider()->can(Capability::CreateServers)
                && CloudServers::manager($account)?->rules()->sizing === ServerRules::SIZING_TYPES)
            ->values();
    }

    public static function find(McpContext $context, mixed $reference): Integration
    {
        $reference = trim((string) $reference);
        $accounts = self::all($context);
        $found = $accounts->first(fn (Integration $account) => (string) $account->id === $reference);
        if ($found !== null) {
            return $found;
        }

        $matches = $accounts->filter(fn (Integration $account) => mb_strtolower($account->label) === mb_strtolower($reference));
        if ($matches->count() > 1) {
            throw new ToolError("Several cloud accounts are called “{$reference}”: ".$matches->map(fn (Integration $account) => "#{$account->id}")->implode(', ').'. Use the id.');
        }

        return $matches->first() ?? throw new ToolError("No cloud account “{$reference}” in {$context->workspace->name} that can make servers. list_cloud_accounts shows them.");
    }
}
