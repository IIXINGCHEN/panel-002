<?php

namespace App\Jobs;

use App\Models\OtelDestination;
use App\Support\Otel\Sender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

class SendTelemetry implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 100;

    public function __construct(public int $destinationId) {}

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('otel-destination:'.$this->destinationId))->dontRelease()->expireAfter(120)];
    }

    public function handle(Sender $sender): void
    {
        $destination = OtelDestination::query()->with('workspace')->find($this->destinationId);
        if ($destination !== null) {
            $sender->run($destination);
        }
    }
}
