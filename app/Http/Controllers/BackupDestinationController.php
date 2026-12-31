<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\BackupDestination;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\Backups\BackupDestinations;
use App\Support\Backups\BackupReceivers;
use App\Support\DaemonJobQueue;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class BackupDestinationController extends Controller
{
    #[Audited]
    public function store(Request $request, Workspace $workspace, BackupDestinations $destinations): RedirectResponse
    {
        Gate::authorize('manageMachines', $workspace);
        self::throttle($workspace, $request);

        $type = $request->validate(['type' => ['required', Rule::in(BackupDestination::TYPES)]])['type'];
        $cover = self::machines($request, $workspace);

        if ($type === 's3') {
            $destination = $destinations->addS3($workspace, $request->all());
        } else {
            $data = $request->validate([
                'name' => ['required', 'string', 'max:60'],
                'machine_id' => ['required', 'integer', Rule::exists('machines', 'id')->where('workspace_id', $workspace->id)],
            ]);
            $machine = Machine::query()->whereKey($data['machine_id'])->firstOrFail();
            $destination = $destinations->addMachine($workspace, $data['name'], $machine, $request->user());
        }

        Activity::record($workspace, 'backup_destination.add', $destination->name, meta: ['type' => $type]);
        $covered = $destinations->cover($destination, $cover, $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => ($type === 's3'
            ? "Added {$destination->name}. A test upload went through."
            : "Setting up {$destination->name} to receive backups.")
            .($covered === [] ? '' : ' '.self::covered($covered, $destination))]);

        return back();
    }

    #[Audited]
    public function update(Request $request, Workspace $workspace, BackupDestination $destination, BackupDestinations $destinations): RedirectResponse
    {
        abort_unless($destination->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);
        self::throttle($workspace, $request);

        $before = $destination->name;
        if ($destination->type === 's3') {
            $data = $destinations->s3($request->all(), $destination->settings);
            if ($destinations->elsewhere($destination->settings ?? [], $data['settings'])) {
                // First: a number chosen for one place never removes backups at another.
                Machine::query()->where('backup_destination_id', $destination->id)->update([
                    'backup_destination_keep' => null,
                    'backup_destination_keep_for' => null,
                ]);
            }
            $destination->fill(['name' => $data['name'], 'settings' => $data['settings']])->save();
        } else {
            $destination->fill($request->validate(['name' => ['required', 'string', 'max:60']]))->save();
        }

        if ($destination->wasChanged()) {
            Activity::record($workspace, 'backup_destination.update', $destination->name, meta: array_filter([
                'from' => $destination->wasChanged('name') ? $before : null,
                'settings' => $destination->wasChanged('settings') ?: null,
            ], fn ($v) => $v !== null));
        } else {
            AuditContext::nothingChanged();
        }

        return back();
    }

    #[Audited]
    public function retry(Request $request, Workspace $workspace, BackupDestination $destination, BackupReceivers $receivers, DaemonJobQueue $queue): RedirectResponse
    {
        abort_unless($destination->workspace_id === $workspace->id && $destination->type === 'machine', 404);
        Gate::authorize('manageMachines', $workspace);

        if ($destination->machine !== null && ($reason = $queue->unavailable($destination->machine)) !== null) {
            throw ValidationException::withMessages(['machine_id' => $reason]);
        }
        $receivers->setUp($destination, $request->user());
        Activity::record($workspace, 'backup_destination.retry', $destination->name);

        return back();
    }

    #[Audited]
    public function destroy(Request $request, Workspace $workspace, BackupDestination $destination, BackupDestinations $destinations): RedirectResponse
    {
        abort_unless($destination->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);

        $destinations->remove($destination, $request->user());
        Activity::record($workspace, 'backup_destination.remove', $destination->name);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Removed {$destination->name}. Backups already there are untouched."]);

        return back();
    }

    /** Backs machines without a schedule up to this destination every day. */
    #[Audited]
    public function cover(Request $request, Workspace $workspace, BackupDestination $destination, BackupDestinations $destinations): RedirectResponse
    {
        abort_unless($destination->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);

        $covered = $destinations->cover($destination, self::machines($request, $workspace), $request->user());
        if ($covered === []) {
            AuditContext::nothingChanged();
        } else {
            Inertia::flash('toast', ['type' => 'success', 'message' => self::covered($covered, $destination)]);
        }

        return back();
    }

    /** @return list<int> the machines the person picked to back up there */
    private static function machines(Request $request, Workspace $workspace): array
    {
        $ids = $request->validate([
            'machines' => ['sometimes', 'array', 'max:500'],
            'machines.*' => ['integer', Rule::exists('machines', 'id')->where('workspace_id', $workspace->id)],
        ])['machines'] ?? [];

        return array_values(array_map(intval(...), $ids));
    }

    /** @param  non-empty-list<string>  $names */
    private static function covered(array $names, BackupDestination $destination): string
    {
        return count($names) === 1
            ? "{$names[0]} now backs up to {$destination->name} every day."
            : count($names)." machines now back up to {$destination->name} every day.";
    }

    /** The same limit as the API and MCP, counted together with them. */
    private static function throttle(Workspace $workspace, Request $request): void
    {
        if (($wait = BackupDestinations::throttle($workspace, $request->user())) !== null) {
            throw new ThrottleRequestsException('Too Many Attempts.', headers: ['Retry-After' => $wait]);
        }
    }
}
