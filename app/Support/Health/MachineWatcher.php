<?php

namespace App\Support\Health;

use App\Enums\MachineEnvironment;
use App\Models\Activity;
use App\Models\Machine;
use App\Models\MachineSample;
use App\Support\Integrations\Incidents\IncidentRouter;
use App\Support\Monitors\MonitorAlerts;
use Throwable;

class MachineWatcher
{
    public const OFFLINE_ALERT_SECONDS = 300;

    public const DISK_ALERT = 90;

    public const DISK_CLEAR = 85;

    public const MEMORY_ALERT = WorkspaceHealth::MEMORY_WARN;

    public const MEMORY_ALERT_MINUTES = 10;

    public const MEMORY_CLEAR = 85;

    public const CPU_ALERT = 90;

    public const CPU_ALERT_MINUTES = 10;

    public const CPU_CLEAR = 80;

    public function __construct(
        private readonly MonitorAlerts $alerts,
        private readonly ServiceWatcher $services,
        private readonly BackupWatcher $backups,
    ) {}

    public function run(): int
    {
        $sent = 0;

        Machine::query()
            ->with('workspace')
            ->whereNotNull('uid')
            ->whereNotNull('last_seen_at')
            ->chunkById(200, function ($machines) use (&$sent): void {
                foreach ($machines as $machine) {
                    // One machine's check failing (a report it sent in a shape nothing expects,
                    // say) must never stop the machines after it, in other workspaces too.
                    try {
                        if ($machine->workspace->isActive()) {
                            $sent += $this->check($machine);
                        }
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });

        return $sent;
    }

    public function check(Machine $machine): int
    {
        $state = $machine->alert_state ?? [];
        $before = $state;
        $sent = 0;
        $url = $machine->workspace->url('/machines/'.$machine->id);
        $quiet = $machine->last_seen_at->lt(now()->subSeconds(self::OFFLINE_ALERT_SECONDS));
        $online = $machine->isOnline();

        $watchOffline = $machine->environment !== MachineEnvironment::Development;
        $maintenance = $machine->inMaintenance();

        if ($quiet && $watchOffline && ! isset($state['offline']) && $machine->last_seen_at->lt(now()->subDay())) {
            $state['offline'] = $machine->last_seen_at->getTimestamp();
        } elseif ($quiet && $watchOffline && ! isset($state['offline']) && ! $maintenance) {
            $state['offline'] = $machine->last_seen_at->getTimestamp();
            Activity::system($machine->workspace_id, 'machine.offline', $machine->name, $machine);
            $this->alerts->notify($machine->workspace, 'machine.offline', "{$machine->name} stopped reporting", [
                "Nothing from it since {$machine->last_seen_at->diffForHumans()}.",
                'It may be down or unreachable, or the ServerOS daemon stopped. Check it in your provider’s console; if it’s running, restart the daemon with “systemctl restart serverosd”.',
            ], $url, true, 'Open the machine', ['machine' => ['id' => $machine->id, 'name' => $machine->name]]);
            app(IncidentRouter::class)->machineOffline($machine);
            $sent++;
        } elseif ($online && isset($state['offline'])) {
            $seconds = now()->getTimestamp() - $state['offline'];
            unset($state['offline']);
            Activity::system($machine->workspace_id, 'machine.online', $machine->name, $machine, ['seconds' => $seconds]);
            app(IncidentRouter::class)->machineOnline($machine, $seconds);
            $subject = "{$machine->name} is reporting again";
            $lines = ['Back after '.MonitorAlerts::duration($seconds).' without a report.'];
            $about = ['machine' => ['id' => $machine->id, 'name' => $machine->name]];
            $maintenance
                ? $this->alerts->resolvedQuietly($machine->workspace, 'machine.online', $subject, $lines, $url, 'Open the machine', $about)
                : $this->alerts->notify($machine->workspace, 'machine.online', $subject, $lines, $url, false, 'Open the machine', $about);
            $sent += $maintenance ? 0 : 1;
        }

        if ($online && $machine->disk_percent !== null) {
            if ($machine->disk_percent >= self::DISK_ALERT && ! isset($state['disk']) && ! $maintenance) {
                $state['disk'] = now()->getTimestamp();
                $disk = $machine->volumes()[0] ?? null;
                $free = $disk ? WorkspaceHealth::bytes($disk['total'] - $disk['used']) : null;
                Activity::system($machine->workspace_id, 'machine.disk_full', $machine->name, $machine, ['percent' => $machine->disk_percent, 'mount' => $disk['mount'] ?? null]);
                $this->alerts->notify($machine->workspace, 'machine.disk', "{$machine->name}’s disk is {$machine->disk_percent}% full", [
                    ($disk ? ($disk['mount'] === '/' ? 'The main disk' : "The disk at {$disk['mount']}")." has {$free} left." : 'It’s nearly out of space.'),
                    'When it fills, databases stop writing and apps usually crash. “See what’s using it” on the machine’s page shows what’s filling it and what’s safe to clear, or resize the disk.',
                ], $url, true, 'Open the machine', ['machine' => ['id' => $machine->id, 'name' => $machine->name, 'disk_percent' => $machine->disk_percent]]);
                $sent++;
            } elseif ($machine->disk_percent < self::DISK_CLEAR && isset($state['disk'])) {
                unset($state['disk']);
            }
        }

        $sent += $this->memory($machine, $state, $online && ! $maintenance, $url);
        $sent += $this->cpu($machine, $state, $online && ! $maintenance, $url);

        if ($online) {
            $services = $state['services'] ?? [];
            // What it reported about its services is the machine's own to write; its offline,
            // disk, memory and CPU alerts above are still kept if reading that fails.
            try {
                $sent += $this->services->check($machine, $services, $maintenance);
                $state['services'] = $services;
            } catch (Throwable $e) {
                report($e);
            }
        }

        try {
            $sent += $this->backups->check($machine, $state, $maintenance);
        } catch (Throwable $e) {
            report($e);
        }

        if ($state !== $before) {
            $machine->forceFill(['alert_state' => $state === [] ? null : $state])->saveQuietly();
        }

        return $sent;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function memory(Machine $machine, array &$state, bool $watch, string $url): int
    {
        $total = (int) ($machine->facts['memory_bytes'] ?? 0);
        if (! $watch || $total <= 0 || $machine->memory_used_mb === null) {
            unset($state['memory_high']);

            return 0;
        }
        $percent = (int) floor($machine->memory_used_mb * 1048576 / $total * 100);
        $extra = ['machine' => ['id' => $machine->id, 'name' => $machine->name, 'memory_percent' => $percent]];

        if ($percent >= self::MEMORY_ALERT) {
            $state['memory_high'] ??= now()->getTimestamp();
            if (isset($state['memory']) || now()->getTimestamp() - $state['memory_high'] < self::MEMORY_ALERT_MINUTES * 60) {
                return 0;
            }
            $state['memory'] = now()->getTimestamp();
            $this->alerts->notify($machine->workspace, 'machine.memory', "{$machine->name} is using {$percent}% of its memory", [
                'It’s been over '.self::MEMORY_ALERT.'% for '.MonitorAlerts::duration(now()->getTimestamp() - $state['memory_high']).'.',
                'When memory runs out, Linux stops the biggest process, often your database. See which service uses most on the machine page, then give it a limit or move to a bigger server.',
            ], $url, true, 'Open the machine', $extra);

            return 1;
        }

        unset($state['memory_high']);
        if ($percent < self::MEMORY_CLEAR) {
            if (isset($state['memory'])) {
                unset($state['memory']);
                $this->alerts->notify($machine->workspace, 'machine.memory_ok', "{$machine->name}’s memory is back to normal", [
                    "It’s using {$percent}% now.",
                ], $url, false, 'Open the machine', $extra);

                return 1;
            }
        }

        return 0;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function cpu(Machine $machine, array &$state, bool $watch, string $url): int
    {
        $percent = $machine->cpu_percent;
        if (! $watch || $percent === null) {
            unset($state['cpu_high']);

            return 0;
        }

        $extra = ['machine' => ['id' => $machine->id, 'name' => $machine->name, 'cpu_percent' => $percent]];
        if ($percent >= self::CPU_ALERT) {
            $now = now()->getTimestamp();
            $state['cpu_high'] ??= $now;
            if (isset($state['cpu'])) {
                return 0;
            }
            // The watcher only sees the last reading, so a dip between its runs shows up in the
            // minute averages instead: one below the threshold since the window began restarts it.
            // The minute the window began counts too, so a window that starts mid-minute can
            // restart once before its first full minute.
            $dipped = MachineSample::query()->where('machine_id', $machine->id)
                ->where('ts', '>=', intdiv($state['cpu_high'], 60) * 60)
                ->where('cpu', '<', self::CPU_ALERT)
                ->exists();
            if ($dipped) {
                $state['cpu_high'] = $now;
            }
            $seconds = $now - $state['cpu_high'];
            if ($seconds < self::CPU_ALERT_MINUTES * 60) {
                return 0;
            }

            $state['cpu'] = $now;
            $this->alerts->notify($machine->workspace, 'machine.cpu', "{$machine->name}’s CPU usage is at {$percent}%", [
                'CPU usage has stayed at or above '.self::CPU_ALERT.'% for '.MonitorAlerts::duration($seconds).'.',
                'Check which services are using the most CPU on the machine page.',
            ], $url, true, 'Open the machine', $extra);

            return 1;
        }

        unset($state['cpu_high']);
        if ($percent < self::CPU_CLEAR && isset($state['cpu'])) {
            unset($state['cpu']);
            $this->alerts->notify($machine->workspace, 'machine.cpu_ok', "{$machine->name}’s CPU usage is back to normal", [
                "It’s at {$percent}% now.",
            ], $url, false, 'Open the machine', $extra);

            return 1;
        }

        return 0;
    }
}
