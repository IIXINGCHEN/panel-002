<?php

namespace App\Jobs;

use App\Models\Machine;
use App\Support\DaemonGatewayClient;
use App\Support\DaemonJobQueue;
use App\Support\Logs\LogSkipRules;
use App\Support\Machines\MachinePolicies;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;

/**
 * A machine has another daemon now (a move of a whole machine swapped the
 * hardware its row describes): the machine's policy and the logs it keeps
 * to itself are sent to it. The copy brings the source's daemon.toml, so
 * the new machine's daemon mostly has them already; this covers the old
 * machine, which now follows the "(old)" row's settings, and anything
 * changed after the last copy. Traffic settings aren't sent: they come with
 * the copy (the daemon's state and the web server's own config). A policy
 * that can't reach it yet is sent when it next says hello.
 */
class ResendMachineSettings implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public int $machineId) {}

    public function handle(DaemonGatewayClient $gateway): void
    {
        $machine = Machine::query()->find($this->machineId);
        if ($machine === null) {
            return;
        }
        MachinePolicies::sync($machine);

        $rules = $machine->log_skip;
        if ($rules !== null && ! LogSkipRules::isEmpty($rules) && DaemonJobQueue::canSkipLogs($machine)) {
            try {
                $gateway->control($machine, ['type' => 'reconfigure', 'log_skip' => $rules]);
            } catch (RuntimeException) {
                // Offline: the rules stay on the machine's page, to save again once it's back.
            }
        }
    }
}
