<?php

namespace App\Models;

use App\Enums\MachineEnvironment;
use App\Exceptions\MachineLimitReached;
use App\Models\Concerns\HasTags;
use App\Support\Deploys\AppNodes;
use App\Support\Deploys\ElasticNodes;
use App\Support\Deploys\LoadBalancing\AppLoadBalancing;
use App\Support\Machines\MachineDisks;
use App\Support\Machines\MachineName;
use App\Support\Projects\ProjectIcons;
use Carbon\CarbonImmutable;
use Database\Factories\MachineFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Storage;

/**
 * @property int $id
 * @property int $workspace_id
 * @property string $name
 * @property string $ip_address
 * @property string $provider
 * @property bool $provider_manual set by hand: detection leaves it alone
 * @property string|null $region
 * @property bool $region_manual set by hand: detection leaves it alone
 * @property string|null $tier
 * @property MachineEnvironment $environment
 * @property int $services_count
 * @property int|null $memory_used_mb
 * @property int|null $cpu_percent
 * @property CarbonImmutable|null $last_backup_at
 * @property string|null $uid
 * @property string|null $certificate_serial
 * @property string|null $daemon_version
 * @property bool $deploy_secrets its daemon said in its last hello that deploys can carry `secrets` (OpenBao one-time tokens)
 * @property bool $deploy_secrets_path its daemon said in its last hello that it checks a token's `path` with OpenBao before unwrapping it
 * @property string|null $proxy caddy, nginx, apache, traefik or none: what serves its app domains
 * @property CarbonImmutable|null $last_seen_at
 * @property CarbonImmutable|null $connected_at when the daemon last said hello (connected)
 * @property CarbonImmutable|null $disconnected_at
 * @property CarbonImmutable|null $inventory_scanned_at
 * @property int|null $machine_policy_id the policy it picked itself; null follows the first policy whose rules match it, else the workspace's default
 * @property bool $policy_pending its policy couldn't reach the daemon yet: sent when it next says hello
 * @property int|null $backup_destination_id
 * @property string $backup_schedule off, daily or weekly
 * @property string $disk_clean_schedule when its disk is cleared by itself: off, weekly or full (while a disk is nearly full)
 * @property CarbonImmutable|null $disk_clean_ran_at when that last ran
 * @property int|null $disk_clean_freed the bytes it freed
 * @property CarbonImmutable|null $backup_scheduled_at when its backup schedule or destination last changed
 * @property CarbonImmutable|null $backup_asked_at when its people were asked to turn backups on, once
 * @property int $backup_keep how many backups of each service it keeps to restore from
 * @property int|null $backup_destination_keep how many backups of each service an S3 destination keeps, or null for all of them
 * @property string|null $backup_destination_keep_for fingerprint of the destination that number was chosen for
 * @property array<string, int>|null $backup_kept_from per service, the oldest backup id still on it when backup_keep last went up
 * @property array<string, mixed>|null $facts
 * @property array<string, mixed>|null $inventory
 * @property array<string, string>|null $service_labels names given to services in the panel
 * @property array<string, array<string, mixed>>|null $app_settings per deployed app, by its name
 * @property CarbonImmutable|null $rescan_wanted_at a rescan to send when the machine next reports in
 * @property string|null $icon_path an uploaded icon, on the public disk
 * @property array<string, string>|null $service_icons uploaded service icons, by ServiceLabels::identity()
 * @property list<string>|null $hidden_services services hidden from the panel's lists, by ServiceLabels::identity()
 * @property string|null $log_ip_masking off, partial or hash: IPs masked in log lines on the machine
 * @property array{services: list<string>, patterns: list<array{service: string|null, pattern: string}>}|null $log_skip services and line patterns whose logs never leave the machine
 * @property array{provider: string, tunnel_id: string|null, state: string, plain_http: bool, since: string}|null $tunnel the Cloudflare Tunnel the machine's apps are served through, once the daemon has it running
 * @property array{enabled?: bool, previous?: bool, job?: string, sites?: int|null, existing?: int|null}|null $traffic whether its daemon counts visits from the proxy's access logs (TrafficSwitch)
 * @property array{at?: int, sites?: list<array<string, mixed>>}|null $traffic_sites the sites its own nginx and Apache configs serve, as the daemon last reported them (ExistingSites)
 * @property list<string>|null $log_muted_services services whose log lines aren't kept, by ServiceLabels::identity()
 * @property array<string, array<string, int|float|null>>|null $service_stats
 * @property array{cpu: float, memUsed: int, processes: int, at: int, top: list<array{name: string, user: string, kernel: bool, cpu: float, memUsed: int, processes: int}>}|null $other_processes what runs outside its services, from daemons that report it
 * @property list<array{mount: string, used: int, total: int}>|null $disks
 * @property int|null $disk_percent
 * @property float|null $load_1 load average over 1, 5 and 15 minutes, as last reported
 * @property float|null $load_5
 * @property float|null $load_15
 * @property int|null $processes
 * @property int|null $net_rx_rate bytes received per second over the last reported minute
 * @property int|null $net_tx_rate bytes sent per second over the last reported minute
 * @property int|null $net_rx_bytes the interface counters as last read (they restart at boot)
 * @property int|null $net_tx_bytes
 * @property int|null $telemetry_ts when its newest machine reading was taken, unix seconds
 * @property array<string, int>|null $alert_state
 * @property CarbonImmutable|null $maintenance_until
 * @property string|null $maintenance_reason
 * @property bool $maintenance_public
 * @property CarbonImmutable|null $updates_checked_at when its OS updates were last checked (PackageUpdates)
 * @property int $updates_count OS updates waiting at that check
 * @property int $security_updates_count of those, security updates
 * @property bool $reboot_required an installed update waits for a restart, as the machine itself says (yes for a new libc too)
 * @property array{services: list<array{unit: string, processes: int, files: list<string>, disruptive: bool}>, systemd: bool, reboot: list<array{kind: string, detail: string}>, later: list<string>, kernel: string|null, newestKernel: string|null}|null $restarts what still runs files an update replaced, from daemons that report it
 * @property list<string>|null $held_packages packages held at their version
 * @property list<string>|null $protected_services services an automatic install mustn't restart
 * @property array{id: string|null, version_id: string|null, pretty_name: string|null}|null $os_release
 * @property bool $updates_complete false when the list came from an older daemon's capped lines
 * @property CarbonImmutable|null $vulns_scanned_at when its waiting updates were last matched against known vulnerabilities
 * @property string|null $hosted_by the package that runs it for the workspace (ServerOS's agent machines); it doesn't use the machine allowance
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['name', 'ip_address', 'provider', 'environment', 'services_count', 'memory_used_mb', 'cpu_percent', 'last_backup_at'])]
class Machine extends Model
{
    /** The reverse proxies a deploy can pick, by name, with how people write them. */
    public const PROXIES = ['caddy' => 'Caddy', 'nginx' => 'nginx', 'apache' => 'Apache', 'traefik' => 'Traefik', 'none' => 'None'];

    /** How long a reading of what runs outside the services is shown for. */
    public const OTHER_PROCESSES_FRESH_SECS = 120;

    /** @use HasFactory<MachineFactory> */
    use HasFactory;

    use HasTags;

    protected static function booted(): void
    {
        static::creating(function (Machine $machine) {
            if ($machine->hosted_by === null && ! $machine->workspace->canAddMachine()) {
                throw MachineLimitReached::for($machine->workspace);
            }
        });
        // A backup is late counting from here, and nobody who set one up needs asking to.
        static::updating(function (Machine $machine): void {
            if ($machine->backup_schedule !== 'off' && $machine->isDirty(['backup_schedule', 'backup_destination_id'])) {
                if (! $machine->isDirty('backup_scheduled_at')) {
                    $machine->backup_scheduled_at = now();
                }
                $machine->backup_asked_at ??= now();
            }
        });
        // App copies on it, or of its apps on other machines, go with it — along with its load balancers and elastic workers.
        static::deleting(function (Machine $machine): void {
            PastBackup::keep($machine);
            app(AppLoadBalancing::class)->machineDeleting($machine);
            app(ElasticNodes::class)->machineDeleting($machine);
            app(AppNodes::class)->machineLeaving($machine, null, deleting: true);
            ProjectIcons::machineLeaving($machine);
        });
    }

    /**
     * One line of text, however it arrives: typed, from a connection, or a
     * hostname the machine reports.
     *
     * @return Attribute<string, mixed>
     */
    protected function name(): Attribute
    {
        return Attribute::make(set: fn (mixed $value) => MachineName::clean($value));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'environment' => MachineEnvironment::class,
            'last_backup_at' => 'datetime',
            'backup_scheduled_at' => 'datetime',
            'backup_asked_at' => 'datetime',
            'backup_keep' => 'integer',
            'backup_destination_keep' => 'integer',
            'backup_kept_from' => 'array',
            'last_seen_at' => 'datetime',
            'connected_at' => 'datetime',
            'disconnected_at' => 'datetime',
            'inventory_scanned_at' => 'datetime',
            'facts' => 'array',
            'deploy_secrets' => 'boolean',
            'deploy_secrets_path' => 'boolean',
            'inventory' => 'array',
            'service_labels' => 'array',
            'app_settings' => 'array',
            'rescan_wanted_at' => 'datetime',
            'service_icons' => 'array',
            'hidden_services' => 'array',
            'log_muted_services' => 'array',
            'log_skip' => 'array',
            'tunnel' => 'array',
            'traffic' => 'array',
            'traffic_sites' => 'array',
            'service_stats' => 'array',
            'other_processes' => 'array',
            'disks' => 'array',
            'disk_clean_ran_at' => 'datetime',
            'disk_clean_freed' => 'integer',
            'load_1' => 'float',
            'load_5' => 'float',
            'load_15' => 'float',
            'processes' => 'integer',
            'net_rx_rate' => 'integer',
            'net_tx_rate' => 'integer',
            'net_rx_bytes' => 'integer',
            'net_tx_bytes' => 'integer',
            'telemetry_ts' => 'integer',
            'alert_state' => 'array',
            'maintenance_until' => 'datetime',
            'maintenance_public' => 'boolean',
            'policy_pending' => 'boolean',
            'provider_manual' => 'boolean',
            'region_manual' => 'boolean',
            'updates_checked_at' => 'datetime',
            'reboot_required' => 'boolean',
            'restarts' => 'array',
            'held_packages' => 'array',
            'protected_services' => 'array',
            'os_release' => 'array',
            'updates_complete' => 'boolean',
            'vulns_scanned_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsTo<MachinePolicy, $this> */
    public function policy(): BelongsTo
    {
        return $this->belongsTo(MachinePolicy::class, 'machine_policy_id');
    }

    /** @return HasMany<MachinePackageUpdate, $this> */
    public function packageUpdates(): HasMany
    {
        return $this->hasMany(MachinePackageUpdate::class);
    }

    /**
     * Known vulnerabilities its waiting updates fix.
     *
     * @return HasMany<MachineVulnerability, $this>
     */
    public function vulnerabilities(): HasMany
    {
        return $this->hasMany(MachineVulnerability::class);
    }

    /** @return HasMany<ContainerImage, $this> */
    public function containerImages(): HasMany
    {
        return $this->hasMany(ContainerImage::class);
    }

    /** @return HasMany<ImageVulnerability, $this> */
    public function imageVulnerabilities(): HasMany
    {
        return $this->hasMany(ImageVulnerability::class);
    }

    /**
     * @return HasMany<ServiceGroup, $this>
     */
    public function serviceGroups(): HasMany
    {
        return $this->hasMany(ServiceGroup::class);
    }

    /**
     * @return HasOne<StatusPage, $this>
     */
    public function statusPage(): HasOne
    {
        return $this->hasOne(StatusPage::class);
    }

    /** @return HasOne<OtelCollector, $this> */
    public function otelCollector(): HasOne
    {
        return $this->hasOne(OtelCollector::class);
    }

    /** @return HasOne<MachineReadme, $this> */
    public function readme(): HasOne
    {
        return $this->hasOne(MachineReadme::class);
    }

    public function inMaintenance(): bool
    {
        return $this->maintenance_until !== null && $this->maintenance_until->isFuture();
    }

    /**
     * A reboot is what applies the waiting updates: a newer kernel or
     * microcode. With a daemon that reports which services still run old
     * files, restarting those covers the rest; an older one only says yes or no.
     */
    public function needsReboot(): bool
    {
        return $this->restarts !== null ? $this->restarts['reboot'] !== [] : $this->reboot_required;
    }

    public function isOnline(): bool
    {
        return $this->uid !== null
            && $this->disconnected_at === null
            && $this->last_seen_at !== null
            && $this->last_seen_at->gte(now()->subSeconds(60));
    }

    public function isReporting(): bool
    {
        return $this->uid === null || $this->isOnline();
    }

    public function readingAt(): ?CarbonImmutable
    {
        return $this->telemetry_ts === null ? $this->last_seen_at : CarbonImmutable::createFromTimestamp($this->telemetry_ts);
    }

    /** @return list<array{mount: string, used: int, total: int}> */
    public function volumes(): array
    {
        return MachineDisks::clean($this->disks ?? [], $this->facts);
    }

    public function fullestDisk(): ?int
    {
        return ($this->disks ?? []) === [] ? $this->disk_percent : MachineDisks::fullest($this->volumes());
    }

    /** @return array<string, array<string, int|float|null>> */
    public function serviceStatsNow(): array
    {
        $stats = $this->service_stats ?? [];

        return $this->isReporting() ? $stats : array_map(
            fn (array $stat) => [...$stat, 'cpu' => null, 'memUsed' => null, 'pids' => null, 'netRx' => null, 'netTx' => null],
            $stats,
        );
    }

    /**
     * What is using the machine outside its services, while that is still
     * fresh: nothing once it stops reporting or the daemon stops sending it.
     *
     * @return array{cpu: float, memUsed: int, processes: int, at: int, top: list<array{name: string, user: string, kernel: bool, cpu: float, memUsed: int, processes: int}>}|null
     */
    public function otherProcessesNow(): ?array
    {
        $other = $this->other_processes;
        if ($other === null || ! $this->isReporting() || $other['at'] < now()->getTimestamp() - self::OTHER_PROCESSES_FRESH_SECS) {
            return null;
        }

        return $other;
    }

    /**
     * @return BelongsTo<BackupDestination, $this>
     */
    public function backupDestination(): BelongsTo
    {
        return $this->belongsTo(BackupDestination::class);
    }

    /** @return HasOne<IntegrationServer, $this> */
    public function cloudServer(): HasOne
    {
        return $this->hasOne(IntegrationServer::class);
    }

    /**
     * @return HasMany<Backup, $this>
     */
    public function backups(): HasMany
    {
        return $this->hasMany(Backup::class);
    }

    public function iconUrl(): ?string
    {
        return $this->icon_path === null ? null : Storage::disk('public')->url($this->icon_path);
    }

    public function snapshotsBeforeDeploy(string $app): bool
    {
        return (bool) ($this->app_settings[$app]['snapshot_before'] ?? true);
    }

    /** @return list<array<string, mixed>> */
    public function backupableServices(): array
    {
        return array_values(array_filter(
            $this->inventory['services'] ?? [],

            fn ($service) => is_array($service) && isset($service['key']) && ($service['details']['managed'] ?? null) === 'true'
                && ($service['details']['backup'] ?? null) !== 'none',
        ));
    }

    public function localAddress(int $port): ?string
    {
        if (! in_array($this->ip_address, ['127.0.0.1', '::1'], true)) {
            return null;
        }
        $proxyPort = config('daemon.local_node_port');
        foreach (array_filter(explode(',', (string) config('daemon.local_node_ports'))) as $pair) {
            [$host, $nodePort] = array_pad(explode('=', trim($pair), 2), 2, null);
            if ($host !== null && $nodePort !== null && $host === ($this->facts['hostname'] ?? null)) {
                $proxyPort = $nodePort;
            }
        }
        if (blank($proxyPort)) {
            return null;
        }

        return "http://{$port}.localhost:{$proxyPort}";
    }

    public function hasDocker(): ?bool
    {
        if (($this->facts['docker_version'] ?? null) !== null) {
            return true;
        }
        if ($this->inventory === null) {
            return null;
        }
        foreach ($this->inventory['services'] ?? [] as $service) {
            $key = (string) ($service['key'] ?? '');
            if (str_starts_with($key, 'docker:') || $key === 'systemd:docker.service') {
                return true;
            }
        }

        return false;
    }
}
