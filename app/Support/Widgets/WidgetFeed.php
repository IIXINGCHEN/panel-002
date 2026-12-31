<?php

namespace App\Support\Widgets;

use App\Http\Resources\MachineResource;
use App\Models\Machine;
use App\Models\MachinePackageUpdate;
use App\Models\MachineSample;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Deploys\AppReleases;
use App\Support\Deploys\RecentDeploys;
use App\Support\Health\WorkspaceHealth;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;

/**
 * What the ServerOS app's widgets show: the machines, monitors and workspaces
 * someone can pick, and the numbers of the ones they picked. Only workspaces
 * their sign-in would open, as with API keys.
 */
final class WidgetFeed
{
    /** Of each kind in one search, and in one widget. */
    public const int CHOICES = 60;

    public const int PICKS = 12;

    private const int ISSUES = 4;

    private const int BUSIEST = 8;

    private const int DEPLOYS = 6;

    /** The graphs: the last six hours of a machine, the last day of a monitor. */
    private const int MACHINE_WINDOW = 21600;

    private const int POINTS = 30;

    /**
     * @return array{workspaces: list<array{id: string, name: string}>, machines: list<array{id: int, name: string, workspace: string, workspaceName: string}>, monitors: list<array{id: int, name: string, workspace: string, workspaceName: string}>}
     */
    public function choices(User $user, string $search = ''): array
    {
        $workspaces = $this->workspaces($user);
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], mb_strtolower($search)).'%';
        $ids = $workspaces->modelKeys();
        $machines = Machine::query()->whereNull('hosted_by')->whereIn('workspace_id', $ids)
            ->when($search !== '', fn (Builder $query) => $query->whereRaw('lower(name) like ?', [$like]))
            ->orderBy('name')->limit(self::CHOICES)->get(['id', 'name', 'workspace_id']);
        $monitors = Monitor::query()->whereIn('workspace_id', $ids)
            ->when($search !== '', fn (Builder $query) => $query->whereRaw('lower(name) like ?', [$like]))
            ->orderBy('name')->limit(self::CHOICES)->get(['id', 'name', 'workspace_id']);
        $byId = $workspaces->keyBy('id');
        $row = fn (Machine|Monitor $of): array => [
            'id' => $of->id,
            'name' => $of->name,
            'workspace' => $byId[$of->workspace_id]->slug,
            'workspaceName' => $byId[$of->workspace_id]->name,
        ];

        return [
            'workspaces' => array_values($workspaces->map(fn (Workspace $workspace) => ['id' => $workspace->slug, 'name' => $workspace->name])->all()),
            'machines' => array_values($machines->map($row)->all()),
            'monitors' => array_values($monitors->map($row)->all()),
        ];
    }

    /**
     * @param  list<int>  $machines
     * @param  list<int>  $monitors
     * @param  list<string>  $slugs
     * @return array{machines: list<array<string, mixed>>, monitors: list<array<string, mixed>>, workspaces: list<array<string, mixed>>}
     */
    public function read(User $user, array $machines, array $monitors, array $slugs): array
    {
        $workspaces = $this->workspaces($user)->keyBy('id');
        $picked = Machine::query()->whereIn('workspace_id', $workspaces->modelKeys())->whereKey(array_slice($machines, 0, self::PICKS))->get();
        $watched = Monitor::query()->whereIn('workspace_id', $workspaces->modelKeys())->whereKey(array_slice($monitors, 0, self::PICKS))->with('machine')->get();
        AppReleases::preload($picked);

        return [
            'machines' => array_values($picked->map(fn (Machine $machine) => $this->machine($machine, $workspaces[$machine->workspace_id]))->all()),
            'monitors' => array_values($watched->map(fn (Monitor $monitor) => $this->monitor($monitor, $workspaces[$monitor->workspace_id]))->all()),
            'workspaces' => array_values($workspaces->whereIn('slug', array_slice($slugs, 0, self::PICKS))->map(fn (Workspace $workspace) => $this->workspace($workspace))->all()),
        ];
    }

    /** @return Collection<int, Workspace> */
    private function workspaces(User $user): Collection
    {
        return $user->workspaces()->orderBy('name')->get()->filter(fn (Workspace $workspace) => $workspace->isActive()
            && $workspace->satisfiesTwoFactor($user)
            && $workspace->signInRefusal($user) === null)->values();
    }

    /** @return array<string, mixed> */
    private function machine(Machine $machine, Workspace $workspace): array
    {
        $services = collect(AppReleases::visible($machine))
            ->filter(fn (array $service) => is_string($service['key'] ?? null) && ! ($service['hidden'] ?? false));
        $points = MachineSample::history($machine, self::MACHINE_WINDOW);
        $memory = $this->memoryBytes($machine);

        return [
            ...$this->load($machine),
            'workspace' => $workspace->slug,
            'path' => $this->path($workspace, "machines/{$machine->id}"),
            'seenAt' => $machine->last_seen_at?->toIso8601String(),
            'services' => ['total' => $services->count(), 'running' => $services->where('status', 'running')->count()],
            'securityUpdates' => MachinePackageUpdate::query()->where('machine_id', $machine->id)->where('security', true)->count(),
            'backupAt' => $machine->last_backup_at?->toIso8601String(),
            'history' => [
                'cpu' => $this->squeeze(array_column($points, 'cpu')),
                'memory' => $this->squeeze(array_map(fn (array $point) => $point['mem'] === null || $memory === 0 ? null : min(100, $point['mem'] * 1048576 / $memory * 100), $points)),
                'disk' => $this->squeeze(array_column($points, 'disk')),
            ],
        ];
    }

    /**
     * A machine that has gone quiet keeps its disk, as the dashboard shows it, and loses the rest.
     *
     * @return array{id: int, name: string, state: string, cpu: int|null, memory: int|null, disk: int|null}
     */
    private function load(Machine $machine): array
    {
        $reporting = $machine->isReporting();
        $memory = $this->memoryBytes($machine);
        $connection = MachineResource::connection($machine);

        return [
            'id' => $machine->id,
            'name' => $machine->name,
            'state' => in_array($connection, ['offline', 'connecting'], true) ? $connection : 'online',
            'cpu' => $reporting && $machine->cpu_percent !== null ? (int) round((float) $machine->cpu_percent) : null,
            'memory' => $reporting && $machine->memory_used_mb !== null && $memory > 0 ? (int) min(100, round($machine->memory_used_mb * 1048576 / $memory * 100)) : null,
            'disk' => $machine->fullestDisk(),
        ];
    }

    /** @return array<string, mixed> */
    private function monitor(Monitor $monitor, Workspace $workspace): array
    {
        $since = now()->subDay();
        $slot = max(1, intdiv(86400, self::POINTS));
        $slots = array_fill(0, self::POINTS, []);
        foreach (MonitorCheck::query()->where('monitor_id', $monitor->id)->where('ok', true)->where('checked_at', '>=', $since)->whereNotNull('response_ms')->get(['checked_at', 'response_ms']) as $check) {
            $at = intdiv((int) $since->diffInSeconds($check->checked_at), $slot);
            if (isset($slots[$at])) {
                $slots[$at][] = (int) $check->response_ms;
            }
        }

        return [
            'id' => $monitor->id,
            'name' => $monitor->name,
            'workspace' => $workspace->slug,
            'path' => $this->path($workspace, "monitors/{$monitor->id}"),
            'state' => $monitor->paused ? 'paused' : (in_array($monitor->status, ['up', 'down'], true) ? $monitor->status : 'waiting'),
            'target' => $monitor->target(),
            'ms' => $monitor->last_response_ms,
            'uptime' => $this->uptime(collect([$monitor])),
            'since' => $monitor->status_changed_at?->toIso8601String(),
            'history' => array_map(fn (array $ms) => $ms === [] ? null : (int) round(array_sum($ms) / count($ms)), $slots),
        ];
    }

    /** @return array<string, mixed> */
    private function workspace(Workspace $workspace): array
    {
        $machines = $workspace->countedMachines()->orderBy('name')->get();
        $monitors = $workspace->monitors()->with('machine')->get();
        AppReleases::preload($machines);
        $loads = $machines->map(fn (Machine $machine) => [...$this->load($machine), 'path' => $this->path($workspace, "machines/{$machine->id}")]);
        // Notices are advice, not something wrong: the widgets leave them out.
        $issues = collect(app(WorkspaceHealth::class)->issues($workspace, $machines, $monitors))
            ->whereIn('severity', [WorkspaceHealth::CRITICAL, WorkspaceHealth::WARNING]);

        return [
            'id' => $workspace->slug,
            'name' => $workspace->name,
            'path' => $this->path($workspace),
            'machines' => ['total' => $loads->count(), 'online' => $loads->where('state', 'online')->count()],
            'monitors' => ['total' => $monitors->where('paused', false)->count(), 'down' => $monitors->where('paused', false)->where('status', 'down')->count()],
            'uptime' => $this->uptime($monitors->where('paused', false)),
            'problems' => [
                'critical' => $issues->where('severity', WorkspaceHealth::CRITICAL)->count(),
                'warning' => $issues->where('severity', WorkspaceHealth::WARNING)->count(),
                'list' => array_values($issues->take(self::ISSUES)->map(fn (array $issue) => [
                    'id' => $issue['id'],
                    'title' => $issue['title'],
                    'severity' => $issue['severity'],
                    'since' => $issue['since'],
                    'path' => $this->path($workspace, $issue['href']),
                ])->all()),
            ],
            // Offline first, then the busiest.
            'busiest' => array_values($loads->sortBy([
                fn (array $a, array $b) => ($a['state'] === 'offline' ? 0 : 1) <=> ($b['state'] === 'offline' ? 0 : 1),
                fn (array $a, array $b) => ($b['cpu'] ?? -1) <=> ($a['cpu'] ?? -1),
            ])->take(self::BUSIEST)->all()),
            'deploys' => array_map(fn (array $deploy) => [
                'id' => $deploy['id'],
                'name' => $deploy['name'],
                'machine' => $deploy['machine'],
                'rollback' => $deploy['kind'] === 'rollback',
                'state' => $deploy['state'],
                'at' => $deploy['createdAt'],
                'path' => $this->path($workspace, 'deployments'),
            ], RecentDeploys::of($machines, self::DEPLOYS)),
        ];
    }

    /**
     * The page a tap opens, as a path on the panel the app is on: never the workspace's own domain.
     */
    private function path(Workspace $workspace, string $page = ''): string
    {
        return rtrim("/{$workspace->slug}/".ltrim($page, '/'), '/');
    }

    private function memoryBytes(Machine $machine): int
    {
        return is_numeric($machine->facts['memory_bytes'] ?? null) ? (int) $machine->facts['memory_bytes'] : 0;
    }

    /**
     * Over the last 30 days, as the dashboard has it.
     *
     * @param  BaseCollection<int, Monitor>  $monitors
     */
    private function uptime(BaseCollection $monitors): ?float
    {
        $cutoff = now()->subDays(29)->toDateString();
        $checks = $ok = 0;
        foreach ($monitors as $monitor) {
            foreach ($monitor->daily ?? [] as $day => [$c, $o]) {
                if ($day >= $cutoff) {
                    $checks += $c;
                    $ok += $o;
                }
            }
        }

        return $checks === 0 ? null : round($ok / $checks * 100, 2);
    }

    /**
     * Fewer points than the dashboard's graphs, for a widget's.
     *
     * @param  list<float|int|null>  $points
     * @return list<int|null>
     */
    private function squeeze(array $points): array
    {
        if ($points === []) {
            return [];
        }

        return array_map(function (array $few): ?int {
            $known = array_filter($few, fn ($value) => $value !== null);

            return $known === [] ? null : (int) round(array_sum($known) / count($known));
        }, array_chunk($points, max(1, (int) ceil(count($points) / self::POINTS))));
    }
}
