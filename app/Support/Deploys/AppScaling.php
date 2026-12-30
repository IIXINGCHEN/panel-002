<?php

namespace App\Support\Deploys;

use App\Enums\Limit;
use App\Models\AppElasticNode;
use App\Models\AppRemote;
use App\Models\AppScalingEvent;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\ServiceSample;
use App\Models\User;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\LoadBalancing\AppLoadBalancing;
use App\Support\Projects\ProjectNetwork;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Running an app as several copies on its machine, behind the machine's
 * reverse proxy. Off by default. Set on the app's page, kept with its other
 * switches (machines.app_settings[<app>]['scaling']):
 *
 * - manual: a number of copies, started or stopped straight away;
 * - auto: a minimum and maximum, and the CPU each copy should use, which
 *   the autoscaler (Autoscaler) keeps the app at.
 *
 * The daemon does the work in a `scale` job: copies are health checked
 * before the proxy sends them anything, and taken out of the proxy and
 * drained before they stop. Every decision, and every time the autoscaler
 * held steady and why, is kept in app_scaling_events for the page's log.
 */
final class AppScaling
{
    public const int MAX = 20;

    public const int DEFAULT_TARGET = 70;

    public const int MIN_TARGET = 20;

    public const int MAX_TARGET = 95;

    public const int MIN_MEMORY_TARGET = 30;

    public const int MAX_MEMORY_TARGET = 95;

    public const int MIN_RPS_TARGET = 5;

    public const int MAX_RPS_TARGET = 100000;

    public const int MIN_P95_TARGET_MS = 50;

    public const int MAX_P95_TARGET_MS = 30000;

    public const int MIN_UP_COOLDOWN = 30;

    public const int MAX_UP_COOLDOWN = 600;

    public const int MIN_DOWN_COOLDOWN = 120;

    public const int MAX_DOWN_COOLDOWN = 3600;

    public const int MIN_STEP = 1;

    public const int MAX_STEP = 10;

    public const int DEFAULT_STEP = 4;

    public const string COMPOSE_SERVICE_PATTERN = '/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,62}$/';

    public const array MODES = ['off', 'manual', 'auto'];

    public const string TRIGGER = 'autoscale';

    /** How long a copy taken out of the proxy has to finish its requests. */
    public const int DRAIN_SECS = 10;

    /** Memory a copy is counted as needing at the least, in MB. */
    public const int MIN_COPY_MB = 64;

    private const array DATABASES = ['postgres', 'postgresql', 'mysql', 'mariadb', 'mongo', 'mongodb', 'redis', 'valkey', 'keydb', 'dragonfly',
        'clickhouse', 'elasticsearch', 'opensearch', 'cassandra', 'couchdb', 'influxdb', 'rabbitmq', 'minio', 'etcd', 'memcached', 'neo4j', 'cockroach', 'timescaledb',
        'timescaledb-ha', 'pgvector', 'postgis', 'percona', 'percona-server'];

    public function __construct(private readonly DaemonJobQueue $queue) {}

    /**
     * The most copies an app on this machine may run as: the workspace's
     * limit (Limit::AppCopies), and never over MAX.
     */
    public static function most(Machine $machine): int
    {
        $limit = $machine->workspace?->limitOf(Limit::AppCopies);

        return max(1, min(self::MAX, $limit ?? self::MAX));
    }

    /** Seconds a save waits for the autoscaler to let go of the app. */
    public static int $lockWait = 5;

    /**
     * Held while a person saves an app's scaling and while the autoscaler
     * decides for it, so neither acts on what the other is changing.
     */
    public static function lock(Machine $machine, string $app): Lock
    {
        return Cache::lock('app-scaling:'.$machine->id.':'.$app, 60);
    }

    /** @return array{mode: string, replicas: int, min: int, max: int, cpuTarget: int, memoryTarget: int|null, rpsTarget: int|null, p95TargetMs: int|null, upCooldownSecs: int, downCooldownSecs: int, maxStep: int, coordinatedRollout: bool, sharedStorage: bool, composeService: string|null, userId: int|null, nodes: list<int>} */
    public static function setting(Machine $machine, string $app): array
    {
        $s = $machine->app_settings[$app]['scaling'] ?? [];
        $s = is_array($s) ? $s : [];
        $int = fn (string $key, int $default) => is_numeric($s[$key] ?? null) ? (int) $s[$key] : $default;
        $optInt = fn (string $key, int $lo, int $hi) => is_numeric($s[$key] ?? null) ? max($lo, min($hi, (int) $s[$key])) : null;
        // A limit lowered after the app was scaled brings it down to it.
        $most = $s === [] ? self::MAX : self::most($machine);
        $min = max(1, min($most, $int('min', 1)));
        $composeService = is_string($s['compose_service'] ?? null) && preg_match(self::COMPOSE_SERVICE_PATTERN, $s['compose_service']) === 1
            ? $s['compose_service']
            : null;

        return [
            'mode' => in_array($s['mode'] ?? null, self::MODES, true) ? $s['mode'] : 'off',
            'replicas' => max(1, min($most, $int('replicas', 1))),
            'min' => $min,
            'max' => max($min, min($most, $int('max', 4))),
            'cpuTarget' => max(self::MIN_TARGET, min(self::MAX_TARGET, $int('cpu_target', self::DEFAULT_TARGET))),
            'memoryTarget' => $optInt('memory_target', self::MIN_MEMORY_TARGET, self::MAX_MEMORY_TARGET),
            'rpsTarget' => $optInt('rps_target', self::MIN_RPS_TARGET, self::MAX_RPS_TARGET),
            'p95TargetMs' => $optInt('p95_target_ms', self::MIN_P95_TARGET_MS, self::MAX_P95_TARGET_MS),
            'upCooldownSecs' => max(self::MIN_UP_COOLDOWN, min(self::MAX_UP_COOLDOWN, $int('up_cooldown_secs', Autoscaler::UP_COOLDOWN))),
            'downCooldownSecs' => max(self::MIN_DOWN_COOLDOWN, min(self::MAX_DOWN_COOLDOWN, $int('down_cooldown_secs', Autoscaler::DOWN_COOLDOWN))),
            'maxStep' => max(self::MIN_STEP, min(self::MAX_STEP, $int('max_step', self::DEFAULT_STEP))),
            'coordinatedRollout' => (bool) ($s['coordinated_rollout'] ?? false),
            'sharedStorage' => (bool) ($s['shared_storage'] ?? false),
            'composeService' => $composeService,
            'userId' => is_int($s['user_id'] ?? null) ? $s['user_id'] : null,
            // Other machines of its project copies may run on.
            'nodes' => array_values(array_unique(array_filter(is_array($s['nodes'] ?? null) ? $s['nodes'] : [], 'is_int'))),
        ];
    }

    /** Copies running everywhere: on its own machine and on others. */
    public static function total(Machine $machine, string $app): int
    {
        return self::running($machine, $app) + AppNodes::replicas($machine, $app);
    }

    /**
     * Whether the app was stopped or removed by hand since its live release
     * started: nothing starts copies of it then, here or elsewhere, until
     * it's started or deployed again.
     */
    public static function stoppedByHand(Machine $machine, string $app): bool
    {
        $stopped = $machine->app_settings[$app]['stopped'] ?? null;

        return is_string($stopped) && $stopped === AppNodes::liveJob($machine, $app)?->id;
    }

    /**
     * Notes the app as stopped by hand (at its live release), or started
     * again. Only the autoscaler reads it, so nothing is noted while the
     * scaling gate is unset or the app isn't scaled; a note left from
     * before is still cleared when it starts.
     */
    public static function markStopped(Machine $machine, string $app, bool $stopped): void
    {
        $noted = isset($machine->app_settings[$app]['stopped']);
        $scaled = filled(config('daemon.scaling_since')) && self::setting($machine, $app)['mode'] !== 'off';
        if (! $noted && (! $stopped || ! $scaled)) {
            return;
        }
        $release = $stopped && $scaled ? AppNodes::liveJob($machine, $app)?->id : null;
        self::changeSettings($machine, $app, function (array $settings) use ($release) {
            if ($release !== null && in_array($settings['scaling']['mode'] ?? null, ['manual', 'auto'], true)) {
                return [...$settings, 'stopped' => $release];
            }
            unset($settings['stopped']);

            return $settings;
        });
    }

    /**
     * Changes one app's settings (machines.app_settings[<app>]), read again
     * under a lock on the machine's row and written back with only that
     * app's entry changed, so a save made since `$machine` was read is
     * kept. `$machine` is given what was written.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $change
     */
    public static function changeSettings(Machine $machine, string $app, callable $change): void
    {
        $written = DB::transaction(function () use ($machine, $app, $change) {
            $row = Machine::query()->whereKey($machine->id)->lockForUpdate()->first(['id', 'app_settings']);
            if ($row === null) {
                return null;
            }
            $settings = $row->app_settings ?? [];
            $before = is_array($settings[$app] ?? null) ? $settings[$app] : [];
            $after = $change($before);
            if ($after === $before) {
                return $settings;
            }
            $settings[$app] = $after;
            $row->forceFill(['app_settings' => $settings])->save();

            return $settings;
        });
        if ($written !== null) {
            $machine->forceFill(['app_settings' => $written])->syncOriginalAttribute('app_settings');
        }
    }

    /** A change being made, here or on another machine. */
    public static function changing(Machine $machine, string $app): bool
    {
        return self::pending($machine, $app) !== null || AppNodes::busy($machine, $app);
    }

    /** Memory free for copies on a machine after the reserve, in MB. Null when it hasn't said. */
    public static function spareMb(Machine $machine): ?int
    {
        $totalMb = intdiv((int) ($machine->facts['memory_bytes'] ?? 0), 1048576);
        if ($totalMb <= 0 || $machine->memory_used_mb === null) {
            return null;
        }

        return $totalMb - $machine->memory_used_mb - max(256, intdiv($totalMb, 10));
    }

    /**
     * Why copies of this app wouldn't be safe, or null when they would be.
     *
     * @param  array<string, mixed>|null  $spec
     */
    public static function unsafeReason(Machine $machine, string $app, ?array $spec, ?bool $sharedStorage = null, ?string $composeService = null): ?ScalingReason
    {
        if ($spec === null || ! AppDeploys::isApp($spec)) {
            return ScalingReason::of('Only apps ServerOS builds or runs from an image can run as several copies.');
        }
        $saved = self::setting($machine, $app);
        if (filled($spec['compose_file'] ?? null)) {
            if (! DaemonJobQueue::canScaleCompose($machine)) {
                return ScalingReason::of('This app runs from a Compose file. Set replicas there instead.');
            }
            $targetService = $composeService ?? $saved['composeService'];
            if ($targetService === null || $targetService === '') {
                return ScalingReason::of('This app runs from a Compose file. Pick which stateless service in the stack to scale.');
            }
            if (self::isDatabaseName($targetService)) {
                return ScalingReason::of(':service looks like a database service. Only stateless web or API services in a Compose stack can be scaled.', ['service' => $targetService]);
            }
        }
        if (self::isDatabase($machine, $app, $spec)) {
            return ScalingReason::of('This app is a database. Copies of it would each keep their own data, so it runs as one.');
        }
        if (! empty($spec['volumes'])) {
            // Each counts only once the daemon has it: an older one mounts a
            // read-only volume writable and ignores shared storage.
            $allReadOnly = self::allVolumesReadOnly((array) $spec['volumes']) && DaemonJobQueue::canMountReadOnly($machine);
            $shared = ($sharedStorage ?? $saved['sharedStorage']) && DaemonJobQueue::canShareStorage($machine);
            if (! $allReadOnly && ! $shared) {
                return ScalingReason::of('This app keeps data in volumes, and copies would share it. Keep the data in a database or object storage instead.');
            }
        }
        if (AppSchedules::of($machine, $app) !== []) {
            return ScalingReason::of('This app runs scheduled commands, which have to run once. Move them to an app of their own first.');
        }
        if (! is_array($spec['health'] ?? null) || blank($spec['health']['path'] ?? null)) {
            return ScalingReason::of('This app has no health check, so a new copy can’t be told to be up before it gets requests. Add one in its deploy settings.');
        }
        $domains = array_filter((array) ($spec['domains'] ?? []), 'is_string');
        if ($domains === [] || $machine->proxy === 'none') {
            return ScalingReason::of('Copies share requests through ServerOS’s reverse proxy, so the app needs a domain it serves.');
        }

        return null;
    }

    /** @param  array<mixed>  $volumes */
    public static function allVolumesReadOnly(array $volumes): bool
    {
        if ($volumes === []) {
            return true;
        }
        foreach ($volumes as $volume) {
            if (! is_array($volume) || ($volume['read_only'] ?? false) !== true) {
                return false;
            }
        }

        return true;
    }

    /**
     * Stateless services detected for a Compose app on this machine, excluding
     * known database service names.
     *
     * @return list<string>
     */
    public static function composeServices(Machine $machine, string $app): array
    {
        $found = [];
        foreach ((array) ($machine->inventory['services'] ?? []) as $service) {
            if (! is_array($service)) {
                continue;
            }
            $svc = self::composeServiceOf($service, $app);
            if ($svc !== null && ! self::isDatabaseName($svc)) {
                $found[$svc] = true;
            }
        }

        $names = array_keys($found);
        sort($names);

        return $names;
    }

    public static function isDatabaseName(string $name): bool
    {
        $clean = strtolower(preg_replace('/[:@].*$/', '', substr((string) strrchr('/'.$name, '/'), 1)) ?? '');
        foreach (self::DATABASES as $db) {
            if ($clean === $db || str_starts_with($clean, $db.'-') || str_starts_with($clean, $db.'_') || str_ends_with($clean, '-'.$db) || str_ends_with($clean, '_'.$db)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Why copies of this app wouldn't be safe, in the reader's language,
     * or null when they would be.
     *
     * @param  array<string, mixed>|null  $spec
     */
    public static function unsafe(Machine $machine, string $app, ?array $spec): ?string
    {
        return self::unsafeReason($machine, $app, $spec)?->translated();
    }

    /**
     * Why the app can't be scaled at all here, in the reader's language,
     * or null when it can.
     *
     * @param  array<string, mixed>|null  $spec
     */
    public static function unavailable(Machine $machine, string $app, ?array $spec, ?bool $sharedStorage = null, ?string $composeService = null): ?string
    {
        return self::unavailableReason($machine, $app, $spec, $sharedStorage, $composeService)?->translated();
    }

    /**
     * Why the app can't be scaled at all here, or null when it can.
     *
     * @param  array<string, mixed>|null  $spec
     */
    public static function unavailableReason(Machine $machine, string $app, ?array $spec, ?bool $sharedStorage = null, ?string $composeService = null): ?ScalingReason
    {
        if (! DaemonJobQueue::canScale($machine)) {
            return ScalingReason::of(':machine’s daemon is too old to run an app as several copies. It updates itself, or run “sudo serverosd update” on the server.', ['machine' => $machine->name]);
        }

        return self::unsafeReason($machine, $app, $spec, $sharedStorage, $composeService);
    }

    /** Whether an image is a database's own, like postgres:18 or ghcr.io/acme/mariadb. */
    public static function isDatabaseImage(string $image): bool
    {
        $last = strtolower(preg_replace('/[:@].*$/', '', substr((string) strrchr('/'.$image, '/'), 1)) ?? '');

        return in_array($last, self::DATABASES, true);
    }

    /** @param  array<string, mixed>  $spec */
    public static function isDatabase(Machine $machine, string $app, array $spec): bool
    {
        $image = ImageDeploy::of($spec)['reference'] ?? null;
        $name = $image !== null ? $image->repository : (is_string($spec['build']['image'] ?? null) ? $spec['build']['image'] : null);
        if ($name !== null && self::isDatabaseImage($name)) {
            return true;
        }
        $found = AppReleases::find($machine, $app);

        return ($found['kind'] ?? null) === 'database';
    }

    /** How many copies the app runs now, as the machine last said. */
    public static function running(Machine $machine, string $app): int
    {
        $job = DaemonJob::query()
            ->where('machine_id', $machine->id)
            ->where('service', $app)
            ->whereIn('kind', ['deploy', 'rollback', 'scale'])
            ->where('state', 'succeeded')
            ->orderByDesc('finished_at')
            ->orderByDesc('created_at')
            ->first();
        $replicas = $job?->result['replicas'] ?? null;

        return is_int($replicas) && $replicas > 0 ? $replicas : 1;
    }

    /** A scale of the app the machine is still working on. */
    public static function pending(Machine $machine, string $app): ?DaemonJob
    {
        return DaemonJob::query()
            ->where('machine_id', $machine->id)
            ->where('service', $app)
            ->where('kind', 'scale')
            ->whereIn('state', ['queued', 'running'])
            ->where('created_at', '>=', now()->subMinutes(30))
            ->latest()
            ->get()
            ->first(fn (DaemonJob $job) => ! $job->isStale());
    }

    /**
     * What one more copy is counted as needing, in MB: its memory limit,
     * or what its copies use now with a quarter on top.
     *
     * @param  list<string>  $keys  the app's containers
     */
    public static function perCopyMb(Machine $machine, string $app, array $keys): int
    {
        $limit = AppLimits::setting($machine, $app)['memoryMb'] ?? 0;
        $stats = $machine->service_stats ?? [];
        $used = collect($keys)->map(fn (string $key) => $stats[$key]['memUsed'] ?? null)->filter(fn ($v) => is_numeric($v));
        $usedMb = $used->isEmpty() ? 0 : (int) ceil(((float) $used->avg()) / 1048576 * 1.25);

        return max((int) $limit, $usedMb, self::MIN_COPY_MB);
    }

    /**
     * How many more copies fit in the machine's free memory, keeping a
     * tenth of it (256 MB at least) for everything else. Null when the
     * machine hasn't said how much it has.
     *
     * @param  list<string>  $keys
     */
    public static function fits(Machine $machine, string $app, array $keys): ?int
    {
        $spare = self::spareMb($machine);

        return $spare === null ? null : max(0, intdiv($spare, self::perCopyMb($machine, $app, $keys)));
    }

    /**
     * Where `$to` copies go: the app's own machine and each other machine
     * it may use. Machines no longer chosen go to 0. More copies go where
     * there's the most memory left (its own machine first on a tie); fewer
     * come off other machines first, the one running most, then its own
     * (never below 1). A machine that hasn't the memory gets none.
     *
     * For the autoscaler (`$auto`), a machine whose copies failed gets none
     * while they wait to be started again, or once they were started too
     * often (Autoscaler::waiting()): those machines are listed in `waiting`.
     *
     * @return array{here: int, nodes: array<int, int>, total: int, waiting: list<string>}
     */
    public static function plan(Machine $machine, string $app, int $to, bool $auto = false): array
    {
        $setting = self::setting($machine, $app);
        $keys = self::containers($machine, $app);
        $per = self::perCopyMb($machine, $app, $keys);
        $here = self::running($machine, $app);
        $nodes = [];
        // Memory not reported counts as none.
        $room = ['here' => self::fits($machine, $app, $keys) ?? 0];
        $usable = AppNodes::candidates($machine, $app)->keyBy('id');
        // Copies on a machine that was lost may still run there, but they're
        // replaced or stopped before any start: their memory is free.
        $held = [];
        $backingOff = [];
        foreach (AppNodes::rows($machine, $app) as $row) {
            $nodes[$row->node_machine_id] = in_array($row->state, ['failed', 'lost'], true) ? 0 : (int) $row->replicas;
            $held[$row->node_machine_id] = $row->state === 'lost' ? (int) $row->replicas * $per : 0;
            if ($auto && Autoscaler::waiting($machine, $app, $row)) {
                $backingOff[$row->node_machine_id] = true;
            }
        }
        $waiting = [];
        $clashes = AppNodes::clashing($usable->only($setting['nodes'])->values(), $app, $machine);
        foreach ($setting['nodes'] as $id) {
            $node = $usable->get($id);
            if ($node === null || ! $node->isReporting() || ! DaemonJobQueue::canRunElsewhere($node) || ($clashes[$id] ?? null) !== null) {
                continue;
            }
            $nodes[$id] ??= 0;
            if (isset($backingOff[$id])) {
                $room[$id] = 0;
                $waiting[] = $node->name;

                continue;
            }
            $spare = self::spareMb($node);
            $room[$id] = $spare === null ? 0 : max(0, intdiv($spare + ($held[$id] ?? 0), $per));
        }
        // Machines no longer chosen (or gone) give their copies up.
        foreach (array_keys($nodes) as $id) {
            if (! array_key_exists($id, $room)) {
                $nodes[$id] = 0;
            }
        }
        while ($here + array_sum($nodes) > $to) {
            $busiest = collect($nodes)->filter(fn (int $n) => $n > 0)->sortDesc()->keys()->first();
            if ($busiest !== null) {
                $nodes[$busiest]--;
            } elseif ($here > 1) {
                $here--;
            } else {
                break;
            }
        }
        while ($here + array_sum($nodes) < $to) {
            $best = collect($room)->filter(fn (int $r) => $r > 0)->sortDesc()->keys()->first();
            if ($best === null) {
                break;
            }
            $room[$best]--;
            if ($best === 'here') {
                $here++;
            } else {
                $nodes[(int) $best]++;
            }
        }

        return ['here' => $here, 'nodes' => $nodes, 'total' => $here + array_sum($nodes), 'waiting' => $waiting];
    }

    /**
     * The app's containers on the machine now: its live release's own
     * and its copies, by service key.
     *
     * @return list<string>
     */
    public static function containers(Machine $machine, string $app): array
    {
        $live = AppReleases::live($machine)[$app] ?? null;
        // A Compose app's copies are its scaled service's containers, named by
        // Compose (serveros-www-web-1), not by commit like a built app's.
        $compose = self::setting($machine, $app)['composeService'];
        $keys = [];
        foreach ($machine->inventory['services'] ?? [] as $service) {
            if (! is_array($service) || ($service['status'] ?? null) !== 'running' || ! is_string($service['key'] ?? null)) {
                continue;
            }
            if ($compose !== null && self::composeServiceOf($service, $app) === $compose) {
                $keys[] = $service['key'];

                continue;
            }
            $release = AppReleases::parse($service['name'] ?? null);
            if ($release === null || $release['app'] !== $app || ($live !== null && $release['commit'] !== $live)) {
                continue;
            }
            $keys[] = $service['key'];
        }

        return $keys;
    }

    /**
     * Which service of the app's Compose stack a container runs, from the
     * labels the daemon reports or, without them, its Compose name.
     *
     * @param  array<mixed>  $service
     */
    private static function composeServiceOf(array $service, string $app): ?string
    {
        $name = ltrim(is_string($service['name'] ?? null) ? $service['name'] : '', '/');
        if (is_string($service['compose_service'] ?? null) && $service['compose_service'] !== '') {
            $ours = ($service['compose_project'] ?? null) === $app || ($service['compose_project'] ?? null) === 'serveros-'.$app
                || str_starts_with($name, 'serveros-'.$app.'-') || str_starts_with($name, $app.'-');

            return $ours ? $service['compose_service'] : null;
        }
        if (preg_match('/^(?:serveros-)?'.preg_quote($app, '/').'-([a-zA-Z0-9][a-zA-Z0-9._-]{0,62})-\d+$/', $name, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    /**
     * The job with the app's copies on it: as many as it should run, when
     * it's scaled and its daemon can. Without scaling the daemon keeps as
     * many as run already, which is one.
     *
     * @param  array<string, mixed>  $job
     * @return array<string, mixed>
     */
    public static function forJob(Machine $machine, array $job): array
    {
        // Copies for another machine's proxy say how many they are.
        if ($job['elsewhere'] ?? false) {
            return $job;
        }
        unset($job['replicas']);
        $app = (string) ($job['service'] ?? '');
        $setting = self::setting($machine, $app);
        if (! DaemonJobQueue::canScale($machine)) {
            return $job;
        }
        // Off, or no longer safe to copy: copies that still run go.
        if ($setting['mode'] === 'off' || self::unsafe($machine, $app, $job) !== null) {
            return self::running($machine, $app) > 1 ? [...$job, 'replicas' => 1] : $job;
        }

        // Auto, or copies spread over machines: the daemon keeps as many as
        // run here when the deploy starts.
        $spread = $setting['nodes'] !== [] || AppNodes::rows($machine, $app)->isNotEmpty();
        $extra = array_filter([
            'compose_service' => $setting['composeService'],
            'shared_storage' => $setting['sharedStorage'] ? true : null,
        ], fn ($v) => $v !== null);

        return $setting['mode'] === 'manual' && ! $spread
            ? [...$job, 'replicas' => $setting['replicas'], ...$extra]
            : [...$job, ...$extra];
    }

    /**
     * The app was removed (a service_remove of its live release, from its
     * page, MCP, or its environment or project going): its scaling and
     * log go with it, so nothing scales an app that's gone, and a new app
     * of the same name starts with none, and its copies on other machines
     * stop, however it was removed. Removing an older release, or a copy,
     * keeps them.
     *
     * @param  array<string, mixed>  $before  the machine's inventory with it
     */
    public static function removed(Machine $machine, string $key, array $before, ?User $user = null): bool
    {
        $gone = collect((array) ($before['services'] ?? []))->first(fn ($service) => is_array($service) && ($service['key'] ?? null) === $key);
        $release = is_array($gone) ? AppReleases::parse(is_string($gone['name'] ?? null) ? $gone['name'] : null) : null;
        if ($release === null || $release['copy'] > 1 || (AppReleases::live($machine)[$release['app']] ?? null) !== $release['commit']) {
            return false;
        }
        $app = $release['app'];
        $user ??= $machine->workspace?->owner;
        if ($user !== null && AppNodes::rows($machine, $app)->isNotEmpty()) {
            app(AppNodes::class)->forget($machine, $app, $user);
        }
        app(AppLoadBalancing::class)->remove($machine, $app, $user);
        AppScalingEvent::query()->where('machine_id', $machine->id)->where('service', $app)->delete();
        $scaled = false;
        // A note that it was stopped by hand goes too.
        self::changeSettings($machine, $app, function (array $settings) use (&$scaled) {
            $scaled = isset($settings['scaling']);
            unset($settings['scaling'], $settings['stopped']);

            return $settings;
        });

        return $scaled;
    }

    /**
     * The app went from its machine without a removal the panel saw
     * (Autoscaler::vanished()): its scaling is turned off, as a removal
     * would, its copies elsewhere stop, and the log says why. Deploying it
     * again starts it as one copy.
     */
    public function vanished(Machine $machine, string $app): void
    {
        $user = $machine->workspace?->owner;
        if ($user !== null && AppNodes::rows($machine, $app)->isNotEmpty()) {
            app(AppNodes::class)->forget($machine, $app, $user, tellEntry: false);
        }
        app(AppLoadBalancing::class)->remove($machine, $app, $user);
        self::changeSettings($machine, $app, function (array $settings) {
            unset($settings['scaling'], $settings['stopped']);

            return $settings;
        });
        $total = self::running($machine, $app);
        self::record($machine, $app, 'refused', $total, $total, ScalingReason::of('Scaling was turned off: :machine no longer runs any container of :app. Deploy it again to scale it.', ['machine' => $machine->name, 'app' => $app]));
    }

    /**
     * Records a decision. A hold or refusal for the same reason as the
     * one before it counts up that row instead of adding one.
     *
     * @param  array<string, mixed>|null  $metrics
     */
    public static function record(Machine $machine, string $app, string $action, int $from, int $to, ScalingReason|string $reason, ?array $metrics = null, ?DaemonJob $job = null, ?User $user = null): AppScalingEvent
    {
        $reason = is_string($reason) ? ScalingReason::of($reason) : $reason;
        $text = mb_substr($reason->english(), 0, 500);
        $last = AppScalingEvent::query()->where('machine_id', $machine->id)->where('service', $app)->latest('id')->first();
        // Holds that differ only in their numbers (CPU now) are the same hold.
        if ($last !== null && in_array($action, ['hold', 'refused'], true) && $last->action === $action
            && ScalingReason::stored($last->reason_parts, $last->reason)->shape() === $reason->shape() && $last->from_replicas === $from) {
            $last->forceFill(['repeats' => $last->repeats + 1, 'reason' => $text, 'reason_parts' => $reason->toArray(), 'metrics' => $metrics, 'updated_at' => now()])->save();

            return $last;
        }

        $event = AppScalingEvent::query()->create([
            'machine_id' => $machine->id,
            'service' => $app,
            'action' => $action,
            'from_replicas' => $from,
            'to_replicas' => $to,
            'reason' => $text,
            'reason_parts' => $reason->toArray(),
            'metrics' => $metrics,
            'daemon_job_id' => $job?->id,
            'user_id' => $user?->id,
        ]);

        $old = AppScalingEvent::query()->where('machine_id', $machine->id)->where('service', $app)
            ->orderByDesc('id')->skip(AppScalingEvent::KEEP)->value('id');
        if ($old !== null) {
            AppScalingEvent::query()->where('machine_id', $machine->id)->where('service', $app)->where('id', '<=', $old)->delete();
        }

        return $event;
    }

    /**
     * Starts copies on the app's own machine that stopped again: a scale to
     * the number it runs, so the daemon replaces the ones that died. Copies
     * on other machines are left as they are. `$from` and `$to` count the
     * app's copies everywhere, for the log.
     *
     * @param  array<string, mixed>|null  $metrics
     */
    public function restartHere(Machine $machine, string $app, int $from, int $to, User $user, ScalingReason|string $reason, ?array $metrics = null): DaemonJob
    {
        $setting = self::setting($machine, $app);
        $job = $this->queue->queue($machine, $user, 'scale', array_filter([
            'type' => 'scale',
            'service' => $app,
            'replicas' => min(self::running($machine, $app), self::most($machine)),
            'drain_secs' => self::DRAIN_SECS,
            'compose_service' => $setting['composeService'],
            'shared_storage' => $setting['sharedStorage'] ? true : null,
        ], fn ($v) => $v !== null), $app, 600, trigger: self::TRIGGER, audit: false);
        self::record($machine, $app, 'up', $from, $to, $reason, $metrics, $job);

        return $job;
    }

    /**
     * Asks the machine to run the app as `$to` copies, and logs why. Over
     * several machines, what can't be changed on one is logged, and what
     * started on others goes on; it throws only when nothing could be.
     *
     * @param  array<string, mixed>|null  $metrics
     *
     * @throws RuntimeException when the job can't be sent
     */
    public function scale(Machine $machine, string $app, int $from, int $to, User $user, string $action, ScalingReason|string $reason, ?array $metrics = null, bool $auto = false): ?DaemonJob
    {
        $setting = self::setting($machine, $app);
        $extra = array_filter([
            'compose_service' => $setting['composeService'],
            'shared_storage' => $setting['sharedStorage'] ? true : null,
        ], fn ($v) => $v !== null);
        $spread = $setting['nodes'] !== [] || AppNodes::rows($machine, $app)->isNotEmpty();
        if (! $spread) {
            $job = $this->queue->queue($machine, $user, 'scale', [
                'type' => 'scale',
                'service' => $app,
                'replicas' => $to,
                'drain_secs' => self::DRAIN_SECS,
                ...$extra,
            ], $app, 600, trigger: $auto ? self::TRIGGER : null, audit: false);
            self::record($machine, $app, $action, $from, $to, $reason, $metrics, $job, $auto ? null : $user);

            return $job;
        }

        // Over machines: each one that changes gets its own steps. Copies
        // that start come first; where others go at the same time (they
        // move to other machines), those go once the new ones serve.
        $reason = is_string($reason) ? ScalingReason::of($reason) : $reason;
        $plan = self::plan($machine, $app, $to, $auto);
        $nodes = app(AppNodes::class);
        $rows = AppNodes::rows($machine, $app)->keyBy('node_machine_id');
        $have = fn (int $id) => ($row = $rows->get($id)) === null || in_array($row->state, ['failed', 'lost'], true) ? 0 : (int) $row->replicas;
        $more = array_filter($plan['nodes'], fn (int $count, int $id) => $count > $have($id), ARRAY_FILTER_USE_BOTH);
        $fewer = array_filter($plan['nodes'], fn (int $count, int $id) => $count < $have($id), ARRAY_FILTER_USE_BOTH);
        $replacing = ($more !== [] || $plan['here'] > self::running($machine, $app)) && $fewer !== [];
        $machines = Machine::query()->whereIn('id', array_keys($plan['nodes']))->get()->keyBy('id');
        $first = null;
        $where = [];
        /** @var list<array{machine: string, error: string}> $failed */
        $failed = [];
        $later = 0;
        $retried = [];
        if ($plan['here'] !== self::running($machine, $app)) {
            $first = $this->queue->queue($machine, $user, 'scale', [
                'type' => 'scale',
                'service' => $app,
                'replicas' => $plan['here'],
                'drain_secs' => self::DRAIN_SECS,
                ...$extra,
            ], $app, 600, trigger: $auto ? self::TRIGGER : null, audit: false);
            $where[] = ScalingReason::of(':count on :machine.', ['count' => $plan['here'], 'machine' => $machine->name]);
        }
        foreach ([...array_keys($more), ...array_keys($fewer)] as $id) {
            $node = $machines->get($id);
            $count = $plan['nodes'][$id];
            if ($node === null) {
                continue;
            }
            if ($replacing && isset($fewer[$id])) {
                // Kept until what replaces them serves; if none of it could
                // be started, kept for good.
                if (count($failed) < count($more) || $plan['here'] > self::running($machine, $app)) {
                    $nodes->replaceLater($rows->get($id) ?? throw new RuntimeException(ScalingReason::of(':app has no copies on :machine.', ['app' => $app, 'machine' => $node->name])->translated()), $count);
                    $later++;
                    $where[] = ScalingReason::of(':count on :machine once the new copies serve.', ['count' => $count, 'machine' => $node->name]);
                }

                continue;
            }
            try {
                $job = $nodes->setTarget($machine, $app, $node, $count, $user);
            } catch (RuntimeException $e) {
                // What's started already goes on: the log says what didn't.
                $failed[] = ['machine' => $node->name, 'error' => $e->getMessage()];

                continue;
            }
            if ($job !== null) {
                $first ??= $job;
                $where[] = ScalingReason::of(':count on :machine.', ['count' => $count, 'machine' => $node->name]);
                // Copies that failed there, started again: it counts as a
                // start there, as Autoscaler::nodeRepair()'s do.
                if ($auto && $rows->get($id)?->state === 'failed') {
                    $retried[] = $id;
                }
            }
        }
        if ($first === null && $failed !== [] && $later === 0) {
            throw new RuntimeException(implode(' ', array_map(fn (array $f) => ScalingReason::of('Not changed on :machine: :error', $f)->translated(), $failed)));
        }
        foreach ($where as $part) {
            $reason = $reason->then($part);
        }
        foreach ($failed as $f) {
            $reason = $reason->then('Not changed on :machine: :error', $f);
        }
        if ($plan['total'] !== $to) {
            $reason = $reason->then('Only :count fit in the machines’ memory.', ['count' => $plan['total']]);
        }
        if ($retried !== []) {
            $metrics = [...($metrics ?? []), 'retried' => $retried];
        }
        self::record($machine, $app, $action, $from, $plan['total'], $reason, $metrics, $first, $auto ? null : $user);

        return $first;
    }

    /**
     * Saves the app's scaling, and starts or stops copies when that's
     * needed now: a manual number that differs from what runs, auto limits
     * that what runs is outside of, or scaling turned off with copies
     * running.
     *
     * @param  array<string, mixed>  $input
     * @return array{setting: array<string, mixed>, job: DaemonJob|null}
     *
     * @throws ValidationException
     */
    public function change(Machine $machine, string $app, array $input, User $user): array
    {
        $lock = self::lock($machine, $app);
        try {
            // The autoscaler holds it for a moment each minute.
            $lock->block(self::$lockWait);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['scaling' => __(':app is already being scaled. Try again once that’s finished.', ['app' => $app])]);
        }
        try {
            return $this->save($machine->fresh() ?? $machine, $app, $input, $user);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{setting: array<string, mixed>, job: DaemonJob|null}
     *
     * @throws ValidationException
     */
    private function save(Machine $machine, string $app, array $input, User $user): array
    {
        $fail = fn (string $message, string $field = 'scaling') => throw ValidationException::withMessages([$field => $message]);
        $most = self::most($machine);
        $data = Validator::make($input, [
            'mode' => ['required', 'in:'.implode(',', self::MODES)],
            'replicas' => ['required_if:mode,manual', 'nullable', 'integer', 'between:1,'.$most],
            'min' => ['required_if:mode,auto', 'nullable', 'integer', 'between:1,'.$most],
            'max' => ['required_if:mode,auto', 'nullable', 'integer', 'between:1,'.$most, 'gte:min'],
            'cpu_target' => ['required_if:mode,auto', 'nullable', 'integer', 'between:'.self::MIN_TARGET.','.self::MAX_TARGET],
            'memory_target' => ['sometimes', 'nullable', 'integer', 'between:'.self::MIN_MEMORY_TARGET.','.self::MAX_MEMORY_TARGET],
            'rps_target' => ['sometimes', 'nullable', 'integer', 'between:'.self::MIN_RPS_TARGET.','.self::MAX_RPS_TARGET],
            'p95_target_ms' => ['sometimes', 'nullable', 'integer', 'between:'.self::MIN_P95_TARGET_MS.','.self::MAX_P95_TARGET_MS],
            'up_cooldown_secs' => ['sometimes', 'nullable', 'integer', 'between:'.self::MIN_UP_COOLDOWN.','.self::MAX_UP_COOLDOWN],
            'down_cooldown_secs' => ['sometimes', 'nullable', 'integer', 'between:'.self::MIN_DOWN_COOLDOWN.','.self::MAX_DOWN_COOLDOWN],
            'max_step' => ['sometimes', 'nullable', 'integer', 'between:'.self::MIN_STEP.','.self::MAX_STEP],
            'coordinated_rollout' => ['sometimes', 'boolean'],
            'shared_storage' => ['sometimes', 'boolean'],
            'compose_service' => ['sometimes', 'nullable', 'string', 'max:63', 'regex:'.self::COMPOSE_SERVICE_PATTERN],
            'nodes' => ['sometimes', 'nullable', 'array', 'max:'.self::MAX],
            'nodes.*' => ['integer'],
        ], [
            'max.gte' => __('The most copies can’t be fewer than the least.'),
            'replicas.between' => __('Run between 1 and :max copies.', ['max' => $most]),
            'min.between' => __('Run between 1 and :max copies.', ['max' => $most]),
            'max.between' => __('Run between 1 and :max copies.', ['max' => $most]),
            'cpu_target.between' => __('Aim for between :min% and :max% CPU.', ['min' => self::MIN_TARGET, 'max' => self::MAX_TARGET]),
            'memory_target.between' => __('Aim for between :min% and :max% memory.', ['min' => self::MIN_MEMORY_TARGET, 'max' => self::MAX_MEMORY_TARGET]),
            'rps_target.between' => __('Aim for between :min and :max requests per second per copy.', ['min' => self::MIN_RPS_TARGET, 'max' => self::MAX_RPS_TARGET]),
            'p95_target_ms.between' => __('Aim for between :min ms and :max ms p95 latency.', ['min' => self::MIN_P95_TARGET_MS, 'max' => self::MAX_P95_TARGET_MS]),
            'compose_service.regex' => __('Pick a valid Compose service name.'),
        ])->validate();

        $spec = AppDeploys::spec($machine, $app);
        if ($spec === null) {
            $fail(__(':app has no deploy to scale yet.', ['app' => $app]));
        }
        $before = self::setting($machine, $app);
        $sharedStorage = array_key_exists('shared_storage', $data) ? (bool) $data['shared_storage'] : $before['sharedStorage'];
        $composeService = array_key_exists('compose_service', $data)
            ? (is_string($data['compose_service']) && trim($data['compose_service']) !== '' ? trim($data['compose_service']) : null)
            : $before['composeService'];
        $coordinated = array_key_exists('coordinated_rollout', $data) ? (bool) $data['coordinated_rollout'] : $before['coordinatedRollout'];
        if ($sharedStorage && ! $before['sharedStorage'] && ($reason = DaemonJobQueue::featureRefusal($machine, 'shared_storage')) !== null) {
            $fail($reason, 'shared_storage');
        }
        if ($coordinated && ! $before['coordinatedRollout'] && ($reason = DaemonJobQueue::featureRefusal($machine, 'coordinated_rollout')) !== null) {
            $fail($reason, 'coordinated_rollout');
        }
        if ($data['mode'] !== 'off' && ($reason = self::unavailable($machine, $app, $spec, $sharedStorage, $composeService)) !== null) {
            $fail($reason);
        }

        $nodes = $data['mode'] === 'off' ? [] : array_values(array_unique(array_map('intval', (array) ($data['nodes'] ?? self::setting($machine, $app)['nodes']))));
        if ($nodes !== []) {
            $usable = AppNodes::candidates($machine, $app)->keyBy('id');
            if (AppNodes::project($machine, $app) === null) {
                $fail(__('Copies on other machines share a project’s private network. Add :app to a project first.', ['app' => $app]), 'nodes');
            }
            if (! DaemonJobQueue::canRunElsewhere($machine)) {
                $fail(__(':machine’s daemon is too old to share :app’s requests with other machines. It updates itself, or run “sudo serverosd update” on the server.', ['machine' => $machine->name, 'app' => $app]), 'nodes');
            }
            $elasticNodeIds = AppElasticNode::query()
                ->where('machine_id', $machine->id)
                ->where('service', $app)
                ->whereIn('state', AppElasticNode::ACTIVE)
                ->whereNotNull('node_machine_id')
                ->pluck('node_machine_id')
                ->map(fn ($v) => (int) $v)
                ->all();
            foreach ($nodes as $id) {
                $node = $usable->get($id);
                if ($node === null) {
                    if (in_array($id, $elasticNodeIds, true)) {
                        continue;
                    }
                    $fail(__('Pick machines of the app’s project whose private network is up.'), 'nodes');
                }
                match (AppNodes::clash($node, $app, $machine)) {
                    'own' => $fail(__(':machine runs an app of its own called :app, which copies would replace.', ['machine' => $node->name, 'app' => $app]), 'nodes'),
                    'other' => $fail(__(':machine runs copies of another machine’s app called :app, which these would replace.', ['machine' => $node->name, 'app' => $app]), 'nodes'),
                    default => null,
                };
                if (! DaemonJobQueue::canRunElsewhere($node)) {
                    $fail(__(':machine’s daemon is too old to run copies for another machine. It updates itself, or run “sudo serverosd update” on the server.', ['machine' => $node->name]), 'nodes');
                }
                if ($sharedStorage && ($reason = DaemonJobQueue::featureRefusal($node, 'shared_storage')) !== null) {
                    $fail($reason, 'nodes');
                }
            }
        }

        $running = self::total($machine, $app);
        $want = match ($data['mode']) {
            'off' => 1,
            'manual' => (int) $data['replicas'],
            default => max((int) $data['min'], min((int) $data['max'], $running)),
        };
        // While a change is being made, even one that matches what runs now
        // could be undone by it: wait for it.
        if (self::changing($machine, $app)) {
            $fail(__(':app is already being scaled. Try again once that’s finished.', ['app' => $app]));
        }
        $sorted = fn (array $ids) => collect($ids)->sort()->values()->all();
        $moved = $sorted($nodes) !== $sorted(self::setting($machine, $app)['nodes']);
        if ($want !== $running || $moved) {
            if (($busy = AppDeploys::busy($machine, $app)) !== null) {
                $fail($busy->kind === 'rollback'
                    ? __(':app is rolling back. Change its copies once that’s finished.', ['app' => $app])
                    : __(':app is deploying. Change its copies once that’s finished.', ['app' => $app]));
            }
            if (($reason = $this->queue->unavailable($machine, 'scale')) !== null) {
                $fail($reason);
            }
            if ($want > $running) {
                // One app's copies at a time on a machine, so two never size
                // into the same free memory.
                $other = DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'scale')->where('service', '!=', $app)
                    ->whereIn('state', ['queued', 'running'])->where('created_at', '>=', now()->subMinutes(30))->get()
                    ->first(fn (DaemonJob $job) => ! $job->isStale());
                if ($other !== null) {
                    $fail(__(':app is being scaled on :machine. Add copies once that’s finished.', ['app' => $other->service, 'machine' => $machine->name]));
                }
                $fits = $nodes === [] && AppNodes::rows($machine, $app)->isEmpty() ? self::fits($machine, $app, self::containers($machine, $app)) : null;
                if ($fits !== null && $want - $running > $fits) {
                    $per = self::perCopyMb($machine, $app, self::containers($machine, $app));
                    $fail(match ($fits) {
                        0 => __(':machine has memory for no more copies, at about :mb MB each.', ['machine' => $machine->name, 'mb' => $per]),
                        1 => __(':machine has memory for 1 more copy, at about :mb MB each.', ['machine' => $machine->name, 'mb' => $per]),
                        default => __(':machine has memory for :count more copies, at about :mb MB each.', ['machine' => $machine->name, 'count' => $fits, 'mb' => $per]),
                    }, $data['mode'] === 'manual' ? 'replicas' : 'min');
                }
            }
        }

        $old = is_array($machine->app_settings[$app]['scaling'] ?? null) ? $machine->app_settings[$app]['scaling'] : null;
        $memoryTarget = array_key_exists('memory_target', $data) ? ($data['memory_target'] === null ? null : (int) $data['memory_target']) : $before['memoryTarget'];
        $rpsTarget = array_key_exists('rps_target', $data) ? ($data['rps_target'] === null ? null : (int) $data['rps_target']) : $before['rpsTarget'];
        $p95TargetMs = array_key_exists('p95_target_ms', $data) ? ($data['p95_target_ms'] === null ? null : (int) $data['p95_target_ms']) : $before['p95TargetMs'];
        $upCooldownSecs = array_key_exists('up_cooldown_secs', $data) && $data['up_cooldown_secs'] !== null ? (int) $data['up_cooldown_secs'] : $before['upCooldownSecs'];
        $downCooldownSecs = array_key_exists('down_cooldown_secs', $data) && $data['down_cooldown_secs'] !== null ? (int) $data['down_cooldown_secs'] : $before['downCooldownSecs'];
        $maxStep = array_key_exists('max_step', $data) && $data['max_step'] !== null ? (int) $data['max_step'] : $before['maxStep'];
        $coordinatedRollout = array_key_exists('coordinated_rollout', $data) ? (bool) $data['coordinated_rollout'] : $before['coordinatedRollout'];

        $scaling = array_filter([
            'mode' => $data['mode'],
            'replicas' => $data['mode'] === 'manual' ? (int) $data['replicas'] : null,
            'min' => $data['mode'] === 'auto' ? (int) $data['min'] : ($before['mode'] === 'auto' ? $before['min'] : null),
            'max' => $data['mode'] === 'auto' ? (int) $data['max'] : ($before['mode'] === 'auto' ? $before['max'] : null),
            'cpu_target' => $data['mode'] === 'auto' ? (int) $data['cpu_target'] : ($before['mode'] === 'auto' ? $before['cpuTarget'] : null),
            'memory_target' => $data['mode'] === 'auto' ? $memoryTarget : null,
            'rps_target' => $data['mode'] === 'auto' ? $rpsTarget : null,
            'p95_target_ms' => $data['mode'] === 'auto' ? $p95TargetMs : null,
            'up_cooldown_secs' => $upCooldownSecs !== Autoscaler::UP_COOLDOWN ? $upCooldownSecs : null,
            'down_cooldown_secs' => $downCooldownSecs !== Autoscaler::DOWN_COOLDOWN ? $downCooldownSecs : null,
            'max_step' => $maxStep !== self::DEFAULT_STEP ? $maxStep : null,
            'coordinated_rollout' => $coordinatedRollout ? true : null,
            'shared_storage' => $sharedStorage ? true : null,
            'compose_service' => $composeService,
            // The autoscaler sends its jobs as whoever set it: auto-scaling,
            // and starting again copies that stopped.
            'user_id' => $data['mode'] !== 'off' ? $user->id : null,
            'nodes' => $nodes === [] ? null : $nodes,
        ], fn ($v) => $v !== null);
        // Turning scaling off clears the load balancer setting before the
        // row is removed. The load balancer lock is held from that write to
        // the removal, or to the rollback when the scale request is refused,
        // so no sync can hand the row and its billed resources to the
        // default driver in between.
        $lbLock = $data['mode'] === 'off' ? AppLoadBalancing::lock($machine, $app) : null;
        try {
            $lbLock?->block(20);
        } catch (LockTimeoutException) {
            $fail(__('Another load balancer update is already running. Try again in a moment.'));
        }
        try {
            // Written under the machine row's lock, keeping the load balancer
            // and cloud worker settings as they are in the database then: they
            // have their own writers, which may have saved since this was read.
            // $removed is what turning scaling off took away, for the rollback.
            $removed = [];
            self::changeSettings($machine, $app, function (array $settings) use ($scaling, $data, &$removed) {
                if ($data['mode'] === 'off') {
                    $current = is_array($settings['scaling'] ?? null) ? $settings['scaling'] : [];
                    $removed = array_filter(['lb' => $current['lb'] ?? null, 'elastic' => $current['elastic'] ?? null], 'is_array');
                    unset($settings['scaling']);

                    return $settings;
                }
                $current = is_array($settings['scaling'] ?? null) ? $settings['scaling'] : [];
                $settings['scaling'] = array_filter([
                    ...$scaling,
                    'lb' => is_array($current['lb'] ?? null) ? $current['lb'] : null,
                    'elastic' => is_array($current['elastic'] ?? null) ? $current['elastic'] : null,
                ], fn ($v) => $v !== null);

                return $settings;
            });
            // New machines join the project's network.
            if ($moved && ($project = AppNodes::project($machine, $app)) !== null) {
                app(ProjectNetwork::class)->sync($project, $user);
            }

            $job = null;
            if ($want !== $running || $moved) {
                $reason = match ($data['mode']) {
                    'off' => ScalingReason::of('Scaling was turned off, so the app runs as one copy again.'),
                    'manual' => $want === 1 ? ScalingReason::of('Set to 1 copy.') : ScalingReason::of('Set to :count copies.', ['count' => $want]),
                    default => $want === $running
                        ? ScalingReason::of('The machines it runs on changed.')
                        : ($want < $running
                        ? ScalingReason::of('Auto-scaling was set to :min to :max copies, fewer than run now.', ['min' => (int) $data['min'], 'max' => (int) $data['max']])
                        : ScalingReason::of('Auto-scaling was set to :min to :max copies, more than run now.', ['min' => (int) $data['min'], 'max' => (int) $data['max']])),
                };
                try {
                    $job = $this->scale($machine, $app, $running, $want, $user, 'manual', $reason);
                } catch (RuntimeException $e) {
                    // Back to the scaling it had. Load balancer and cloud worker
                    // settings saved since win; those this save took away (turning
                    // scaling off) come back as they were.
                    self::changeSettings($machine, $app, function (array $settings) use ($old, $removed) {
                        $current = is_array($settings['scaling'] ?? null) ? $settings['scaling'] : [];
                        $restored = $old === null ? [] : $old;
                        foreach (['lb', 'elastic'] as $key) {
                            unset($restored[$key]);
                            if (is_array($current[$key] ?? null)) {
                                $restored[$key] = $current[$key];
                            } elseif (isset($removed[$key])) {
                                $restored[$key] = $removed[$key];
                            }
                        }
                        if ($restored === []) {
                            unset($settings['scaling']);
                        } else {
                            $settings['scaling'] = $restored;
                        }

                        return $settings;
                    });
                    $fail($e->getMessage());
                }
            } elseif ($before['mode'] !== $data['mode'] || $data['mode'] === 'auto') {
                self::record($machine, $app, 'manual', $running, $running, match ($data['mode']) {
                    'off' => ScalingReason::of('Scaling was turned off.'),
                    'manual' => $want === 1 ? ScalingReason::of('Set to 1 copy.') : ScalingReason::of('Set to :count copies.', ['count' => $want]),
                    default => ScalingReason::of('Auto-scaling is on: :min to :max copies, aiming for :target% CPU a copy.', ['min' => (int) $data['min'], 'max' => (int) $data['max'], 'target' => (int) $data['cpu_target']]),
                }, user: $user);
            }
            // Only once the save stands: a rejected one keeps its load balancer.
            if ($data['mode'] === 'off') {
                app(AppLoadBalancing::class)->removeHeld($machine, $app, $user);
            }
        } finally {
            $lbLock?->release();
        }

        return ['setting' => self::setting($machine, $app), 'job' => $job];
    }

    /**
     * The Scaling tab's other machines: those copies can run on, what runs
     * on each, and why one can't be picked; also machines with copies, or
     * picked before, that can't be any more, so they can be unpicked.
     *
     * @param  array{nodes: list<int>}  $setting
     * @return array{inProject: bool, nodes: array<int, array<string, mixed>>}
     */
    private static function nodeProps(Machine $machine, string $app, array $setting): array
    {
        $rows = AppNodes::rows($machine, $app)->keyBy('node_machine_id');
        $candidates = AppNodes::candidates($machine, $app);

        return [
            'inProject' => AppNodes::project($machine, $app) !== null,
            'nodes' => $candidates->concat(Machine::query()->where('workspace_id', $machine->workspace_id)
                ->whereIn('id', collect($setting['nodes'])->concat($rows->keys())->diff($candidates->pluck('id')))->orderBy('name')->get())
                ->map(function (Machine $node) use ($rows, $app, $machine, $candidates) {
                    /** @var AppRemote|null $row */
                    $row = $rows->get($node->id);
                    $reason = AppNodes::unusable($machine, $app, $node, $candidates->contains('id', $node->id));

                    return [
                        'id' => $node->id,
                        'name' => $node->name,
                        'usable' => $reason === null,
                        'reason' => $reason,
                        'copies' => $row === null || in_array($row->state, ['failed', 'lost'], true) ? 0 : (int) $row->replicas,
                        'state' => $row?->state,
                        'error' => $row?->error,
                    ];
                })->values()->all(),
        ];
    }

    /**
     * What the app's Scaling tab shows.
     *
     * @return array<string, mixed>
     */
    public static function props(Machine $machine, string $app): array
    {
        $spec = AppDeploys::spec($machine, $app);
        $keys = self::containers($machine, $app);
        $pending = self::pending($machine, $app);
        $setting = self::setting($machine, $app);
        $groups = Autoscaler::groups($machine, $app);
        $now = now()->getTimestamp();
        $total = self::total($machine, $app);
        $traffic = Autoscaler::traffic($machine, $app, $total, $now, $setting['downCooldownSecs']);
        $volumes = is_array($spec['volumes'] ?? null) ? $spec['volumes'] : [];

        return [
            'setting' => [...$setting, 'userId' => null],
            'running' => $total,
            'here' => self::running($machine, $app),
            // Copies on other machines, once a daemon release runs them.
            ...(filled(config('daemon.multi_server_since')) ? self::nodeProps($machine, $app, $setting) : []),
            'loadBalancer' => app(AppLoadBalancing::class)->props($machine, $app),
            'elastic' => app(ElasticNodes::class)->props($machine, $app),
            'changing' => AppNodes::busy($machine, $app),
            'seen' => count($keys),
            'unavailable' => self::unavailable($machine, $app, $spec),
            'hasVolumes' => $volumes !== [],
            'readOnlyVolumes' => $volumes !== [] && self::allVolumesReadOnly($volumes),
            'isCompose' => filled($spec['compose_file'] ?? null),
            'canScaleCompose' => DaemonJobQueue::canScaleCompose($machine),
            'composeServices' => filled($spec['compose_file'] ?? null) ? self::composeServices($machine, $app) : [],
            'pending' => $pending === null ? null : ['id' => $pending->id, 'replicas' => $pending->command['job']['replicas'] ?? null, 'state' => $pending->state],
            'fits' => self::fits($machine, $app, $keys),
            'perCopyMb' => self::perCopyMb($machine, $app, $keys),
            'cpu' => Autoscaler::utilization($machine, $app, $groups, $now - 120),
            'memory' => Autoscaler::memoryUtilization($machine, $app, $groups, $now - 120),
            'rps' => $traffic['rps'],
            'p95' => $traffic['p95'],
            'max' => self::most($machine),
            'events' => AppScalingEvent::query()->with(['job:id,state,error', 'user:id,name'])
                ->where('machine_id', $machine->id)->where('service', $app)
                ->latest('id')->limit(50)->get()
                ->map(fn (AppScalingEvent $e) => [
                    'id' => $e->id,
                    'action' => $e->action,
                    'from' => $e->from_replicas,
                    'to' => $e->to_replicas,
                    'reason' => ScalingReason::stored($e->reason_parts, $e->reason)->translated(),
                    'cpu' => is_numeric($e->metrics['cpu'] ?? null) ? (float) $e->metrics['cpu'] : null,
                    'repeats' => $e->repeats,
                    'jobId' => $e->daemon_job_id,
                    'jobState' => $e->job?->state,
                    'jobError' => is_string($e->job?->error['message'] ?? null) ? $e->job->error['message'] : null,
                    'by' => $e->user?->name,
                    'at' => $e->created_at?->toIso8601String(),
                    'lastAt' => $e->updated_at?->toIso8601String(),
                ])->all(),
            'samplesEvery' => ServiceSample::EVERY_SECONDS,
        ];
    }
}
