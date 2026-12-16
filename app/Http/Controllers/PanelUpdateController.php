<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\PanelUpdate;
use App\Models\Workspace;
use App\Support\Audit\Audited;
use App\Support\Audit\NotAudited;
use App\Support\Edition;
use App\Support\Updates\PanelUpdates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use RuntimeException;

class PanelUpdateController extends Controller
{
    public function show(Request $request, Workspace $workspace): JsonResponse
    {
        abort_unless(Edition::installAdmin($request->user(), $workspace), 404);

        return response()->json(PanelUpdates::props());
    }

    #[NotAudited('Only asks GitHub for recent releases')]
    public function check(Request $request, Workspace $workspace): RedirectResponse
    {
        abort_unless(Edition::installAdmin($request->user(), $workspace), 404);

        $check = PanelUpdates::check();
        $available = PanelUpdates::available();
        Inertia::flash('toast', match (true) {
            ! $check['reached'] => ['type' => 'warning', 'message' => __('Couldn’t reach :host to check for updates.', ['host' => (string) parse_url((string) config('serveros.updates.feed_url'), PHP_URL_HOST)])],
            $available !== null => ['type' => 'success', 'message' => __('ServerOS :version is out.', ['version' => $available['version']])],
            default => ['type' => 'success', 'message' => __('ServerOS is up to date.')],
        });

        return back();
    }

    #[Audited]
    public function store(Request $request, Workspace $workspace): RedirectResponse
    {
        abort_unless(Edition::installAdmin($request->user(), $workspace), 404);

        $data = $request->validate([
            'version' => ['sometimes', 'required', 'string', 'max:40'],
            'confirm_rollback' => ['sometimes', 'boolean'],
            'run_at' => ['nullable', 'date', 'after:now', 'before_or_equal:'.now()->addDays(30)->toIso8601String()],
        ]);

        try {
            $update = PanelUpdates::request(
                $workspace, $request->user(), $data['version'] ?? null, $request->boolean('confirm_rollback'),
                isset($data['run_at']) ? Date::parse($data['run_at'])->utc() : null,
            );
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['update' => $e->getMessage()]);
        }

        Activity::record($workspace, 'panel.update', $update->version, meta: [
            'from' => $update->from_version,
            'run_at' => $update->run_at?->toIso8601String(),
        ]);
        Inertia::flash('toast', ['type' => 'success', 'message' => $update->run_at
            ? __('Update scheduled.')
            : __('Updating to :version. It starts within a minute.', ['version' => $update->version])]);

        return back();
    }

    #[Audited]
    public function cancel(Request $request, Workspace $workspace, PanelUpdate $update): RedirectResponse
    {
        abort_unless(Edition::installAdmin($request->user(), $workspace), 404);

        if (! PanelUpdates::cancel($update)) {
            throw ValidationException::withMessages(['update' => __('This update can no longer be cancelled.')]);
        }

        Activity::record($workspace, 'panel.update_cancelled', $update->version);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Cancelled')]);

        return back();
    }
}
