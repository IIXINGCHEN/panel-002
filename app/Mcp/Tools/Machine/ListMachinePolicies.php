<?php

namespace App\Mcp\Tools\Machine;

use App\Mcp\McpContext;
use App\Mcp\Tool;
use App\Models\MachinePolicy;
use App\Support\Machines\MachinePolicies;

final class ListMachinePolicies extends Tool
{
    public function name(): string
    {
        return 'list_machine_policies';
    }

    public function title(): string
    {
        return 'List machine policies';
    }

    public function description(): string
    {
        return 'Lists the workspace’s machine policies: named sets of what a machine’s daemon does. Each has discovery (finds running services on its own), logs (sends service logs), logIpMasking (off, partial or hash), securityWatch (reads SSH settings and failed sign-ins), errorReports (the daemon sends its crash and error reports, scrubbed), statusPageNewServices (a new status page shows services as they’re found), dockerCleanup (off: Docker clean-up is refused on its machines, so images no container uses stay) and updates (automatic, or approve to wait for someone to install each one), plus how many machines follow it. A machine follows its own policy, else the first policy (by position) whose appliesTo rules match it, else the default (one is marked default). Health (CPU, memory, disk, network) is always sent. Use a policy’s id or name with add_machine or update_machine.';
    }

    public function handle(McpContext $context, array $arguments): array
    {
        MachinePolicies::defaultFor($context->workspace);
        $policies = $context->workspace->machinePolicies()->orderByDesc('is_default')->orderBy('position')->orderBy('id')->get();

        return [
            'policies' => $policies->map(fn (MachinePolicy $policy) => MachinePolicyRefs::present($policy, MachinePolicies::following($policy)->count()))->all(),
            'url' => $context->url('/settings/machine-policies'),
        ];
    }
}
