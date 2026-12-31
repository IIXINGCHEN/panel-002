<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\WidgetDevice;
use App\Support\Widgets\WidgetDevices;
use App\Support\Widgets\WidgetFeed;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** What the ServerOS app's widgets read, with the key their phone has (WidgetDevices). */
class WidgetController extends Controller
{
    public function __construct(private readonly WidgetFeed $feed) {}

    /** What there is to pick from, while someone edits a widget. */
    public function choices(Request $request): JsonResponse
    {
        $search = $request->query('q');

        return $this->answer($this->feed->choices($this->device($request)->user, is_string($search) ? mb_substr(trim($search), 0, 100) : ''));
    }

    public function show(Request $request): JsonResponse
    {
        $list = function (string $name) use ($request): array {
            $value = $request->query($name);

            return is_string($value) && $value !== '' ? array_slice(explode(',', $value), 0, WidgetFeed::PICKS) : [];
        };
        $ids = fn (string $name): array => array_map(intval(...), array_values(array_filter($list($name), ctype_digit(...))));

        return $this->answer($this->feed->read($this->device($request)->user, $ids('machines'), $ids('monitors'), $list('workspaces')));
    }

    /** The app was pointed at another panel, or forgot this one. */
    public function destroy(Request $request): JsonResponse
    {
        $this->device($request)->delete();

        return $this->answer(['on' => false]);
    }

    private function device(Request $request): WidgetDevice
    {
        $device = WidgetDevices::find($request->bearerToken());
        abort_if($device === null || $device->user->suspended_at !== null, 401);
        WidgetDevices::used($device);

        return $device;
    }

    /** @param  array<string, mixed>  $data */
    private function answer(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'no-store');
    }
}
