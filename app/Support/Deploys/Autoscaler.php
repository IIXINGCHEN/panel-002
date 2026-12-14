<?php

namespace App\Support\Deploys;

use App\Models\AppLoadBalancer;
use App\Models\AppRemote;
use App\Models\AppScalingEvent;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\ServiceSample;
use App\Models\TrafficRollup;
use App\Models\User;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\LoadBalancing\AppLoadBalancing;
use App\Support\Deploys\LoadBalancing\LoadBalancerProviders;
use App\Support\Machines\MachineMoves;
use Carbon\CarbonImmutable;
use RuntimeException;
use Throwable;

/**
 * Keeps apps with auto-scaling on at as many copies as their CPU needs,
 * within their minimum and maximum. Run every minute (apps:autoscale).
 *
 * CPU is measured per copy, as a share of the CPU each copy may use (its
 * limit, or one CPU when it has none), from the usage the daemon reports
 * every 15 seconds. It's careful:
 *
 * - up fast: when the last two minutes average more than a tenth over the
 *   target, to as many copies as would bring it back to the target (at most
 *   double, or four more), a minute after the last change at the earliest;
 * - down slowly: one copy at a time, only when every minute of the last ten
 *   was more than a tenth under the target with one copy fewer, and ten
 *   minutes after the last change at the earliest, so those ten minutes
 *   are all at the copies it runs now;
 * - it holds steady when any copy's usage is missing, while the app is
 *   deploying, rolling back or being scaled, when the machine isn't
 *   reporting, and when the machine hasn't the memory for another copy.
 *
 * Every decision, holds included, goes in the app's scaling log.
 */
final class Autoscaler
{
    public const int UP_WINDOW = 120;

    public const int DOWN_WINDOW = 600;

    public const int UP_COOLDOWN = 60;

    /** A scale down waits this long after any change: the whole window. */
    public const int DOWN_COOLDOWN = self::DOWN_WINDOW;

    /** Usage older than this counts as missing. */
    public const int FRESH = 90;

    public const float TOLERANCE = 0.1;

    /**
     * A copy missing from the machine's list of services this long after
     * the last change was done has stopped, and is started again.
     */
    public const int SETTLE = 120;

    /** Tries at starting stopped copies again in half an hour before it holds. */
    public const int RESTARTS = 3;

    /** Failed scale ups in a row within half an hour before it holds. */
    public const int FAILED_UPS = 3;

    public function __construct(private readonly AppScaling $scaling, private readonly DaemonJobQueue $queue) {}

    /**
     * Each copy's CPU, as a percentage of what it may use, by sample time
     * (rounded to the minute when `$perMinute`), averaged over the copies.
     *
     * Every copy counts in every bucket: one that has no sample in a bucket
     * (each machine reports at most every 15 seconds, so one can miss a
     * bucket) counts at its reading just before, or, before its first one,
     * just after. Otherwise a bucket some copies missed would average only
     * the others, and a busy copy alone in one would skew the whole.
     *
     * @param  list<array{0: Machine, 1: list<string>}>  $groups  each machine's copies
     * @return array<int, float>
     */
    private static function series(Machine $entry, string $app, array $groups, int $since, bool $perMinute): array
    {
        $limit = AppLimits::setting($entry, $app)['cpus'] ?? null;
        /** @var array<string, array<int, list<float>>> $byCopy */
        $byCopy = [];
        $times = [];
        foreach ($groups as [$machine, $keys]) {
            if ($keys === []) {
                continue;
            }
            $cores = max(1, (int) ($machine->facts['cpu_cores'] ?? 1));
            $allowed = $limit !== null && $limit > 0 ? min($limit, $cores) : 1.0;
            $rows = ServiceSample::query()
                ->where('machine_id', $machine->id)
                ->whereIn('service', $keys)
                ->where('ts', '>=', $since)
                ->whereNotNull('cpu')
                ->get(['service', 'ts', 'cpu']);
            foreach ($rows as $row) {
                $at = $perMinute ? intdiv($row->ts, 60) * 60 : intdiv($row->ts, ServiceSample::EVERY_SECONDS) * ServiceSample::EVERY_SECONDS;
                $byCopy[$machine->id.'|'.$row->service][$at][] = ((float) $row->cpu) * $cores / 100 / $allowed * 100;
                $times[$at] = true;
            }
        }
        if ($byCopy === []) {
            return [];
        }
        $times = array_keys($times);
        sort($times);

        $sums = array_fill_keys($times, 0.0);
        foreach ($byCopy as $buckets) {
            ksort($buckets);
            $means = array_map(fn (array $v) => array_sum($v) / count($v), $buckets);
            $last = reset($means);
            foreach ($times as $at) {
                $last = $means[$at] ?? $last;
                $sums[$at] += $last;
            }
        }

        return array_map(fn (float $sum) => $sum / count($byCopy), $sums);
    }

    /**
     * The app's copies on each machine: its own, and others' it runs on.
     *
     * @return list<array{0: Machine, 1: list<string>}>
     */
    public static function groups(Machine $entry, string $app): array
    {
        $groups = [[$entry, AppScaling::containers($entry, $app)]];
        foreach (AppNodes::rows($entry, $app) as $row) {
            if ($row->replicas > 0 && ! in_array($row->state, ['failed', 'lost'], true)) {
                $groups[] = [$row->node, AppScaling::containers($row->node, $app)];
            }
        }

        return $groups;
    }

    /**
     * Average CPU a copy used since `$since`, as a percentage of what it
     * may use. Null without any usage.
     *
     * @param  list<array{0: Machine, 1: list<string>}>  $groups
     */
    public static function utilization(Machine $entry, string $app, array $groups, int $since): ?float
    {
        $series = self::series($entry, $app, $groups, $since, false);

        return $series === [] ? null : round(array_sum($series) / count($series), 1);
    }

    /**
     * The busiest minute since `$since`.
     *
     * @param  list<array{0: Machine, 1: list<string>}>  $groups
     */
    public static function peak(Machine $entry, string $app, array $groups, int $since): ?float
    {
        $series = self::series($entry, $app, $groups, $since, true);

        return $series === [] ? null : round(max($series), 1);
    }

    /**
     * Each copy's memory usage as a percentage of its memory limit (or the
     * machine's total memory when no per-copy limit is set), averaged across
     * copies in each bucket.
     *
     * @param  list<array{0: Machine, 1: list<string>}>  $groups
     * @return array<int, float>
     */
    private static function memorySeries(Machine $entry, string $app, array $groups, int $since, bool $perMinute): array
    {
        $limitMb = AppLimits::setting($entry, $app)['memoryMb'] ?? null;
        /** @var array<string, array<int, list<float>>> $byCopy */
        $byCopy = [];
        $times = [];
        foreach ($groups as [$machine, $keys]) {
            if ($keys === []) {
                continue;
            }
            $machineMb = max(1, intdiv((int) ($machine->facts['memory_bytes'] ?? 0), 1048576));
            $allowedMb = $limitMb !== null && $limitMb > 0 ? min($limitMb, $machineMb) : $machineMb;
            $rows = ServiceSample::query()
                ->where('machine_id', $machine->id)
                ->whereIn('service', $keys)
                ->where('ts', '>=', $since)
                ->whereNotNull('mem_used')
                ->get(['service', 'ts', 'mem_used']);
            foreach ($rows as $row) {
                $at = $perMinute ? intdiv($row->ts, 60) * 60 : intdiv($row->ts, ServiceSample::EVERY_SECONDS) * ServiceSample::EVERY_SECONDS;
                $usedMb = ((float) $row->mem_used) / 1048576;
                $byCopy[$machine->id.'|'.$row->service][$at][] = $usedMb / $allowedMb * 100;
                $times[$at] = true;
            }
        }
        if ($byCopy === []) {
            return [];
        }
        $times = array_keys($times);
        sort($times);

        $sums = array_fill_keys($times, 0.0);
        foreach ($byCopy as $buckets) {
            ksort($buckets);
            $means = array_map(fn (array $v) => array_sum($v) / count($v), $buckets);
            $last = reset($means);
            foreach ($times as $at) {
                $last = $means[$at] ?? $last;
                $sums[$at] += $last;
            }
        }

        return array_map(fn (float $sum) => $sum / count($byCopy), $sums);
    }

    /**
     * Average memory % a copy used since `$since`. Null without memory samples.
     *
     * @param  list<array{0: Machine, 1: list<string>}>  $groups
     */
    public static function memoryUtilization(Machine $entry, string $app, array $groups, int $since): ?float
    {
        $series = self::memorySeries($entry, $app, $groups, $since, false);

        return $series === [] ? null : round(array_sum($series) / count($series), 1);
    }

    /**
     * Peak per-minute memory % a copy used since `$since`.
     *
     * @param  list<array{0: Machine, 1: list<string>}>  $groups
     */
    public static function memoryPeak(Machine $entry, string $app, array $groups, int $since): ?float
    {
        $series = self::memorySeries($entry, $app, $groups, $since, true);

        return $series === [] ? null : round(max($series), 1);
    }

    /**
     * Traffic metrics for an app across its entry machine and any synced edge
     * proxies, from per-minute TrafficRollup buckets: requests/sec per copy
     * and request-weighted p95 latency (ms) over the up and down windows.
     *
     * @return array{rps: float|null, rpsPeak: float|null, p95: float|null, p95Peak: float|null, minutes: int}
     */
    public static function traffic(Machine $entry, string $app, int $copies, int $now, int $downWindow = self::DOWN_WINDOW, ?int $changedAt = null): array
    {
        $copies = max(1, $copies);
        // Every proxy the app's requests come in through: its own machine's,
        // edge proxies', and, when a load balancer sends to each machine with
        // copies (Cloudflare, cloud provider, external), those machines'.
        // Each request passes one of them only, so none counts twice.
        $machineIds = [$entry->id];
        $lb = AppLoadBalancer::query()->where('machine_id', $entry->id)->where('service', $app)->first();
        foreach ((array) ($lb?->config['synced_edge_nodes'] ?? []) as $edgeId) {
            if (is_int($edgeId)) {
                $machineIds[] = $edgeId;
            }
        }
        $driver = app(LoadBalancerProviders::class)->get(AppLoadBalancing::setting($entry, $app)['driver']);
        if ($driver?->needsMultiEntry() ?? false) {
            foreach (AppNodes::rows($entry, $app) as $row) {
                $machineIds[] = (int) $row->node_machine_id;
            }
        }
        $machineIds = array_values(array_unique($machineIds));
        $downSince = max($now - $downWindow, $changedAt ?? 0);
        $upSince = max($now - self::UP_WINDOW, $changedAt ?? 0);

        $rows = TrafficRollup::query()
            ->whereIn('machine_id', $machineIds)
            ->where('site', TrafficRollup::siteOf($app))
            ->where('seconds', TrafficRollup::MINUTE)
            ->where('bucket', '>=', intdiv($downSince, 60) * 60)
            ->get(['bucket', 'requests', 'p95_ms']);

        if ($rows->isEmpty()) {
            return ['rps' => null, 'rpsPeak' => null, 'p95' => null, 'p95Peak' => null, 'minutes' => 0];
        }

        /** @var array<int, array{requests: int, p95Sum: float, p95Weight: int}> $byMinute */
        $byMinute = [];
        foreach ($rows as $row) {
            $bucket = (int) $row->bucket;
            $byMinute[$bucket] ??= ['requests' => 0, 'p95Sum' => 0.0, 'p95Weight' => 0];
            $byMinute[$bucket]['requests'] += (int) $row->requests;
            if ($row->p95_ms !== null) {
                $w = max(1, (int) $row->requests);
                $byMinute[$bucket]['p95Sum'] += (float) $row->p95_ms * $w;
                $byMinute[$bucket]['p95Weight'] += $w;
            }
        }

        $upCutoff = intdiv($upSince, 60) * 60;
        $upRps = [];
        $upP95Sum = 0.0;
        $upP95Weight = 0;
        $allRps = [];
        $allP95 = [];

        foreach ($byMinute as $bucket => $m) {
            $rps = $m['requests'] / 60 / $copies;
            $allRps[] = $rps;
            $p95 = $m['p95Weight'] > 0 ? $m['p95Sum'] / $m['p95Weight'] : null;
            if ($p95 !== null) {
                $allP95[] = $p95;
            }
            if ($bucket >= $upCutoff) {
                $upRps[] = $rps;
                $upP95Sum += $m['p95Sum'];
                $upP95Weight += $m['p95Weight'];
            }
        }

        return [
            'rps' => $upRps === [] ? null : round(array_sum($upRps) / count($upRps), 1),
            'rpsPeak' => $allRps === [] ? null : round(max($allRps), 1),
            'p95' => $upP95Weight > 0 ? round($upP95Sum / $upP95Weight, 1) : null,
            'p95Peak' => $allP95 === [] ? null : round(max($allP95), 1),
            'minutes' => count($byMinute),
        ];
    }

    /**
     * What to do with one app now.
     *
     * @return array{action: string, from: int, to: int, reason: ScalingReason, metrics: array<string, mixed>|null}|null null when auto-scaling is off
     */
    public function decide(Machine $machine, string $app, ?int $now = null): ?array
    {
        // Deciding changes nothing: the copies elsewhere are read once.
        return AppNodes::remembering(fn () => $this->decideNow($machine, $app, $now ?? now()->getTimestamp()));
    }

    /** @return array{action: string, from: int, to: int, reason: ScalingReason, metrics: array<string, mixed>|null}|null */
    private function decideNow(Machine $machine, string $app, int $now): ?array
    {
        $setting = AppScaling::setting($machine, $app);
        if ($setting['mode'] === 'manual') {
            return $this->repair($machine, $app);
        }
        if ($setting['mode'] !== 'auto') {
            return null;
        }
        $from = AppScaling::total($machine, $app);
        $hold = fn (ScalingReason $reason, ?array $metrics = null) => ['action' => 'hold', 'from' => $from, 'to' => $from, 'reason' => $reason, 'metrics' => $metrics];

        if (($reason = AppScaling::unavailableReason($machine, $app, AppDeploys::spec($machine, $app))) !== null) {
            return ['action' => 'refused', 'from' => $from, 'to' => $from, 'reason' => $reason, 'metrics' => null];
        }
        // A move starts and stops it on its machines until it's over.
        if (MachineMoves::scalingRefusal($machine, $app) !== null) {
            return $hold(ScalingReason::of('Holding steady: a move is taking the app to another machine.'));
        }
        // Stopped by hand: it stays stopped, below its minimum too.
        if (AppScaling::stoppedByHand($machine, $app)) {
            return $hold(ScalingReason::of('Holding steady: the app was stopped. Start it again to scale it.'));
        }
        if (! $machine->isReporting()) {
            return $hold(ScalingReason::of('Holding steady: :machine isn’t reporting.', ['machine' => $machine->name]));
        }
        if (($reason = $this->queue->unavailable($machine, 'scale')) !== null) {
            return $hold(ScalingReason::of('Holding steady: :reason', ['reason' => rtrim($reason, '.').'.']));
        }
        if (($busy = AppDeploys::busy($machine, $app)) !== null) {
            return $hold($busy->kind === 'rollback' ? ScalingReason::of('Holding steady: the app is rolling back.') : ScalingReason::of('Holding steady: the app is deploying.'));
        }
        if (AppScaling::changing($machine, $app)) {
            return $hold(ScalingReason::of('Holding steady: the last change is still being made.'));
        }

        [$last, $changedAt] = self::lastChange($machine, $app);
        $since = $changedAt === null ? PHP_INT_MAX : $now - $changedAt;
        // Over its maximum goes down whatever memory said: fewer copies need none.
        if ($from > $setting['max']) {
            return ['action' => 'down', 'from' => $from, 'to' => $setting['max'], 'reason' => ScalingReason::of('Above the maximum of :max.', ['max' => $setting['max']]), 'metrics' => null];
        }
        if ($last?->job !== null && $last->job->state !== 'succeeded' && ($last->job->error['phase'] ?? null) === 'memory'
            && $now - ($last->job->finished_at ?? $last->created_at)->getTimestamp() < 600) {
            return $hold(ScalingReason::of('Holding steady: :machine said it hasn’t the memory for another copy.', ['machine' => $machine->name]));
        }

        $keys = AppScaling::containers($machine, $app);
        $groups = self::groups($machine, $app);
        if ($from < $setting['min']) {
            return $this->up($machine, $app, $from, $setting['min'], $keys, ScalingReason::of('Below the minimum of :min.', ['min' => $setting['min']]), null);
        }

        // Copies here that stopped are started again here, and copies elsewhere there.
        if (($stopped = self::stopped($machine, AppScaling::running($machine, $app), $keys, $changedAt)) !== null) {
            return self::restart($machine, $app, $from, $stopped);
        }
        // A machine back from being lost gets copies only as far as CPU needs them.
        $cpuWanted = self::cpuWanted($machine, $app, $setting, $groups, $from, $now, $changedAt);
        if (($repair = $this->nodeRepair($machine, $app, $setting, $cpuWanted)) !== null) {
            return $repair;
        }
        $seen = array_sum(array_map(fn (array $group) => count($group[1]), $groups));
        if ($seen < $from) {
            return $hold($from === 1
                ? ScalingReason::of('Holding steady: usage is missing for 1 of 1 copy.')
                : ScalingReason::of('Holding steady: usage is missing for :missing of :count copies.', ['missing' => $from - $seen, 'count' => $from]));
        }
        $fresh = 0;
        foreach ($groups as [$host, $hostKeys]) {
            $fresh += $hostKeys === [] ? 0 : ServiceSample::query()->where('machine_id', $host->id)->whereIn('service', $hostKeys)
                ->where('ts', '>=', $now - self::FRESH)->distinct()->count('service');
        }
        if ($fresh < $seen) {
            $missing = $seen - $fresh;

            return $hold($seen === 1
                ? ScalingReason::of('Holding steady: no recent usage from 1 of 1 copy.')
                : ScalingReason::of('Holding steady: no recent usage from :missing of :count copies.', ['missing' => $missing, 'count' => $seen]));
        }

        $target = $setting['cpuTarget'];
        $upCooldown = $setting['upCooldownSecs'];
        $downWindow = $setting['downCooldownSecs'];
        $maxStep = $setting['maxStep'];

        $cpu = self::utilization($machine, $app, $groups, max($now - self::UP_WINDOW, $changedAt ?? 0));
        $peak = self::peak($machine, $app, $groups, max($now - $downWindow, $changedAt ?? 0));
        if ($cpu === null || $peak === null) {
            return $hold(ScalingReason::of('Holding steady: no usage reported yet.'));
        }

        $memTarget = $setting['memoryTarget'];
        $mem = $memTarget !== null ? self::memoryUtilization($machine, $app, $groups, max($now - self::UP_WINDOW, $changedAt ?? 0)) : null;
        $memPeak = $memTarget !== null ? self::memoryPeak($machine, $app, $groups, max($now - $downWindow, $changedAt ?? 0)) : null;

        $rpsTarget = $setting['rpsTarget'];
        $p95Target = $setting['p95TargetMs'];
        $traffic = ($rpsTarget !== null || $p95Target !== null)
            ? self::traffic($machine, $app, $from, $now, $downWindow, $changedAt)
            : ['rps' => null, 'rpsPeak' => null, 'p95' => null, 'p95Peak' => null, 'minutes' => 0];

        $metrics = array_filter([
            'cpu' => $cpu,
            'peak' => $peak,
            'target' => $target,
            'copies' => $from,
            'memory' => $mem,
            'memoryPeak' => $memPeak,
            'memoryTarget' => $memTarget,
            'rps' => $traffic['rps'],
            'rpsPeak' => $traffic['rpsPeak'],
            'rpsTarget' => $rpsTarget,
            'p95' => $traffic['p95'],
            'p95Peak' => $traffic['p95Peak'],
            'p95Target' => $p95Target,
        ], fn ($v) => $v !== null);

        // Evaluate all enabled scale-up triggers (OR: scale up on whichever is hottest).
        $hotWanted = null;
        $hotReason = null;
        $hotCooldownReason = null;
        $hotMaxReason = null;

        if ($cpu > $target * (1 + self::TOLERANCE)) {
            $hotWanted = (int) ceil($from * $cpu / $target);
            $hotReason = ScalingReason::of('CPU averaged :cpu% a copy over 2 minutes, over the :target% target.', ['cpu' => $cpu, 'target' => $target]);
            $hotCooldownReason = ScalingReason::of('CPU is :cpu% a copy, over the :target% target, but the last change was under :secs seconds ago.', ['cpu' => $cpu, 'target' => $target, 'secs' => $upCooldown]);
            if ($upCooldown === self::UP_COOLDOWN) {
                $hotCooldownReason = ScalingReason::of('CPU is :cpu% a copy, over the :target% target, but the last change was under a minute ago.', ['cpu' => $cpu, 'target' => $target]);
            }
            $hotMaxReason = ScalingReason::of('CPU is :cpu% a copy, over the :target% target, but it’s at its maximum of :max.', ['cpu' => $cpu, 'target' => $target, 'max' => $setting['max']]);
        }
        if ($memTarget !== null && $mem !== null && $mem > $memTarget * (1 + self::TOLERANCE)) {
            // Memory per copy is largely baseline, so step up by one copy rather than ratcheting proportionally.
            $memWanted = $from + 1;
            if ($hotWanted === null || $memWanted > $hotWanted) {
                $hotWanted = $memWanted;
                $hotReason = ScalingReason::of('Memory averaged :mem% a copy over 2 minutes, over the :target% target.', ['mem' => $mem, 'target' => $memTarget]);
                $hotCooldownReason = ScalingReason::of('Memory is :mem% a copy, over the :target% target, but the last change was too recent.', ['mem' => $mem, 'target' => $memTarget]);
                $hotMaxReason = ScalingReason::of('Memory is :mem% a copy, over the :target% target, but it’s at its maximum of :max.', ['mem' => $mem, 'target' => $memTarget, 'max' => $setting['max']]);
            }
        }
        if ($rpsTarget !== null && $traffic['rps'] !== null && $traffic['rps'] > $rpsTarget * (1 + self::TOLERANCE)) {
            $rpsWanted = (int) ceil($from * $traffic['rps'] / $rpsTarget);
            if ($hotWanted === null || $rpsWanted > $hotWanted) {
                $hotWanted = $rpsWanted;
                $hotReason = ScalingReason::of('Traffic averaged :rps req/s a copy over 2 minutes, over the :target req/s target.', ['rps' => $traffic['rps'], 'target' => $rpsTarget]);
                $hotCooldownReason = ScalingReason::of('Traffic is :rps req/s a copy, over the :target req/s target, but the last change was too recent.', ['rps' => $traffic['rps'], 'target' => $rpsTarget]);
                $hotMaxReason = ScalingReason::of('Traffic is :rps req/s a copy, over the :target req/s target, but it’s at its maximum of :max.', ['rps' => $traffic['rps'], 'target' => $rpsTarget, 'max' => $setting['max']]);
            }
        }
        if ($p95Target !== null && $traffic['p95'] !== null && $traffic['p95'] > $p95Target * (1 + self::TOLERANCE)) {
            $p95Wanted = (int) ceil($from * $traffic['p95'] / $p95Target);
            if ($hotWanted === null || $p95Wanted > $hotWanted) {
                $hotWanted = $p95Wanted;
                $hotReason = ScalingReason::of('p95 response time averaged :p95 ms over 2 minutes, over the :target ms target.', ['p95' => $traffic['p95'], 'target' => $p95Target]);
                $hotCooldownReason = ScalingReason::of('p95 response time is :p95 ms, over the :target ms target, but the last change was too recent.', ['p95' => $traffic['p95'], 'target' => $p95Target]);
                $hotMaxReason = ScalingReason::of('p95 response time is :p95 ms, over the :target ms target, but it’s at its maximum of :max.', ['p95' => $traffic['p95'], 'target' => $p95Target, 'max' => $setting['max']]);
            }
        }

        if ($hotWanted !== null && $hotReason !== null && $from < $setting['max']) {
            if ($since < $upCooldown) {
                return $hold($hotCooldownReason ?? $hotReason, $metrics);
            }
            $to = min($setting['max'], max($from + 1, min($hotWanted, $from * 2, $from + $maxStep)));

            return $this->up($machine, $app, $from, $to, $keys, $hotReason, $metrics);
        }

        // Scale down by one only when above the floor and EVERY enabled trigger stays safely below target
        // with one fewer copy across the entire down window.
        $canScaleDown = $from > $setting['min'] && $from > 1;
        $cpuCool = $canScaleDown && $peak * $from / ($from - 1) < $target * (1 - self::TOLERANCE);
        // Memory per copy is baseline-dominated, so compare peak directly to target without multiplying by from/(from-1).
        $memCool = $canScaleDown && ($memTarget === null || ($memPeak !== null && $memPeak < $memTarget * (1 - self::TOLERANCE)));
        $rpsCool = $canScaleDown && ($rpsTarget === null || ($traffic['rpsPeak'] !== null && $rpsTarget * (1 - self::TOLERANCE) > $traffic['rpsPeak'] * $from / ($from - 1)));
        $p95Cool = $canScaleDown && ($p95Target === null || ($traffic['p95Peak'] !== null && $traffic['p95Peak'] < $p95Target * (1 - self::TOLERANCE)));

        if ($cpuCool && $memCool && $rpsCool && $p95Cool) {
            if ($since < $downWindow) {
                return $hold(ScalingReason::of('CPU peaked at :peak% a copy, so one fewer would do, but the last change was under :minutes minutes ago.', ['peak' => $peak, 'minutes' => intdiv($downWindow, 60)]), $metrics);
            }
            // Every copy has to have reported in nearly every one of the down-window
            // minutes: a gap would hide a busy minute.
            $minutes = collect();
            foreach ($groups as [$host, $hostKeys]) {
                $minutes = $minutes->concat($hostKeys === [] ? [] : ServiceSample::query()->where('machine_id', $host->id)->whereIn('service', $hostKeys)
                    ->where('ts', '>', $now - $downWindow)->whereNotNull('cpu')->get(['service', 'ts'])
                    ->groupBy('service')->map(fn ($rows) => $rows->map(fn (ServiceSample $s) => intdiv($now - $s->ts, 60))->unique()->count())->values());
            }
            $wanted = max(1, intdiv($downWindow, 60) - 1);
            if ($minutes->count() < $seen || $minutes->min() < $wanted) {
                return $hold(ScalingReason::of('Holding steady: usage doesn’t cover the last :minutes minutes yet, so it can’t tell one fewer copy would do.', ['minutes' => intdiv($downWindow, 60)]), $metrics);
            }

            return ['action' => 'down', 'from' => $from, 'to' => $from - 1, 'reason' => ScalingReason::of('CPU peaked at :peak% a copy over :minutes minutes: one fewer stays under the :target% target.', ['peak' => $peak, 'minutes' => intdiv($downWindow, 60), 'target' => $target]), 'metrics' => $metrics];
        }

        return $hold(match (true) {
            $hotMaxReason !== null => $hotMaxReason,
            $from <= $setting['min'] && $peak < $target => ScalingReason::of('CPU is :cpu% a copy, and it’s at its minimum of :min.', ['cpu' => $cpu, 'min' => $setting['min']]),
            default => ScalingReason::of('CPU is :cpu% a copy, near the :target% target.', ['cpu' => $cpu, 'target' => $target]),
        }, $metrics);
    }

    /**
     * The last change to the app's copies (a scale, or a deploy or rollback,
     * which starts new copies), and when it was done. Cooldowns and usage
     * count from then, so usage from before it never decides anything.
     *
     * @return array{0: AppScalingEvent|null, 1: int|null}
     */
    private static function lastChange(Machine $machine, string $app): array
    {
        $last = AppScalingEvent::query()->with('job')->where('machine_id', $machine->id)->where('service', $app)
            ->whereIn('action', AppScalingEvent::CHANGES)->whereColumn('from_replicas', '!=', 'to_replicas')->latest('id')->first();
        $changedAt = $last === null ? null : ($last->job !== null && $last->job->finished_at !== null ? $last->job->finished_at : $last->created_at)?->getTimestamp();
        // Copies elsewhere move to a new version after it: those count too.
        $machines = [$machine->id, ...AppNodes::rows($machine, $app)->pluck('node_machine_id')->all()];
        $deployedAt = DaemonJob::query()->whereIn('machine_id', $machines)->where('service', $app)->whereIn('kind', DaemonJob::LONG_KINDS)
            ->where('state', 'succeeded')->max('finished_at');
        if ($deployedAt !== null) {
            $changedAt = max($changedAt ?? 0, CarbonImmutable::parse($deployedAt)->getTimestamp());
        }

        return [$last, $changedAt];
    }

    /**
     * How many of the app's copies stopped (they crashed, or Docker or the
     * machine restarted without them): missing from a list of services the
     * machine sent well after the last change was done. Null when none did,
     * or the list is too early to tell.
     *
     * @param  list<string>  $keys
     */
    private static function stopped(Machine $machine, int $from, array $keys, ?int $changedAt): ?int
    {
        $scanned = $machine->inventory_scanned_at?->getTimestamp();
        if (count($keys) >= $from || $scanned === null || $scanned - ($changedAt ?? 0) < self::SETTLE
            || ($machine->inventory['complete'] ?? false) !== true) {
            return null;
        }

        return $from - count($keys);
    }

    /**
     * Starts copies that stopped again, unless they keep stopping: after
     * RESTARTS tries in half an hour it holds, so a copy that crashes on
     * start isn't started over and over.
     *
     * @return array{action: string, from: int, to: int, reason: ScalingReason, metrics: array<string, mixed>|null}
     */
    private static function restart(Machine $machine, string $app, int $from, int $stopped): array
    {
        $tries = self::restarts($machine, $app, null);
        if ($tries >= self::RESTARTS) {
            return ['action' => 'hold', 'from' => $from, 'to' => $from, 'metrics' => null,
                'reason' => ScalingReason::of('Holding steady: copies stopped again after being started :count times in 30 minutes. Check the app’s logs.', ['count' => $tries])];
        }

        return ['action' => 'up', 'from' => $from - $stopped, 'to' => $from, 'metrics' => ['restart' => true],
            'reason' => $stopped === 1
                ? ScalingReason::of('1 of the app’s copies stopped: starting one again.')
                : ScalingReason::of(':stopped of the app’s :count copies stopped: starting them again.', ['stopped' => $stopped, 'count' => $from])];
    }

    /**
     * Starts of stopped copies in the last half hour: on the app's own
     * machine (`$node` null), or on `$node`, where a scale up that put
     * copies on it after they failed there counts too.
     */
    private static function restarts(Machine $machine, string $app, ?int $node): int
    {
        return AppScalingEvent::query()->where('machine_id', $machine->id)->where('service', $app)->where('action', 'up')
            ->where('created_at', '>=', now()->subMinutes(30))->get(['metrics'])
            ->filter(fn (AppScalingEvent $e) => (($e->metrics['restart'] ?? false) === true && ($e->metrics['node'] ?? null) === $node)
                || ($node !== null && in_array($node, (array) ($e->metrics['retried'] ?? []), true)))->count();
    }

    /**
     * Whether copies that failed on another machine aren't to be started
     * there yet: a minute after they failed, then 2, then 4, and not at all
     * after RESTARTS starts in half an hour. Every start the autoscaler
     * makes there keeps to it.
     */
    public static function waiting(Machine $entry, string $app, AppRemote $row): bool
    {
        if ($row->state !== 'failed') {
            return false;
        }
        $tries = self::restarts($entry, $app, $row->node_machine_id);

        return $tries >= self::RESTARTS || now()->getTimestamp() - ($row->failed_at?->getTimestamp() ?? 0) < 60 * 2 ** $tries;
    }

    /**
     * For an app scaled by hand: copies that stopped are started again, the
     * same way, here and on other machines. Null when nothing needs doing;
     * it logs no holds.
     *
     * @return array{action: string, from: int, to: int, reason: ScalingReason, metrics: array<string, mixed>|null}|null
     */
    private function repair(Machine $machine, string $app): ?array
    {
        // Never back over a limit lowered since.
        $from = min(AppScaling::running($machine, $app), AppScaling::most($machine));
        if (($from < 2 && AppNodes::rows($machine, $app)->isEmpty()) || AppScaling::stoppedByHand($machine, $app) || MachineMoves::scalingRefusal($machine, $app) !== null || AppScaling::changing($machine, $app) || ! $machine->isReporting() || AppScaling::unavailable($machine, $app, AppDeploys::spec($machine, $app)) !== null
            || $this->queue->unavailable($machine, 'scale') !== null || AppDeploys::busy($machine, $app) !== null || AppScaling::pending($machine, $app) !== null) {
            return null;
        }
        if ($from >= 2) {
            [, $changedAt] = self::lastChange($machine, $app);
            $stopped = self::stopped($machine, $from, AppScaling::containers($machine, $app), $changedAt);
            if ($stopped !== null) {
                return self::restart($machine, $app, AppScaling::total($machine, $app), $stopped);
            }
        }

        $setting = AppScaling::setting($machine, $app);

        return $this->nodeRepair($machine, $app, $setting, $setting['replicas']);
    }

    /**
     * How many copies the app's CPU over the last two minutes asks for,
     * within its minimum and maximum: as many as run when there's no usage.
     *
     * @param  array<string, mixed>  $setting
     * @param  list<array{0: Machine, 1: list<string>}>  $groups
     */
    private static function cpuWanted(Machine $machine, string $app, array $setting, array $groups, int $from, int $now, ?int $changedAt): int
    {
        $cpu = self::utilization($machine, $app, $groups, max($now - self::UP_WINDOW, $changedAt ?? 0));
        $wanted = $cpu === null ? $from : (int) ceil($from * $cpu / $setting['cpuTarget']);

        return max($setting['min'], min($setting['max'], $wanted));
    }

    /**
     * Copies on other machines that should run and don't, up to `$wanted`
     * copies in all (its number by hand, or what its CPU needs on auto).
     *
     * - A machine marked lost that reports again gets its copies back, as
     *   many as the app is short of. When it isn't short, the copies still
     *   running there are stopped instead.
     * - Copies that failed on a machine still picked are started again,
     *   a minute after they failed, then 2, then 4.
     * - Copies that stopped on a machine that kept reporting (missing from
     *   a list of services it sent SETTLE after their last change) are
     *   started again there.
     *
     * Each machine RESTARTS times in half an hour at most, then it holds.
     *
     * @param  array<string, mixed>  $setting
     * @return array{action: string, from: int, to: int, reason: ScalingReason, metrics: array<string, mixed>|null}|null
     */
    private function nodeRepair(Machine $entry, string $app, array $setting, int $wanted): ?array
    {
        $rows = AppNodes::rows($entry, $app);
        if ($rows->isEmpty() || ! filled(config('daemon.multi_server_since'))) {
            return null;
        }
        $total = AppScaling::total($entry, $app);
        $wanted = min($wanted, AppScaling::most($entry));
        foreach ($rows as $row) {
            $node = $row->node;
            if (! in_array($node->id, $setting['nodes'], true) || $node->workspace_id !== $entry->workspace_id || ! $node->isReporting() || ! DaemonJobQueue::canRunElsewhere($node)) {
                continue;
            }
            if (in_array($row->state, ['lost', 'failed'], true)) {
                // Out of the proxy first, and only up to what the app wants.
                if ($row->proxy_owed || $row->job_id !== null) {
                    continue;
                }
                $count = min($row->state === 'lost' ? (int) $row->replicas : (int) $row->target, $wanted - $total);
                if ($count < 1 && $row->state === 'lost' && $this->queue->unavailable($node, 'scale') === null) {
                    return ['action' => 'down', 'from' => $total, 'to' => $total, 'metrics' => ['retire' => true, 'node' => $node->id],
                        'reason' => ScalingReason::of(':machine is reporting again, but :app has the copies it needs: its copies there are stopped.', ['machine' => $node->name, 'app' => $app])];
                }
                if ($count < 1 || $this->queue->unavailable($node, 'deploy') !== null) {
                    continue;
                }
                if ($row->state === 'lost') {
                    return $this->restartOn($entry, $app, $node, $total, $total + $count, $count,
                        ScalingReason::of(':machine is reporting again: starting its copies there again.', ['machine' => $node->name]));
                }
                $tries = self::restarts($entry, $app, $node->id);
                if ($tries < self::RESTARTS && now()->getTimestamp() - ($row->failed_at?->getTimestamp() ?? 0) < 60 * 2 ** $tries) {
                    continue;
                }

                return $this->restartOn($entry, $app, $node, $total, $total + $count, $count,
                    ScalingReason::of('Copies on :machine failed: starting them there again.', ['machine' => $node->name]),
                    ScalingReason::of('Holding steady: copies on :machine failed again after being started :count times in 30 minutes. Check the failed jobs and the app’s logs there.', ['machine' => $node->name, 'count' => $tries]));
            }
            if ($row->state !== 'serving' || $row->replicas < 1 || $this->queue->unavailable($node, 'scale') !== null) {
                continue;
            }
            $stopped = self::stoppedThere($row);
            if ($stopped !== null) {
                return $this->restartOn($entry, $app, $node, $total - $stopped, $total, (int) $row->replicas, $stopped === 1
                    ? ScalingReason::of('1 of the app’s copies on :machine stopped: starting it again.', ['machine' => $node->name])
                    : ScalingReason::of(':stopped of the app’s :count copies on :machine stopped: starting them again.', ['stopped' => $stopped, 'count' => $row->replicas, 'machine' => $node->name]));
            }
        }

        return null;
    }

    /**
     * How many of a machine's copies stopped while it kept reporting.
     * Null when none did, or its list is too early to tell.
     */
    private static function stoppedThere(AppRemote $row): ?int
    {
        $node = $row->node;
        $scanned = $node->inventory_scanned_at?->getTimestamp();
        if ($scanned === null || ($node->inventory['complete'] ?? false) !== true) {
            return null;
        }
        $done = DaemonJob::query()->where('machine_id', $node->id)->where('service', $row->service)->where('state', 'succeeded')->max('finished_at');
        $changedAt = max($row->updated_at?->getTimestamp() ?? 0, $done === null ? 0 : CarbonImmutable::parse($done)->getTimestamp());
        if ($scanned - $changedAt < self::SETTLE) {
            return null;
        }
        $running = count(AppScaling::containers($node, $row->service));

        return $running < $row->replicas ? (int) $row->replicas - $running : null;
    }

    /**
     * Starts copies on another machine again, unless it did RESTARTS times
     * in half an hour already.
     *
     * @return array{action: string, from: int, to: int, reason: ScalingReason, metrics: array<string, mixed>|null}
     */
    private function restartOn(Machine $entry, string $app, Machine $node, int $from, int $to, int $copies, ScalingReason $reason, ?ScalingReason $held = null): array
    {
        $tries = self::restarts($entry, $app, $node->id);
        if ($tries >= self::RESTARTS) {
            return ['action' => 'hold', 'from' => $from, 'to' => $from, 'metrics' => null,
                'reason' => $held ?? ScalingReason::of('Holding steady: copies on :machine stopped again after being started :count times in 30 minutes. Check the app’s logs there.', ['machine' => $node->name, 'count' => $tries])];
        }

        return ['action' => 'up', 'from' => $from, 'to' => $to, 'metrics' => ['restart' => true, 'node' => $node->id, 'copies' => $copies], 'reason' => $reason];
    }

    /**
     * Why it shouldn't try another scale up yet: the last ones failed. It
     * waits 2 minutes after one failure and 4 after two, and after
     * FAILED_UPS in a row within half an hour it holds until they age out.
     */
    private static function failingUps(Machine $machine, string $app, int $now): ?ScalingReason
    {
        $failed = 0;
        $lastAt = null;
        // A deploy or rollback since, or the settings saved again, starts
        // the count over: what failed may be fixed.
        $saved = AppScalingEvent::query()->where('machine_id', $machine->id)->where('service', $app)->where('action', 'manual')->max('id');
        $deployed = DaemonJob::query()->where('machine_id', $machine->id)->where('service', $app)->whereIn('kind', DaemonJob::LONG_KINDS)
            ->where('state', 'succeeded')->max('finished_at');
        $since = max(now()->subMinutes(30), $deployed === null ? now()->subMinutes(30) : CarbonImmutable::parse($deployed));
        $ups = AppScalingEvent::query()->with('job:id,state,finished_at')->where('machine_id', $machine->id)->where('service', $app)
            ->where('action', 'up')->where('created_at', '>=', $since)->when($saved !== null, fn ($query) => $query->where('id', '>', $saved))
            ->latest('id')->limit(self::FAILED_UPS)->get();
        // Copies started on other machines can fail after the job that
        // started them succeeded: once their network or the proxy fails.
        $elsewhere = AppNodes::rows($machine, $app)->where('state', 'failed')->pluck('failed_at')->filter();
        $until = null;
        foreach ($ups as $event) {
            $at = $event->created_at?->getTimestamp() ?? 0;
            $since = $elsewhere->filter(fn (CarbonImmutable $when) => $when->getTimestamp() >= $at && ($until === null || $when->getTimestamp() < $until))->max();
            $until = $at;
            if (in_array($event->job?->state, ['failed', 'timed_out', 'refused', 'cancelled'], true)) {
                $lastAt ??= ($event->job->finished_at ?? $event->created_at)?->getTimestamp();
            } elseif ($since !== null) {
                $lastAt ??= $since->getTimestamp();
            } else {
                break;
            }
            $failed++;
        }
        if ($failed >= self::FAILED_UPS) {
            return ScalingReason::of('Holding steady: the last :count scale-ups failed within 30 minutes. Check the failed jobs and the app’s logs.', ['count' => $failed]);
        }
        $wait = $failed === 0 ? 0 : 120 * 2 ** ($failed - 1);
        if ($lastAt !== null && $now - $lastAt < $wait) {
            return ScalingReason::of('Holding steady: the last scale-up failed, so it waits :minutes minutes before trying again.', ['minutes' => intdiv($wait, 60)]);
        }

        return null;
    }

    /**
     * A scale up to `$to`, as far as the machine's memory goes.
     *
     * @param  list<string>  $keys
     * @param  array<string, mixed>|null  $metrics
     * @return array{action: string, from: int, to: int, reason: ScalingReason, metrics: array<string, mixed>|null}
     */
    private function up(Machine $machine, string $app, int $from, int $to, array $keys, ScalingReason $reason, ?array $metrics): array
    {
        if (($failing = self::failingUps($machine, $app, now()->getTimestamp())) !== null) {
            return ['action' => 'hold', 'from' => $from, 'to' => $from, 'reason' => $reason->then($failing), 'metrics' => $metrics];
        }
        // Free memory is counted once copies start: one app's copies at a
        // time on a machine, so two never size into the same memory.
        $other = DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'scale')->where('service', '!=', $app)
            ->whereIn('state', ['queued', 'running'])->where('created_at', '>=', now()->subMinutes(30))->get()
            ->first(fn (DaemonJob $job) => ! $job->isStale());
        if ($other !== null) {
            return ['action' => 'hold', 'from' => $from, 'to' => $from, 'reason' => $reason->then('Holding steady: :app is being scaled on :machine.', ['app' => $other->service, 'machine' => $machine->name]), 'metrics' => $metrics];
        }
        // Over several machines, as far as their memory goes together.
        $spread = AppScaling::setting($machine, $app)['nodes'] !== [] || AppNodes::rows($machine, $app)->isNotEmpty();
        $plan = $spread ? AppScaling::plan($machine, $app, $to, auto: true) : null;
        $fits = $plan !== null ? max(0, $plan['total'] - $from) : AppScaling::fits($machine, $app, $keys);
        if ($plan !== null && $fits === 0 && $plan['waiting'] !== []) {
            return ['action' => 'hold', 'from' => $from, 'to' => $from, 'reason' => $reason->then('Holding steady: copies on :machine failed, so it waits before starting more there.', ['machine' => $plan['waiting'][0]]), 'metrics' => $metrics];
        }
        $needsCloudCapacity = (($spread && $fits === 0) || ($fits !== null && $to - $from > $fits))
            && ElasticNodes::enabled($machine, $app);
        if ($fits === 0) {
            if ($needsCloudCapacity) {
                return [
                    'action' => 'hold',
                    'from' => $from,
                    'to' => $from,
                    'reason' => $reason,
                    'metrics' => [...($metrics ?? []), 'needs_cloud_capacity' => true, 'out_of_memory' => true],
                ];
            }
            if ($spread) {
                return ['action' => 'hold', 'from' => $from, 'to' => $from, 'reason' => $reason->then('Holding steady: none of its machines has the memory for another copy.'), 'metrics' => $metrics];
            }

            return ['action' => 'hold', 'from' => $from, 'to' => $from, 'reason' => $reason->then('Holding steady: :machine hasn’t the memory for another copy (about :mb MB).', ['machine' => $machine->name, 'mb' => (int) AppScaling::perCopyMb($machine, $app, $keys)]), 'metrics' => $metrics];
        }
        if ($fits !== null && $to - $from > $fits) {
            $reason = $reason->then('Only :count more fit in :machine’s memory.', ['count' => $fits, 'machine' => $machine->name]);
            $to = $from + $fits;
            if ($needsCloudCapacity) {
                $metrics = [...($metrics ?? []), 'needs_cloud_capacity' => true];
            }
        }

        return ['action' => 'up', 'from' => $from, 'to' => $to, 'reason' => $reason, 'metrics' => $metrics];
    }

    /**
     * Decides for every app with auto-scaling on, and acts.
     *
     * @return array{up: int, down: int, held: int}
     */
    public function run(): array
    {
        $counts = ['up' => 0, 'down' => 0, 'held' => 0];
        // No daemon release runs copies yet: nothing to read.
        if (! filled(config('daemon.scaling_since'))) {
            return $counts;
        }
        // Copies on machines that stopped reporting stop being sent requests.
        try {
            app(AppNodes::class)->checkNodes();
        } catch (Throwable $e) {
            report($e);
        }
        // Load balancers whose removal failed and cloud workers are looked
        // after by apps:cloud-cleanup, which doesn't wait for scaling_since.
        // Only the app settings of every machine, to find the few with a
        // scaled app; only those are loaded whole.
        $auto = [];
        Machine::query()->whereNotNull('app_settings')->select(['id', 'app_settings'])
            ->lazyById(500)->each(function (Machine $machine) use (&$auto) {
                // One machine's odd settings never stop the others.
                try {
                    /** @var mixed $settings as stored, whatever it holds */
                    $settings = $machine->app_settings;
                    $apps = array_keys(array_filter(is_array($settings) ? $settings : [], fn (mixed $s) => is_array($s) && is_array($s['scaling'] ?? null)
                        && in_array($s['scaling']['mode'] ?? null, ['auto', 'manual'], true)));
                } catch (Throwable $e) {
                    report($e);
                    $apps = [];
                }
                if ($apps !== []) {
                    $auto[$machine->id] = $apps;
                }
            });
        foreach (array_chunk(array_keys($auto), 100) as $ids) {
            foreach (Machine::query()->whereKey($ids)->with('workspace')->get() as $machine) {
                foreach ($auto[$machine->id] as $app) {
                    $lock = AppScaling::lock($machine, (string) $app);
                    if (! $lock->get()) {
                        // Someone is saving its scaling now: next minute.
                        continue;
                    }
                    try {
                        // As saved now: a save may have changed it since
                        // the machine was read.
                        $machine->refresh();
                        $this->runOne($machine, (string) $app, $counts);
                    } catch (Throwable $e) {
                        // One app's trouble never stops the others.
                        report($e);
                    } finally {
                        $lock->release();
                    }
                }
            }
        }

        return $counts;
    }

    /**
     * Whether the app went from its machine without a removal the panel
     * saw (a reinstall, `docker rm` on the server, its data cleared): a
     * complete list of services, sent while the machine reports and well
     * after the last change, has no container of it at all, and nothing
     * is deploying it.
     */
    public static function vanished(Machine $machine, string $app): bool
    {
        $scanned = $machine->inventory_scanned_at;
        if ($scanned === null || ($machine->inventory['complete'] ?? false) !== true || ! $machine->isReporting()
            || $scanned->lt(now()->subMinutes(10)) || AppDeploys::busy($machine, $app) !== null) {
            return false;
        }
        $composeService = AppScaling::setting($machine, $app)['composeService'];
        $composePrefix = 'serveros-'.preg_replace('/[^a-z0-9_-]+/i', '-', $app).'-';
        foreach ((array) ($machine->inventory['services'] ?? []) as $service) {
            if (! is_array($service)) {
                continue;
            }
            $name = is_string($service['name'] ?? null) ? $service['name'] : '';
            if ((AppReleases::parse($name)['app'] ?? null) === $app) {
                return false;
            }
            if ($composeService !== null && $name !== '' && (str_starts_with($name, $composePrefix) || ($service['compose_project'] ?? null) === "serveros-{$app}")) {
                return false;
            }
        }
        [, $changedAt] = self::lastChange($machine, $app);

        return $scanned->getTimestamp() - ($changedAt ?? 0) >= self::SETTLE;
    }

    /** @param  array{up: int, down: int, held: int}  $counts */
    private function runOne(Machine $machine, string $app, array &$counts): void
    {
        if (self::vanished($machine, $app)) {
            $this->scaling->vanished($machine, $app);
            $counts['held']++;

            return;
        }
        $decision = $this->decide($machine, $app);
        if ($decision === null) {
            return;
        }
        $needsCloud = ($decision['metrics']['needs_cloud_capacity'] ?? false) === true;
        if (! in_array($decision['action'], ['up', 'down'], true) && ! $needsCloud) {
            AppScaling::record($machine, $app, $decision['action'], $decision['from'], $decision['to'], $decision['reason'], $decision['metrics']);
            $counts['held']++;

            return;
        }
        $setting = AppScaling::setting($machine, $app);
        $user = $setting['userId'] === null ? null : User::query()->find($setting['userId']);
        $workspace = $machine->workspace;
        if ($user === null || ! $workspace->members()->whereKey($user->id)->exists() || ! $user->can('manageMachines', $workspace)) {
            AppScaling::record($machine, $app, 'refused', $decision['from'], $decision['from'],
                $setting['mode'] === 'auto'
                    ? ScalingReason::of('Whoever turned on auto-scaling can no longer manage machines. Turn it on again as someone who can.')
                    : ScalingReason::of('Whoever set this app’s copies can no longer manage machines, so stopped copies aren’t started again. Set them again as someone who can.'), $decision['metrics']);
            $counts['held']++;

            return;
        }
        if ($needsCloud) {
            $metrics = $decision['metrics'] ?? [];
            $outOfMemory = ($metrics['out_of_memory'] ?? false) === true;
            unset($metrics['needs_cloud_capacity'], $metrics['out_of_memory']);
            $elasticOutcome = app(ElasticNodes::class)->ensureCapacity($machine, $app, $user, $decision['reason']->translated());
            if ($outOfMemory) {
                $reason = $decision['reason'];
                if ($elasticOutcome['node'] !== null) {
                    $msg = $elasticOutcome['created']
                        ? 'Started a new cloud worker (:name) for more copies.'
                        : 'Waiting for cloud worker :name to finish joining for more copies.';
                    $reason = $reason->then($msg, ['name' => $elasticOutcome['node']->name]);
                    $metrics['elastic_node'] = $elasticOutcome['node']->name;
                } elseif ($elasticOutcome['reason'] !== null) {
                    $reason = $reason->then($elasticOutcome['reason']);
                } else {
                    $reason = $reason->then('Holding steady: none of its machines has the memory for another copy.');
                }
                AppScaling::record($machine, $app, 'hold', $decision['from'], $decision['from'], $reason, $metrics);
                $counts['held']++;

                return;
            }
            if ($elasticOutcome['node'] !== null && $elasticOutcome['created']) {
                $decision['reason'] = $decision['reason']->then('Started cloud worker :name for the rest.', ['name' => $elasticOutcome['node']->name]);
                $metrics['elastic_node'] = $elasticOutcome['node']->name;
            }
            $decision['metrics'] = $metrics;
        }
        $action = $decision['action'];
        if ($action !== 'up' && $action !== 'down') {
            $counts['held']++;

            return;
        }
        try {
            if (($decision['metrics']['retire'] ?? false) === true && is_int($decision['metrics']['node'] ?? null)) {
                app(AppNodes::class)->retireLost($machine, $app, Machine::query()->findOrFail($decision['metrics']['node']), $user);
                AppScaling::record($machine, $app, 'down', $decision['from'], $decision['to'], $decision['reason'], $decision['metrics']);
            } elseif (($decision['metrics']['restart'] ?? false) === true && is_int($decision['metrics']['node'] ?? null)) {
                $node = Machine::query()->findOrFail($decision['metrics']['node']);
                $job = app(AppNodes::class)->restartThere($machine, $app, $node, (int) ($decision['metrics']['copies'] ?? 1), $user);
                AppScaling::record($machine, $app, 'up', $decision['from'], $decision['to'], $decision['reason'], $decision['metrics'], $job);
            } elseif (($decision['metrics']['restart'] ?? false) === true) {
                $this->scaling->restartHere($machine, $app, $decision['from'], $decision['to'], $user, $decision['reason'], $decision['metrics']);
            } else {
                $this->scaling->scale($machine, $app, $decision['from'], $decision['to'], $user, $action, $decision['reason'], $decision['metrics'], auto: true);
            }
            $counts[$action]++;
        } catch (RuntimeException $e) {
            AppScaling::record($machine, $app, 'refused', $decision['from'], $decision['from'], $e->getMessage(), $decision['metrics']);
            $counts['held']++;
        }
    }
}
