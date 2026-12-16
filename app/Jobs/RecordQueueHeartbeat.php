<?php

namespace App\Jobs;

use App\Support\Heartbeat;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;

class RecordQueueHeartbeat implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    // Let the scheduler send a new one if the pending job is lost or the queue is cleared, well
    // inside the 45 minutes after which the worker counts as stopped.
    public int $uniqueFor = 1800;

    public function handle(): void
    {
        Heartbeat::Worker->record();
    }
}
