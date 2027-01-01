<?php

namespace App\Support\Machines;

use App\Models\Activity;
use App\Models\DaemonRelease;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\DaemonUpdates;
use App\Support\Monitors\MonitorAlerts;
use App\Support\Updates\DaemonNotes;

final class DaemonUpdateNotices
{
    public function __construct(private readonly MonitorAlerts $alerts) {}

    /** @param  list<Machine>  $machines */
    public function waiting(Workspace $workspace, DaemonRelease $release, array $machines): void
    {
        if ($machines === []) {
            return;
        }
        $count = count($machines);
        $names = collect($machines)->pluck('name')->take(5)->implode(', ').($count > 5 ? ' '.__('and :count more', ['count' => $count - 5]) : '');
        Activity::system($workspace->id, 'daemon.update_waiting', $release->version, meta: ['machines' => $count]);

        $lines = [
            $count === 1
                ? "{$names} waits for you to approve it: its policy asks first."
                : "{$count} machines wait for you to approve it, because their policy asks first: {$names}.",
            'Open a machine’s settings to see what’s in it and install it, or install it on every machine a policy covers from Settings › Machine policies.',
        ];
        $oldest = collect($machines)->pluck('daemon_version')->filter()->sort(DaemonRelease::compare(...))->first();
        $changes = array_merge(...array_column(DaemonNotes::between($oldest, $release->version), 'changes'));
        if ($changes !== []) {
            $lines[] = 'What changes: '.implode('; ', array_slice($changes, 0, 5)).(count($changes) > 5 ? '; and '.(count($changes) - 5).' more' : '').'.';
        }
        if ($release->notes_url !== null) {
            $lines[] = ($changes === [] ? 'What’s in it' : 'All of it').": {$release->notes_url}";
        }
        $this->alerts->notify($workspace, 'daemon.update_waiting', "Daemon {$release->version} is ready to install", $lines,
            $workspace->url('/settings/machine-policies'), false, 'Review the update',
            ['release' => ['version' => $release->version, 'notes' => $release->notes_url], 'machines' => $count]);
    }

    public function updated(Machine $machine, string $from, string $to): void
    {
        if (! DaemonUpdates::newer($to, $from)) {
            return;
        }
        Activity::system($machine->workspace_id, 'machine.daemon_updated', $machine->name, $machine, ['from' => $from, 'to' => $to]);
    }
}
