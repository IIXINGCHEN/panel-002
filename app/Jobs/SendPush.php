<?php

namespace App\Jobs;

use App\Models\PushDevice;
use App\Support\Push\Apns;
use App\Support\Push\ApnsBusy;
use App\Support\Push\PushMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/** One alert to one phone. A phone that's gone (the app was deleted) is taken off. */
class SendPush implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 4;

    public int $timeout = 60;

    public function __construct(public int $deviceId, public PushMessage $message) {}

    public function handle(Apns $apns): void
    {
        $device = PushDevice::query()->find($this->deviceId);
        if ($device === null || ! Apns::ready()) {
            return;
        }

        try {
            $there = $apns->send($device, $this->message);
        } catch (ApnsBusy $e) {
            if ($this->attempts() >= $this->tries) {
                Log::warning('Phone alert not sent', ['device' => $device->id, 'error' => $e->getMessage()]);

                return;
            }
            $this->release([15, 60, 300][$this->attempts() - 1] ?? 300);

            return;
        }

        $there ? $device->forceFill(['last_sent_at' => now()])->save() : $device->delete();
    }
}
