<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Jobs\SendPush;
use App\Models\AccountEvent;
use App\Support\Admin\Impersonation;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\Push\Apns;
use App\Support\Push\PushDevices;
use App\Support\Push\PushMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Alerts on the phone the ServerOS app is on. The app hands the page the
 * phone's token (resources/js/native/push.ts), and the page sends it here:
 * when someone turns alerts on, and each time the app starts after that, as
 * the token can change.
 */
class PushDeviceController extends Controller
{
    #[Audited]
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:200', 'regex:/^[0-9a-fA-F]{64,200}$/'],
            'app' => ['required', 'string', Rule::in(Apns::apps())],
            'sandbox' => ['required', 'boolean'],
            'name' => ['nullable', 'string', 'max:100'],
            'asked' => ['sometimes', 'boolean'],
        ]);
        abort_unless(Apns::ready(), 404);
        // Staff looking at someone's account must not get that person's alerts.
        abort_if(Impersonation::active($request), 403);

        ['device' => $device, 'new' => $new] = PushDevices::add($request, $request->user(), [
            'token' => $data['token'],
            'app' => $data['app'],
            'sandbox' => (bool) $data['sandbox'],
            'name' => $data['name'] ?? null,
        ]);

        if ($new) {
            AccountEvent::record($request->user(), 'phone_alerts.on', ['name' => $device->name]);
        } else {
            AuditContext::nothingChanged();
        }
        // Turned on by hand: one alert back shows it works.
        if ($data['asked'] ?? false) {
            SendPush::dispatch($device->id, new PushMessage(
                title: (string) __('Alerts are on'),
                body: (string) __('This phone tells you when something breaks, and when it’s fixed.'),
                path: '/',
                thread: 'account',
            ));
        }

        return response()->json(['on' => true]);
    }

    #[Audited]
    public function destroy(Request $request): JsonResponse
    {
        $name = PushDevices::current($request)?->name;
        if (PushDevices::forget($request->session())) {
            AccountEvent::record($request->user(), 'phone_alerts.off', ['name' => $name]);
        } else {
            AuditContext::nothingChanged();
        }

        return response()->json(['on' => false]);
    }
}
