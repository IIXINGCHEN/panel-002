<?php

namespace App\Support\Deploys\LoadBalancing;

use App\Enums\Feature;
use App\Models\Activity;
use App\Models\AppLoadBalancer;
use App\Models\AppRemote;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\ProjectMachine;
use App\Models\User;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\AppDeploys;
use App\Support\Deploys\AppNodes;
use App\Support\Deploys\AppScaling;
use App\Support\Deploys\DeployRequest;
use App\Support\Deploys\SiteSwitches;
use App\Support\Integrations\Cloudflare\CloudflareDns;
use App\Support\Machines\CloudflareTunnel;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Orchestrates load balancing for a scaled app across all built-in drivers
 * (entry proxy, Cloudflare LB / free proxied multi-origin DNS, dedicated edge
 * proxies, cloud provider LBs, external/BYO) and any extension drivers.
 */
final class AppLoadBalancing
{
    /** Remote copy states whose machine serves the app's domains itself. */
    private const array SERVING = ['serving', 'swapping', 'unrouting', 'retiring'];

    /** @var list<string> proxy jobs the last sync sent */
    private array $sent = [];

    public function __construct(
        private readonly LoadBalancerProviders $providers,
    ) {}

    /**
     * Saved load balancer setting for an app (machines.app_settings[<app>].scaling.lb).
     *
     * @return array{driver: string, steering: string, sessionAffinity: string, tlsMode: string, edgeNodes: list<int>, integrationId: int|null, region: string|null, protocol: string, forceDnsFallback: bool}
     */
    public static function setting(Machine $entry, string $app): array
    {
        $lb = $entry->app_settings[$app]['scaling']['lb'] ?? [];
        $lb = is_array($lb) ? $lb : [];
        $driver = is_string($lb['driver'] ?? null) && $lb['driver'] !== '' ? $lb['driver'] : EntryProxyDriver::KEY;

        return [
            'driver' => $driver,
            'steering' => is_string($lb['steering'] ?? null) && in_array($lb['steering'], CloudflareLoadBalancerDriver::STEERING_POLICIES, true) ? $lb['steering'] : 'off',
            'sessionAffinity' => is_string($lb['session_affinity'] ?? null) && in_array($lb['session_affinity'], CloudflareLoadBalancerDriver::SESSION_AFFINITIES, true) ? $lb['session_affinity'] : 'none',
            'tlsMode' => is_string($lb['tls_mode'] ?? null) && in_array($lb['tls_mode'], CloudflareLoadBalancerDriver::TLS_MODES, true) ? $lb['tls_mode'] : 'dns01',
            'edgeNodes' => array_values(array_unique(array_filter(is_array($lb['edge_nodes'] ?? null) ? $lb['edge_nodes'] : [], 'is_int'))),
            'integrationId' => is_int($lb['integration_id'] ?? null) ? $lb['integration_id'] : null,
            'region' => is_string($lb['region'] ?? null) && trim($lb['region']) !== '' ? trim($lb['region']) : null,
            'protocol' => in_array($lb['protocol'] ?? null, ['http', 'tcp'], true) ? (string) $lb['protocol'] : 'http',
            'forceDnsFallback' => (bool) ($lb['force_dns_fallback'] ?? false),
        ];
    }

    /** Whether the app's configured load balancer requires secondary nodes to serve domains directly. */
    public static function usesMultiEntry(Machine $entry, string $app): bool
    {
        $driver = app(LoadBalancerProviders::class)->get(self::setting($entry, $app)['driver']);

        return $driver?->needsMultiEntry() ?? false;
    }

    /**
     * Builds the current live origin list for an app: its entry machine plus
     * every serving remote node, with normalized replica weights, public IPs,
     * Cloudflare Tunnel targets, and WireGuard addresses/ports.
     *
     * @return list<LoadBalancerOrigin>
     */
    public function origins(Machine $entry, string $app): array
    {
        $project = AppNodes::project($entry, $app);
        $wgByMachine = $project === null
            ? collect()
            : ProjectMachine::query()->where('project_id', $project->id)->where('state', 'up')->with('project')->get()
                ->mapWithKeys(fn (ProjectMachine $member) => [$member->machine_id => $member->address()]);

        $entryCopies = max(0, AppScaling::running($entry, $app));
        $remoteRows = AppNodes::rows($entry, $app)
            ->filter(fn (AppRemote $row) => $row->replicas > 0 && ! in_array($row->state, ['failed', 'lost', 'removing', 'stopping', 'evicting'], true));

        $totalReplicas = max(1, $entryCopies + (int) $remoteRows->sum('replicas'));
        $origins = [];

        if ($entryCopies > 0) {
            $entryPorts = self::entryPorts($entry, $app);
            $origins[] = $this->makeOrigin(
                machine: $entry,
                replicas: $entryCopies,
                totalReplicas: $totalReplicas,
                wireguardIp: is_string($wgByMachine->get($entry->id)) ? (string) $wgByMachine->get($entry->id) : null,
                ports: $entryPorts,
                isEntry: true,
                healthy: $entry->isReporting(),
            );
        }

        foreach ($remoteRows as $row) {
            $node = $row->node;
            $origins[] = $this->makeOrigin(
                machine: $node,
                replicas: (int) $row->replicas,
                totalReplicas: $totalReplicas,
                wireguardIp: is_string($wgByMachine->get($node->id)) ? (string) $wgByMachine->get($node->id) : null,
                ports: $row->serving(),
                isEntry: false,
                healthy: $node->isReporting(),
            );
        }

        return $origins;
    }

    /**
     * Validates and saves load balancer configuration (including optional
     * encrypted Origin CA cert/key), then syncs the chosen driver.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function save(Machine $entry, string $app, array $input, User $user): AppLoadBalancer
    {
        if (! $entry->workspace->hasFeature(Feature::LoadBalancing)) {
            throw ValidationException::withMessages(['lb' => __('Load balancing isn’t enabled on this workspace.')]);
        }

        $driverKeys = $this->providers->keys();
        $data = Validator::make($input, [
            'driver' => ['required', 'string', Rule::in($driverKeys)],
            'steering' => ['sometimes', 'nullable', 'string', Rule::in(CloudflareLoadBalancerDriver::STEERING_POLICIES)],
            'session_affinity' => ['sometimes', 'nullable', 'string', Rule::in(CloudflareLoadBalancerDriver::SESSION_AFFINITIES)],
            'tls_mode' => ['sometimes', 'nullable', 'string', Rule::in(CloudflareLoadBalancerDriver::TLS_MODES)],
            'edge_nodes' => ['sometimes', 'nullable', 'array', 'max:'.AppScaling::MAX],
            'edge_nodes.*' => ['integer'],
            'integration_id' => ['sometimes', 'nullable', 'integer'],
            'region' => ['sometimes', 'nullable', 'string', 'max:80'],
            'protocol' => ['sometimes', 'nullable', 'string', Rule::in(['http', 'tcp'])],
            'force_dns_fallback' => ['sometimes', 'boolean'],
            'origin_ca_cert' => ['sometimes', 'nullable', 'string', 'max:32768'],
            'origin_ca_key' => ['sometimes', 'nullable', 'string', 'max:32768'],
            'clear_origin_ca' => ['sometimes', 'boolean'],
        ])->validate();

        $driver = $this->providers->get((string) $data['driver']);
        if ($driver === null) {
            throw ValidationException::withMessages(['driver' => __('That load balancer isn’t available.')]);
        }

        $avail = $driver->available($entry, $app);
        if (! $avail['usable']) {
            throw ValidationException::withMessages(['driver' => $avail['reason'] ?? __('This load balancer can’t be used for this app right now.')]);
        }

        if ($driver->key() !== EntryProxyDriver::KEY && SiteSwitches::stored($entry, $app)['paths'] !== []) {
            throw ValidationException::withMessages(['driver' => __('Paths on this app’s domain go to other apps, which a load balancer can’t do. Take them out of its site settings first.')]);
        }

        // Validate Origin CA PEM format when provided.
        $cert = is_string($data['origin_ca_cert'] ?? null) ? trim($data['origin_ca_cert']) : null;
        $key = is_string($data['origin_ca_key'] ?? null) ? trim($data['origin_ca_key']) : null;
        if (($cert !== null && $cert !== '') !== ($key !== null && $key !== '')) {
            throw ValidationException::withMessages(['origin_ca_cert' => __('Provide both the Origin CA certificate and its private key.')]);
        }
        if ($cert !== null && $cert !== '' && (! str_contains($cert, 'BEGIN CERTIFICATE') || ! str_contains((string) $key, 'BEGIN '))) {
            throw ValidationException::withMessages(['origin_ca_cert' => __('Paste PEM-encoded certificate and private key blocks.')]);
        }

        $lock = self::lock($entry, $app);
        try {
            $synced = $lock->block(20, function () use ($entry, $app, $driver, $data, $cert, $key, $user): AppLoadBalancer {
                $existing = AppLoadBalancer::query()->where('machine_id', $entry->id)->where('service', $app)->first();
                // The old driver's resources go first. While they can't, the
                // row keeps pointing at them and the switch waits: replacing
                // it would forget a load balancer that's still billed.
                $leaving = $existing !== null && ($existing->driver !== $driver->key() || $existing->state === AppLoadBalancer::REMOVING);
                if ($leaving && ! $this->teardownRow($existing, $entry, $app, $user)) {
                    throw ValidationException::withMessages(['driver' => __('The current load balancer couldn’t be removed, so it wasn’t switched: :error', [
                        'error' => $existing->error ?? __('the provider didn’t answer.'),
                    ])]);
                }
                if ($leaving && $existing->state === AppLoadBalancer::REMOVING) {
                    $existing->forceFill(['state' => AppLoadBalancer::IDLE])->save();
                }

                $before = self::setting($entry, $app);
                $lbSetting = array_filter([
                    'driver' => $driver->key(),
                    'steering' => array_key_exists('steering', $data) ? $data['steering'] : $before['steering'],
                    'session_affinity' => array_key_exists('session_affinity', $data) ? $data['session_affinity'] : $before['sessionAffinity'],
                    'tls_mode' => array_key_exists('tls_mode', $data) ? $data['tls_mode'] : $before['tlsMode'],
                    'edge_nodes' => array_key_exists('edge_nodes', $data)
                        ? array_values(array_unique(array_map('intval', (array) $data['edge_nodes'])))
                        : $before['edgeNodes'],
                    'integration_id' => array_key_exists('integration_id', $data)
                        ? ($data['integration_id'] !== null ? (int) $data['integration_id'] : null)
                        : $before['integrationId'],
                    'region' => array_key_exists('region', $data)
                        ? (is_string($data['region']) && trim($data['region']) !== '' ? trim($data['region']) : null)
                        : $before['region'],
                    'protocol' => array_key_exists('protocol', $data) ? $data['protocol'] : $before['protocol'],
                    'force_dns_fallback' => array_key_exists('force_dns_fallback', $data)
                        ? (! empty($data['force_dns_fallback']) ? true : null)
                        : ($before['forceDnsFallback'] ? true : null),
                ], fn ($v) => $v !== null);

                AppScaling::changeSettings($entry, $app, function (array $settings) use ($lbSetting) {
                    $scaling = is_array($settings['scaling'] ?? null) ? $settings['scaling'] : [];
                    $scaling['lb'] = $lbSetting;
                    $settings['scaling'] = $scaling;

                    return $settings;
                });

                $row = AppLoadBalancer::query()->firstOrNew(['machine_id' => $entry->id, 'service' => $app]);
                $secrets = is_array($row->secrets) ? $row->secrets : [];
                if (! empty($data['clear_origin_ca'])) {
                    unset($secrets['origin_ca_cert'], $secrets['origin_ca_key']);
                } elseif ($cert !== null && $cert !== '' && $key !== null && $key !== '') {
                    $secrets['origin_ca_cert'] = $cert;
                    $secrets['origin_ca_key'] = $key;
                }
                $row->forceFill([
                    'driver' => $driver->key(),
                    'config' => [...(is_array($row->config) ? $row->config : []), ...$lbSetting],
                    'secrets' => $secrets === [] ? null : $secrets,
                ])->save();

                return $this->syncNow($entry->fresh() ?? $entry, $app, $user);
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['lb' => __('Another load balancer update is already running. Try again in a moment.')]);
        }

        Activity::record($entry->workspace, 'app.load_balancer', $app, $entry, $user, [
            'driver' => $driver->key(),
            'mode' => $synced->mode,
            'state' => $synced->state,
        ]);

        return $synced;
    }

    /**
     * Reconciles the app's configured load balancer with its current origins.
     * Safe to call after any scale, rollout, node eviction, or recovery.
     */
    public function sync(Machine $entry, string $app, ?User $user = null): AppLoadBalancer
    {
        $lock = self::lock($entry, $app);
        try {
            return $lock->block(20, fn () => $this->syncNow($entry, $app, $user));
        } catch (LockTimeoutException) {
            return AppLoadBalancer::query()->firstOrNew(['machine_id' => $entry->id, 'service' => $app, 'driver' => self::setting($entry, $app)['driver']]);
        }
    }

    /** Whether the app has a non-default load balancer configured, or one still being taken down. */
    public static function active(Machine $entry, string $app): bool
    {
        return self::setting($entry, $app)['driver'] !== EntryProxyDriver::KEY
            || AppLoadBalancer::query()->where('machine_id', $entry->id)->where('service', $app)->exists();
    }

    /** Syncs only when the app has a non-default load balancer configured. */
    public function syncIfActive(Machine $entry, string $app, ?User $user = null): void
    {
        if (! self::active($entry, $app)) {
            return;
        }
        try {
            $this->sync($entry, $app, $user);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * A machine's copies switched to a new version: every proxy that sends
     * to them directly (edge proxies, machines serving the domains
     * themselves) is told the new ports. Returns the jobs sent, which the
     * old version waits for before it goes; none when nothing else sends
     * to it.
     *
     * @return list<string>
     */
    public function routeRoll(Machine $entry, string $app, ?User $user = null): array
    {
        if (! self::active($entry, $app)) {
            return [];
        }
        $lock = self::lock($entry, $app);
        try {
            return $lock->block(20, function () use ($entry, $app, $user): array {
                $this->syncNow($entry, $app, $user);

                return $this->sent;
            });
        } catch (LockTimeoutException) {
            return [];
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * Whether a proxy job load balancing sent for the app (edge proxies,
     * machines serving its domains themselves) is still on its way. Only
     * this app's proxies count: its synced edges, edges it was taken off
     * whose jobs are still on their way, and the machines its copies run
     * on. The app name alone would match unrelated apps of the
     * same name elsewhere (EdgeProxyDriver and AppNodes::clash() keep two
     * apps of one name off the same machine).
     */
    public static function routing(Machine $entry, string $app): bool
    {
        $lb = AppLoadBalancer::query()->where('machine_id', $entry->id)->where('service', $app)->first();
        $machines = array_values(array_diff(array_unique([
            ...array_filter((array) ($lb?->config['synced_edge_nodes'] ?? []), 'is_int'),
            // Edges dropped from the list keep routes, maybe to the old
            // version, until their update or clear job lands.
            ...array_filter((array) ($lb?->config['leaving_edge_nodes'] ?? []), 'is_int'),
            ...AppRemote::query()->where('machine_id', $entry->id)->where('service', $app)->pluck('node_machine_id')->map(fn ($id) => (int) $id)->all(),
        ]), [$entry->id]));
        if ($machines === []) {
            return false;
        }

        return DaemonJob::query()->where('service', $app)->where('kind', 'upstreams')->whereIn('machine_id', $machines)
            ->whereIn('state', ['queued', 'running'])->where('created_at', '>=', now()->subMinutes(30))->get()
            ->contains(fn (DaemonJob $job) => ($job->command['job']['edge'] ?? false) === true && ! $job->isStale());
    }

    /**
     * The lock every change to an app's load balancer row takes: saves,
     * syncs and removals. Others that change what the row is for (turning
     * scaling off clears the setting) hold it too, so no sync runs between
     * that change and the row's removal.
     */
    public static function lock(Machine $entry, string $app): Lock
    {
        return Cache::lock('app-lb:'.$entry->id.':'.$app, 120);
    }

    /** Tears down external load balancer resources and removes the tracking row when confirmed. */
    public function remove(Machine $entry, string $app, ?User $user = null): void
    {
        $lock = self::lock($entry, $app);
        try {
            $lock->block(20, fn () => $this->removeHeld($entry, $app, $user));
        } catch (LockTimeoutException) {
            // Another sync holds the lock: mark it so the next sync, or
            // retryRemovals(), carries on taking it down.
            AppLoadBalancer::query()->where('machine_id', $entry->id)->where('service', $app)->update(['state' => AppLoadBalancer::REMOVING]);
        }
    }

    /** remove(), for a caller that holds lock() already. */
    public function removeHeld(Machine $entry, string $app, ?User $user = null): void
    {
        $row = AppLoadBalancer::query()->where('machine_id', $entry->id)->where('service', $app)->first();
        if ($row !== null) {
            $this->removeRow($row, $entry, $app, $user);
        }
    }

    /**
     * Called from Machine::deleting to tear down external LBs instead of
     * orphaning them. A load balancer that can't be removed now keeps its
     * row (it outlives the machine, see retryRemovals()), so what it still
     * bills for is never forgotten.
     */
    public function machineDeleting(Machine $machine): void
    {
        $actor = $machine->workspace?->owner;
        $rows = AppLoadBalancer::query()->where('machine_id', $machine->id)->get();
        foreach ($rows as $row) {
            $this->removeRow($row, $machine, $row->service, $actor);
        }
    }

    /**
     * Carries on taking down load balancers whose removal failed: those of
     * apps whose scaling was turned off or removed, and those whose machine
     * has gone since. Run every minute with the autoscaler.
     */
    public function retryRemovals(): int
    {
        $done = 0;
        foreach (AppLoadBalancer::query()->where('state', AppLoadBalancer::REMOVING)->with(['machine', 'workspace.owner'])->get() as $row) {
            try {
                if ($row->machine !== null) {
                    $this->remove($row->machine, $row->service, $row->machine->workspace?->owner);
                } else {
                    // Its machine is gone: a stand-in in its workspace is
                    // enough for the drivers to find and delete what's left.
                    $standIn = (new Machine)->forceFill(['workspace_id' => $row->workspace_id, 'name' => $row->service]);
                    $this->removeRow($row, $standIn, $row->service, $row->workspace?->owner);
                }
                $done += AppLoadBalancer::query()->whereKey($row->id)->exists() ? 0 : 1;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $done;
    }

    /** Takes a row's resources down, and the row with them once that's confirmed. */
    private function removeRow(AppLoadBalancer $row, Machine $entry, string $app, ?User $user): bool
    {
        if ($this->teardownRow($row, $entry, $app, $user)) {
            $row->delete();

            return true;
        }
        $row->forceFill(['state' => AppLoadBalancer::REMOVING, 'workspace_id' => $row->workspace_id ?? $entry->workspace_id])->save();

        return false;
    }

    /**
     * Builds transient TLS material for multi-entry / edge proxy daemon jobs.
     * Secrets always go in `secretEnv` (never stored in daemon_jobs.command).
     *
     * @return array{job: array<string, mixed>, secretEnv: array<string, string>}
     */
    public static function originTlsPayload(AppLoadBalancer $lb, Machine $entry, string $app): array
    {
        $config = $lb->config ?? [];
        $tlsMode = is_string($config['tls_mode'] ?? null) ? $config['tls_mode'] : 'dns01';

        if ($tlsMode === 'origin_ca' && $lb->hasOriginCa()) {
            $secrets = $lb->secrets ?? [];

            return [
                'job' => ['tls_mode' => 'origin_ca'],
                'secretEnv' => [
                    'SERVEROS_ORIGIN_CERT' => (string) ($secrets['origin_ca_cert'] ?? ''),
                    'SERVEROS_ORIGIN_KEY' => (string) ($secrets['origin_ca_key'] ?? ''),
                ],
            ];
        }

        if ($tlsMode === 'tunnel') {
            return ['job' => ['tls_mode' => 'tunnel'], 'secretEnv' => []];
        }

        // Default: ACME DNS-01 using the workspace's connected Cloudflare Bearer token (if matched).
        $spec = AppDeploys::spec($entry, $app) ?? [];
        $domains = DeployRequest::plainDomains(array_values(array_filter((array) ($spec['domains'] ?? []), 'is_string')));
        if ($domains !== []) {
            $dns = app(CloudflareDns::class);
            $match = $dns->zoneFor($entry->workspace_id, $domains[0]);
            if ($match !== null) {
                $token = $match['integration']->credential('token');
                if ($token !== '') {
                    return [
                        'job' => ['tls_mode' => 'dns01', 'dns_provider' => 'cloudflare'],
                        'secretEnv' => ['CLOUDFLARE_API_TOKEN' => $token],
                    ];
                }
            }
        }

        return ['job' => ['tls_mode' => 'auto'], 'secretEnv' => []];
    }

    /**
     * Scaling tab props for load balancing: active state, all drivers with
     * availability, live origins, and driver-specific metadata (never secrets).
     *
     * @return array<string, mixed>
     */
    public function props(Machine $entry, string $app): array
    {
        $setting = self::setting($entry, $app);
        $origins = $this->origins($entry, $app);
        $row = AppLoadBalancer::query()->where('machine_id', $entry->id)->where('service', $app)->first();

        $enabled = $entry->workspace->hasFeature(Feature::LoadBalancing);
        $drivers = [];
        foreach ($this->providers->all() as $driver) {
            $avail = $enabled || $driver->key() === EntryProxyDriver::KEY
                ? $driver->available($entry, $app)
                : ['usable' => false, 'reason' => __('Load balancing isn’t enabled on this workspace.'), 'details' => []];
            $drivers[] = [
                'key' => $driver->key(),
                'name' => $driver->name(),
                'description' => $driver->description(),
                'needsMultiEntry' => $driver->needsMultiEntry(),
                'usable' => $avail['usable'],
                'reason' => $avail['reason'],
                'details' => $avail['details'],
            ];
        }

        $activeDriver = $this->providers->get($setting['driver']);
        $activeRow = $row ?? new AppLoadBalancer(['driver' => $setting['driver'], 'config' => []]);
        $extra = $activeDriver !== null ? $activeDriver->props($activeRow, $entry, $app, $origins) : [];

        // Recommend Cloudflare automatically when its zone matches, otherwise entry_proxy.
        $cfAvailable = collect($drivers)->firstWhere('key', CloudflareLoadBalancerDriver::KEY)['usable'] ?? false;

        return [
            'enabled' => $entry->workspace->hasFeature(Feature::LoadBalancing),
            'recommended' => $cfAvailable ? CloudflareLoadBalancerDriver::KEY : EntryProxyDriver::KEY,
            'setting' => $setting,
            'state' => $row !== null ? $row->state : AppLoadBalancer::IDLE,
            'mode' => $row?->mode,
            'address' => $row?->address,
            'hostname' => $row?->hostname,
            'error' => $row?->error,
            'syncedAt' => $row?->synced_at?->toIso8601String(),
            'hasOriginCa' => $row?->hasOriginCa() ?? false,
            'origins' => array_map(fn (LoadBalancerOrigin $o) => $o->toArray(), $origins),
            'drivers' => $drivers,
            'details' => $extra,
        ];
    }

    private function syncNow(Machine $entry, string $app, ?User $user): AppLoadBalancer
    {
        $this->sent = [];
        // The caller's copy of the machine may be older than the lock: a
        // save that ran while this waited has changed the setting since.
        // The driver is chosen from the setting as it is now.
        if ($entry->exists) {
            $entry->refresh();
        }
        $setting = self::setting($entry, $app);
        $driver = $this->providers->get($setting['driver']) ?? app(EntryProxyDriver::class);
        $origins = $this->origins($entry, $app);

        $row = AppLoadBalancer::query()->firstOrNew(['machine_id' => $entry->id, 'service' => $app]);

        // A removal that failed carries on before anything else: a normal
        // sync would hand its resources to whatever driver is set now.
        if ($row->exists && $row->state === AppLoadBalancer::REMOVING) {
            if (! $this->removeRow($row, $entry, $app, $user)) {
                return $row;
            }
            if (! self::active($entry, $app)) {
                return new AppLoadBalancer(['machine_id' => $entry->id, 'service' => $app, 'driver' => $driver->key()]);
            }
            $row = new AppLoadBalancer(['machine_id' => $entry->id, 'service' => $app]);
        }
        // The row still holds another driver's resources: the setting moved
        // on without them being taken down. They go first; handing the row
        // to the new driver would forget a load balancer that's still billed.
        if ($row->exists && $row->driver !== $driver->key() && ! $this->teardownRow($row, $entry, $app, $user)) {
            $row->forceFill(['state' => AppLoadBalancer::REMOVING, 'workspace_id' => $row->workspace_id ?? $entry->workspace_id])->save();

            return $row;
        }
        $row->workspace_id ??= $entry->workspace_id;

        // Enforce workspace entitlement on explicit and automatic syncs too (entry_proxy is always free).
        if ($driver->key() !== EntryProxyDriver::KEY && ! $entry->workspace->hasFeature(Feature::LoadBalancing)) {
            $row->forceFill([
                'driver' => $driver->key(),
                'state' => AppLoadBalancer::FAILED,
                'error' => __('Load balancing isn’t enabled on this workspace.'),
            ])->save();

            return $row;
        }

        $row->forceFill([
            'driver' => $driver->key(),
            'state' => AppLoadBalancer::SYNCING,
            'config' => [
                ...(is_array($row->config) ? $row->config : []),
                'steering' => $setting['steering'],
                'session_affinity' => $setting['sessionAffinity'],
                'tls_mode' => $setting['tlsMode'],
                'edge_nodes' => $setting['edgeNodes'],
                'integration_id' => $setting['integrationId'],
                'region' => $setting['region'],
                'protocol' => $setting['protocol'],
                'force_dns_fallback' => $setting['forceDnsFallback'],
            ],
        ])->save();

        try {
            // When a driver sends public traffic directly to secondary machines, ensure
            // their reverse proxies are configured to serve the app's domains + TLS + site policy.
            if ($driver->needsMultiEntry()) {
                $this->sent = [...$this->sent, ...$this->syncMultiEntryNodes($row, $entry, $app, $user)];
            }

            $result = $driver->sync($row, $entry, $app, $origins, $user);
            $this->sent = [...$this->sent, ...$result->jobs];
        } catch (Throwable $e) {
            report($e);
            $row->forceFill([
                'state' => AppLoadBalancer::FAILED,
                'error' => mb_substr($e->getMessage(), 0, 500),
                'synced_at' => now(),
            ])->save();

            return $row;
        }

        // A failed sync proves nothing about what exists at the provider: the
        // resources saved before (and any made before it failed) are kept
        // until a sync replaces them or a removal confirms they're gone.
        $failed = $result->state === AppLoadBalancer::FAILED;
        $keep = fn (?string $new, ?string $old): ?string => $failed && ($new === null || $new === '') ? $old : $new;
        $row->forceFill([
            'mode' => $failed ? ($result->mode ?? $row->mode) : $result->mode,
            'integration_id' => $failed ? ($result->integrationId ?? $row->integration_id) : $result->integrationId,
            'external_id' => $keep($result->externalId, $row->external_id),
            'pool_id' => $keep($result->poolId, $row->pool_id),
            'monitor_id' => $keep($result->monitorId, $row->monitor_id),
            'region' => $keep($result->region, $row->region),
            'hostname' => $result->hostname,
            'address' => $keep($result->address, $row->address),
            'origins' => array_map(fn (LoadBalancerOrigin $o) => $o->toArray(), $origins),
            'config' => $result->config !== [] ? $result->config : $row->config,
            'state' => $result->state,
            'error' => $result->error !== null ? mb_substr($result->error, 0, 500) : null,
            'synced_at' => now(),
        ])->save();

        return $row;
    }

    /**
     * Configures secondary machines running copies of the app to also serve its
     * domains over HTTPS/HTTP directly (using DNS-01, Origin CA, or Tunnel TLS).
     */
    /** @return list<string> the jobs sent */
    private function syncMultiEntryNodes(AppLoadBalancer $row, Machine $entry, string $app, ?User $user): array
    {
        $actor = $user ?? $entry->workspace?->owner;
        if ($actor === null) {
            return [];
        }
        $spec = AppDeploys::spec($entry, $app) ?? [];
        $domains = DeployRequest::plainDomains(array_values(array_filter((array) ($spec['domains'] ?? []), 'is_string')));
        if ($domains === []) {
            return [];
        }
        $sent = [];
        $tls = self::originTlsPayload($row, $entry, $app);
        $siteOptions = SiteSwitches::job($app, SiteSwitches::stored($entry, $app))['options'];
        $queue = app(DaemonJobQueue::class);

        foreach (AppNodes::rows($entry, $app) as $remote) {
            $node = $remote->node;
            // A machine switching versions serves the new one already.
            if (! in_array($remote->state, self::SERVING, true) || $remote->replicas < 1 || ! $node->isReporting() || ! DaemonJobQueue::canRunMultiEntry($node)) {
                continue;
            }
            if ($queue->unavailable($node, 'upstreams') !== null) {
                continue;
            }
            $localUpstreams = array_map(fn (int $port) => '127.0.0.1:'.$port, $remote->serving());
            if ($localUpstreams === []) {
                continue;
            }
            try {
                $sent[] = $queue->queue($node, $actor, 'upstreams', [
                    'type' => 'upstreams',
                    'service' => $app,
                    'edge' => true,
                    'domains' => $domains,
                    'remote' => $localUpstreams,
                    'health' => $spec['health'] ?? null,
                    'options' => $siteOptions,
                    ...$tls['job'],
                ], $app, 180, trigger: AppNodes::TRIGGER, audit: false, secretEnv: $tls['secretEnv'])->id;
            } catch (RuntimeException $e) {
                report($e);
            }
        }

        return $sent;
    }

    /**
     * The local ports the entry's own copies answer on now: from its live
     * deploy or rollback, or from a scale of that release that finished
     * after it (scales add and remove copies without a new release).
     *
     * @return list<int>
     */
    public static function entryPorts(Machine $entry, string $app): array
    {
        $live = AppNodes::liveJob($entry, $app);
        if ($live === null) {
            return [];
        }
        $liveAt = $live->finished_at ?? $live->created_at;
        $scale = DaemonJob::query()->where('machine_id', $entry->id)->where('service', $app)->where('kind', 'scale')
            ->where('state', 'succeeded')->when($liveAt !== null, fn ($query) => $query->where('finished_at', '>=', $liveAt))
            ->orderByDesc('finished_at')->orderByDesc('created_at')->limit(20)->get()
            ->first(fn (DaemonJob $job) => ! ($job->command['job']['elsewhere'] ?? false) && is_array($job->result));
        $result = is_array($scale?->result) ? $scale->result : (is_array($live->result) ? $live->result : []);

        return array_values(array_unique(array_filter(AppNodes::portsOf($result), fn (int $port) => $port > 1023)));
    }

    private function teardownRow(AppLoadBalancer $row, Machine $entry, string $app, ?User $user): bool
    {
        $driver = $this->providers->get($row->driver);
        if ($driver === null) {
            return true;
        }
        try {
            $driver->remove($row, $entry, $app, $user);
        } catch (Throwable $e) {
            report($e);
            $row->forceFill(['error' => mb_substr($e->getMessage(), 0, 500)])->save();

            return false;
        }
        // Clear stale provider IDs so a subsequent driver never reuses an old driver's resource IDs.
        $row->forceFill([
            'mode' => null,
            'integration_id' => null,
            'external_id' => null,
            'pool_id' => null,
            'monitor_id' => null,
            'region' => null,
            'address' => null,
            'error' => null,
        ])->save();

        return true;
    }

    /** @param  list<int>  $ports */
    private function makeOrigin(Machine $machine, int $replicas, int $totalReplicas, ?string $wireguardIp, array $ports, bool $isEntry, bool $healthy): LoadBalancerOrigin
    {
        $tunnel = CloudflareTunnel::active($machine) ? CloudflareTunnel::target($machine) : null;
        $target = CloudflareDns::target($machine);
        $publicIp = $target !== null && $target[0] !== 'CNAME' ? $target[1] : null;
        $weight = round($replicas / max(1, $totalReplicas), 4);

        return new LoadBalancerOrigin(
            machineId: $machine->id,
            machineName: $machine->name,
            address: $publicIp,
            port: 443,
            replicas: $replicas,
            weight: $weight,
            tunnelTarget: $tunnel,
            wireguardIp: $wireguardIp,
            ports: $ports,
            isEntry: $isEntry,
            healthy: $healthy,
        );
    }
}
