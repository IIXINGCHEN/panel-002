<?php

namespace App\Listeners;

use App\Support\Push\PushDevices;
use App\Support\Widgets\WidgetDevices;
use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\Events\Logout;

/** Signing out of the app on a phone stops the alerts it was getting, and empties its widgets. */
class StopPhoneAlerts
{
    public function handle(Logout|CurrentDeviceLogout $event): void
    {
        $request = request();
        if ($request->hasSession()) {
            PushDevices::forget($request->session());
            WidgetDevices::forget($request->session());
        }
    }
}
