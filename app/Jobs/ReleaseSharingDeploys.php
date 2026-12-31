<?php

namespace App\Jobs;

use App\Models\Machine;
use App\Support\DaemonJobQueue;
use App\Support\Updates\PanelPorts;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Sends the deploys that waited for the panel to share its ports, as soon as the machine is connected again. */
class ReleaseSharingDeploys implements ShouldQueue
{
    use Queueable;

    public int $tries = 200;

    public function __construct(public int $machineId) {}

    public function handle(DaemonJobQueue $queue): void
    {
        $machine = Machine::query()->find($this->machineId);
        if ($machine !== null && ! PanelPorts::release($machine, $queue)) {
            $this->release(3);
        }
    }
}
