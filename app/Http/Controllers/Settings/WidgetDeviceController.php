<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\AccountEvent;
use App\Support\Admin\Impersonation;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\Widgets\WidgetDevices;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The key the ServerOS app's widgets read with. The app itself asks, each
 * time it starts signed in, from outside the page's own scripts
 * (mobile/ios WidgetKey.swift); no page ever sees one.
 */
class WidgetDeviceController extends Controller
{
    #[Audited]
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current' => ['nullable', 'string', 'max:100'],
            'name' => ['nullable', 'string', 'max:100'],
        ]);
        // Staff looking at someone's account must not get that person's servers on their phone.
        abort_if(Impersonation::active($request), 403);

        $key = WidgetDevices::add($request, $request->user(), $data['current'] ?? null, $data['name'] ?? null);
        if ($key !== null) {
            AccountEvent::record($request->user(), 'widgets.on', ['name' => $data['name'] ?? null]);
        } else {
            AuditContext::nothingChanged();
        }

        return response()->json(['key' => $key])->header('Cache-Control', 'no-store');
    }
}
