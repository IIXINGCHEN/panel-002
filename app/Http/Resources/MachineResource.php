<?php

namespace App\Http\Resources;

use App\Models\DaemonJob;
use App\Models\Machine;
use App\Support\Deploys\AppReleases;
use App\Support\Machines\MachineDisks;
use App\Support\SecurityScan;
use App\Support\Tags\Tags;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Machine
 */
class MachineResource extends JsonResource
{
    /** @var \WeakMap<Machine, array{0: ?DaemonJob}>|null */
    private static ?\WeakMap $scans = null;

    /**
     * Preload per-machine release and security-scan data in constant queries.
     *
     * @param  Collection<int, Machine>  $machines
     */
    public static function preload(Collection $machines): void
    {
        if ($machines->isEmpty()) {
            return;
        }

        AppReleases::preload($machines);
        self::$scans ??= new \WeakMap;

        $candidates = $machines->filter(fn (Machine $machine) => $machine->uid !== null
            && $machine->last_seen_at !== null
            && $machine->inventory !== null);

        if ($candidates->isEmpty()) {
            return;
        }

        $earliest = DaemonJob::query()
            ->whereIn('machine_id', $candidates->modelKeys())
            ->where('kind', 'package_updates')
            ->selectRaw('machine_id, min(created_at) as first_created_at')
            ->groupBy('machine_id');

        $scans = DaemonJob::query()
            ->joinSub($earliest, 'earliest', function ($join) {
                $join->on('daemon_jobs.machine_id', '=', 'earliest.machine_id')
                    ->on('daemon_jobs.created_at', '=', 'earliest.first_created_at');
            })
            ->where('daemon_jobs.kind', 'package_updates')
            ->orderBy('daemon_jobs.id')
            ->get([
                'daemon_jobs.id', 'daemon_jobs.machine_id', 'daemon_jobs.kind', 'daemon_jobs.state',
                'daemon_jobs.updated_at', 'daemon_jobs.held', 'daemon_jobs.finished_at',
                'daemon_jobs.result', 'daemon_jobs.error', 'daemon_jobs.command',
            ])
            ->unique('machine_id')
            ->keyBy('machine_id');

        foreach ($candidates as $machine) {
            self::$scans[$machine] = [$scans->get($machine->id)];
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $now = $this->isReporting();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'ip' => $this->ip_address,
            'environment' => $this->environment->value,
            'provider' => $this->provider,
            'providerManual' => (bool) $this->provider_manual,
            'region' => $this->region,
            'regionManual' => (bool) $this->region_manual,
            'tier' => $this->tier,
            'tags' => Tags::of(tap($this->resource, fn ($m) => $m->loadMissing('tags'))),
            'services' => $this->services_count,
            'memory' => ! $now || $this->memory_used_mb === null
                ? '–'
                : number_format($this->memory_used_mb / 1024, 1).' GiB',
            'memoryMb' => $now ? $this->memory_used_mb : null,
            'cpu' => $now ? $this->cpu_percent : null,
            'lastBackup' => $this->last_backup_at?->diffForHumans(['short' => true]) ?? __('Never'),
            'lastBackupAt' => $this->last_backup_at?->toIso8601String(),
            'uid' => $this->uid,
            'iconUrl' => $this->iconUrl(),
            'connection' => self::connection($this->resource),
            'daemonVersion' => $this->daemon_version,
            'lastSeen' => $this->last_seen_at?->diffForHumans(['short' => true]),
            'inventory' => $this->inventory === null ? null : [
                ...$this->inventory,
                'services' => AppReleases::visible($this->resource),
            ],
            'facts' => is_array($this->facts['disks'] ?? null) ? [...$this->facts, 'disks' => MachineDisks::facts($this->facts)] : $this->facts,
            'disks' => $this->volumes(),
            'diskPercent' => $this->fullestDisk(),
            'maintenance' => $this->inMaintenance() ? [
                'until' => $this->maintenance_until->toIso8601String(),
                'reason' => $this->maintenance_reason,
                'public' => $this->maintenance_public,
            ] : null,
            ...$this->setup(),
        ];
    }

    /**
     * The machines list shows a scan's services, listening ports and warnings.
     * The rest of it (scheduled tasks, firewall rules, certificates, each
     * service's paths and details) is for the machine's own page, and sending
     * it for every machine made the list, and its refresh, hundreds of KB.
     *
     * @param  array<string, mixed>|null  $inventory
     * @return array<string, mixed>|null
     */
    public static function listInventory(?array $inventory): ?array
    {
        if ($inventory === null) {
            return null;
        }

        $fields = array_flip(['key', 'name', 'app', 'label', 'found', 'icon', 'hidden', 'logsMuted', 'kind', 'manager', 'status', 'ports', 'confidence']);
        $services = is_array($inventory['services'] ?? null) ? $inventory['services'] : [];

        return [
            ...array_intersect_key($inventory, array_flip(['scanned_at', 'complete', 'listeners', 'unknown', 'warnings'])),
            'services' => array_values(array_map(fn ($service) => is_array($service) ? array_intersect_key($service, $fields) : $service, $services)),
        ];
    }

    public static function connection(Machine $machine): string
    {
        return $machine->uid === null ? 'demo' : ($machine->last_seen_at === null ? 'connecting' : ($machine->disconnected_at !== null || $machine->last_seen_at->lt(now()->subSeconds(60)) ? 'offline' : ($machine->last_seen_at->lt(now()->subSeconds(30)) ? 'degraded' : 'online')));
    }

    /** @return array{setup: string|null, setupFindings: int|null} */
    private function setup(): array
    {
        if ($this->uid === null) {
            return ['setup' => null, 'setupFindings' => null];
        }
        if ($this->last_seen_at === null) {
            return ['setup' => 'connecting', 'setupFindings' => null];
        }
        if ($this->inventory === null) {
            return ['setup' => 'discovering', 'setupFindings' => null];
        }

        $scan = self::$scans !== null && isset(self::$scans[$this->resource])
            ? self::$scans[$this->resource][0]
            : DaemonJob::query()
                ->where('machine_id', $this->id)
                ->where('kind', 'package_updates')
                ->oldest()
                ->first(['id', 'kind', 'state', 'updated_at', 'held', 'finished_at', 'result', 'error', 'command']);

        if ($scan?->isActive() && ! $scan->isStale()) {
            return ['setup' => 'securing', 'setupFindings' => null];
        }

        $recent = $scan !== null && $scan->updated_at?->gt(now()->subMinutes(15));
        $findings = null;
        if ($recent) {
            $report = app(SecurityScan::class)->report($this->resource, $scan);
            $findings = count(array_filter($report['checks'], fn (array $c) => in_array($c['state'], ['warn', 'issue'], true)));
        }

        return ['setup' => null, 'setupFindings' => $findings];
    }
}
