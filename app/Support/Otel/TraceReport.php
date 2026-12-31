<?php

namespace App\Support\Otel;

use App\Models\DaemonJob;
use App\Models\LogEntry;
use App\Models\Machine;
use App\Models\OtelRequest;
use App\Models\OtelTrace;
use App\Models\Workspace;
use App\Support\Deploys\AppReleases;
use App\Support\Explore\Window;
use App\Support\Logs\LogStore;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What the Traces page says: each app's requests, failures and times from
 * the count of every request, the traces kept, and one trace in full with
 * the log lines and the deploy around it.
 *
 * @phpstan-import-type Span from OtelTrace
 *
 * @phpstan-type Figures array{requests: int, errors: int, p50: float|null, p95: float|null}
 */
final class TraceReport
{
    public const int LISTED = 60;

    /** The least a bar can cover, in seconds: requests are counted by the five minutes. */
    public const int EVERY = OtelRequest::SECONDS;

    private const string SUMS = 'sum(requests) as requests, sum(errors) as errors, sum(b1) as b1, sum(b2) as b2, sum(b3) as b3, sum(b4) as b4, sum(b5) as b5, sum(b6) as b6, sum(b7) as b7, sum(b8) as b8, sum(b9) as b9, sum(b10) as b10, sum(b11) as b11, sum(b12) as b12';

    public function __construct(private readonly Workspace $workspace, private readonly Window $window) {}

    /** @return Builder<OtelRequest> */
    private function requests(?string $service): Builder
    {
        return OtelRequest::query()->where('workspace_id', $this->workspace->id)->where('at', '>=', $this->window->from)->where('at', '<', $this->window->to)
            ->when($service !== null, fn ($q) => $q->where('service', $service));
    }

    /** @return list<array<string, mixed>> */
    public function services(): array
    {
        $names = $this->workspace->machines()->pluck('name', 'id');

        return array_values($this->requests(null)->selectRaw('service, machine_id, '.self::SUMS)->groupBy('service', 'machine_id')->get()
            ->groupBy('service')->map(fn (Collection $rows, string $service) => [
                'service' => $service,
                'machines' => $rows->map(fn (OtelRequest $row) => $names[$row->machine_id] ?? null)->filter()->sort()->values()->all(),
                ...self::figures($rows),
            ])->sortByDesc('requests')->all());
    }

    /** @return list<array<string, mixed>> */
    public function routes(string $service): array
    {
        return array_values($this->requests($service)->selectRaw('route, '.self::SUMS)->groupBy('route')->orderByRaw('sum(requests) desc')->limit(50)->get()
            ->map(fn (OtelRequest $row) => ['name' => $row->route, ...self::figures(collect([$row]))])->all());
    }

    /** @return list<array{at: int, requests: int, errors: int, p95: float|null}> every step of the range, quiet ones too */
    public function chart(?string $service): array
    {
        $rows = $this->requests($service)->selectRaw('at - at % ? as slot, '.self::SUMS, [$this->window->step])->groupBy('slot')->get()->keyBy('slot');
        $bars = [];
        foreach ($this->window->points() as $at) {
            $row = $rows->get($at);
            $figures = self::figures(collect($row === null ? [] : [$row]));
            $bars[] = ['at' => $at, 'requests' => $figures['requests'], 'errors' => $figures['errors'], 'p95' => $figures['p95']];
        }

        return $bars;
    }

    /** @return Figures */
    public function totals(?string $service): array
    {
        return self::figures($this->requests($service)->selectRaw(self::SUMS)->get());
    }

    /**
     * @param  Collection<int, OtelRequest>  $rows
     * @return Figures
     */
    private static function figures(Collection $rows): array
    {
        $buckets = array_map(fn (string $column) => (int) $rows->sum($column), TraceIngest::buckets());

        return [
            'requests' => (int) $rows->sum('requests'),
            'errors' => (int) $rows->sum('errors'),
            'p50' => self::percentile($buckets, .5),
            'p95' => self::percentile($buckets, .95),
        ];
    }

    /**
     * The time this share of requests was answered within, in ms, read off
     * the counts by time: right to the step it falls in, and even across it.
     *
     * @param  list<int>  $buckets
     * @param  list<int>  $limits  the top of each step but the last
     */
    public static function percentile(array $buckets, float $share, array $limits = OtelRequest::LIMITS_MS): ?float
    {
        $total = array_sum($buckets);
        if ($total === 0) {
            return null;
        }
        $wanted = $total * $share;
        $before = 0;
        foreach ($buckets as $i => $count) {
            if ($count > 0 && $before + $count >= $wanted) {
                $from = $i === 0 ? 0 : $limits[$i - 1];
                $to = $limits[$i] ?? $from;

                return round($from + ($to - $from) * (($wanted - $before) / $count), 1);
            }
            $before += $count;
        }

        return null;
    }

    /**
     * The newest traces, each once.
     *
     * @return list<array<string, mixed>>
     */
    public function traces(?string $service, string $show, string $search): array
    {
        $search = trim($search);
        $rows = OtelTrace::query()->where('workspace_id', $this->workspace->id)
            ->when(preg_match('/^[0-9a-f]{32}$/i', $search) === 1,
                fn ($q) => $q->where('trace_id', strtolower($search)),
                fn ($q) => $q->where('started_at', '>=', $this->window->from * 1000)->where('started_at', '<', $this->window->to * 1000)
                    ->when($search !== '', function ($q) use ($search): void {
                        $like = '%'.preg_replace('/[!%_]/', '!$0', mb_strtolower($search)).'%';
                        $q->whereRaw("(lower(name) like ? escape '!' or lower(failure) like ? escape '!')", [$like, $like]);
                    }))
            ->when($service !== null, fn ($q) => $q->where('service', $service))
            ->when($show === 'errors', fn ($q) => $q->where('error', true))
            ->when($show === 'slow', fn ($q) => $q->where('duration_us', '>=', (int) config('otel.slow_ms') * 1000))
            ->with('machine:id,name,provider')->orderByDesc('started_at')->limit(self::LISTED * 2)
            ->get(['id', 'machine_id', 'trace_id', 'service', 'name', 'started_at', 'duration_us', 'error', 'failure', 'entry', 'span_count']);

        return array_values($rows->groupBy('trace_id')->map(function (Collection $parts): array {
            // The machine it came in on speaks for the whole trace.
            $row = $parts->firstWhere('entry', true) ?? $parts->sortBy('started_at')->first();

            return [
                'id' => $row->trace_id,
                'service' => $row->service,
                'name' => $row->name,
                'at' => $row->started_at,
                'ms' => round($row->duration_us / 1000, 1),
                'error' => $parts->contains('error', true),
                'failure' => $row->failure ?? $parts->pluck('failure')->filter()->first(),
                'spans' => (int) $parts->sum('span_count'),
                'machine' => $row->machine->only(['id', 'name', 'provider']),
            ];
        })->take(self::LISTED)->all());
    }

    /** @return array<string, mixed>|null */
    public static function trace(Workspace $workspace, string $id): ?array
    {
        $rows = OtelTrace::query()->where('workspace_id', $workspace->id)->where('trace_id', $id)->with('machine')->orderByDesc('entry')->orderBy('started_at')->get();
        $spans = [];
        foreach ($rows as $row) {
            foreach ($row->spans as $span) {
                $spans[$span['id']] ??= [...$span, 'machine' => $row->machine->name, 'machineId' => $row->machine_id];
            }
        }
        $first = $rows->first();
        if ($first === null || $spans === []) {
            return null;
        }
        $start = min(array_column($spans, 'at'));
        $end = max(array_map(fn (array $span) => $span['at'] + $span['us'], $spans));

        return [
            'id' => $id,
            'service' => $first->service,
            'name' => $first->name,
            'at' => intdiv($start, 1000),
            'ms' => round(($end - $start) / 1000, 1),
            'error' => $rows->contains('error', true),
            'machines' => $rows->map(fn (OtelTrace $row) => $row->machine->only(['id', 'name', 'provider']))->unique('id')->values()->all(),
            'services' => array_values(array_unique(array_column($spans, 'service'))),
            'spans' => self::tree($spans, $start),
            'repeats' => self::repeats($spans),
            'logs' => self::logs($workspace, $rows, $spans, $id, $start, $end),
            'deploys' => self::deploys($rows, $spans, intdiv($start, 1000)),
        ];
    }

    /**
     * Every span in the order it reads: a parent, then what it called.
     *
     * @param  array<string, array<string, mixed>>  $spans
     * @return list<array<string, mixed>>
     */
    private static function tree(array $spans, int $start): array
    {
        uasort($spans, fn (array $a, array $b) => [$a['at'], -$a['us']] <=> [$b['at'], -$b['us']]);
        $under = [];
        foreach ($spans as $id => $span) {
            $under[$span['parent'] !== null && isset($spans[$span['parent']]) && $span['parent'] !== $id ? $span['parent'] : ''][] = $id;
        }
        $out = [];
        $walk = function (string $parent, int $depth) use (&$walk, &$out, $under, $spans, $start): void {
            foreach ($under[$parent] ?? [] as $id) {
                if (isset($out[$id])) {
                    continue;
                }
                $span = $spans[$id];
                $out[$id] = [
                    'id' => $id, 'depth' => min($depth, 12), 'children' => count($under[$id] ?? []), 'service' => $span['service'], 'name' => $span['name'], 'kind' => $span['kind'],
                    'from' => round(($span['at'] - $start) / 1000, 2), 'ms' => round($span['us'] / 1000, 2), 'error' => $span['error'], 'machine' => $span['machine'],
                    'message' => $span['message'] ?? null, 'attributes' => (object) ($span['attributes'] ?? []), 'exceptions' => $span['exceptions'] ?? [],
                ];
                $walk((string) $id, $depth + 1);
            }
        };
        $walk('', 0);

        return array_values($out);
    }

    /**
     * The same query or call made over and over by one request, which is
     * most often a loop that should have been one query.
     *
     * @param  array<string, array<string, mixed>>  $spans
     * @return list<array{name: string, service: string, count: int, ms: float}>
     */
    private static function repeats(array $spans): array
    {
        $groups = [];
        foreach ($spans as $span) {
            if ($span['kind'] === 'client') {
                $what = $span['attributes']['db.query.text'] ?? $span['attributes']['db.query.summary'] ?? $span['name'];
                $groups[($span['parent'] ?? '')."\0".$span['service']."\0".$what][] = $span;
            }
        }
        $found = array_filter($groups, fn (array $group) => count($group) >= 5);
        usort($found, fn (array $a, array $b) => count($b) <=> count($a));

        return array_map(fn (array $group) => [
            'name' => (string) $group[0]['name'], 'service' => (string) $group[0]['service'], 'count' => count($group), 'ms' => round(array_sum(array_column($group, 'us')) / 1000, 1),
        ], array_slice($found, 0, 3));
    }

    /**
     * What the trace's apps logged while it ran, a second either side. A
     * line that names the trace is marked: that one is surely its own.
     *
     * @param  Collection<int, OtelTrace>  $rows
     * @param  array<string, array<string, mixed>>  $spans
     * @return list<array<string, mixed>>
     */
    private static function logs(Workspace $workspace, Collection $rows, array $spans, string $trace, int $start, int $end): array
    {
        $apps = array_values(array_unique(array_column($spans, 'service')));
        $lines = rescue(fn () => LogStore::entries($workspace)->whereIn('machine_id', $rows->pluck('machine_id')->unique()->all())
            ->whereBetween('logged_at', [intdiv($start, 1000) - 1000, intdiv($end, 1000) + 1000])->orderBy('logged_at')->orderBy('id')->limit(1000)->get(), collect(), false);

        return array_values($lines->map(function (LogEntry $line) use ($apps, $trace): ?array {
            $exact = stripos($line->message, $trace) !== false;
            $name = ltrim($line->service, '/');
            $app = AppReleases::parse($name)['app'] ?? null;
            $ours = $exact || in_array($app ?? $name, $apps, true) || collect($apps)->contains(fn (string $one) => $app === null && str_starts_with($name, "serveros-{$one}"));

            return $ours ? ['id' => $line->id, 'at' => $line->logged_at, 'service' => $app ?? $name, 'level' => $line->level, 'message' => mb_substr($line->message, 0, 2000), 'exact' => $exact] : null;
        })->filter()->take(200)->all());
    }

    /**
     * The deploy each app was running, when it went out in the day before.
     *
     * @param  Collection<int, OtelTrace>  $rows
     * @param  array<string, array<string, mixed>>  $spans
     * @return list<array<string, mixed>>
     */
    private static function deploys(Collection $rows, array $spans, int $at): array
    {
        $when = CarbonImmutable::createFromTimestampMs($at);
        $machines = $rows->pluck('machine', 'machine_id');

        return array_values(DaemonJob::query()->whereIn('machine_id', $machines->keys())->whereIn('kind', ['deploy', 'rollback'])->where('state', 'succeeded')
            ->whereIn('service', array_values(array_unique(array_column($spans, 'service'))))
            ->where('created_at', '>', $when->subDay())->where('finished_at', '<=', $when)->orderByDesc('finished_at')
            ->get(['id', 'machine_id', 'service', 'kind', 'command', 'result', 'created_at', 'finished_at'])
            ->unique(fn (DaemonJob $job) => $job->machine_id.':'.$job->service)->take(5)
            ->map(function (DaemonJob $job) use ($machines): array {
                $commit = $job->command['job']['commit'] ?? $job->command['job']['release'] ?? null;
                /** @var Machine|null $machine */
                $machine = $machines->get($job->machine_id);

                return [
                    'service' => (string) $job->service, 'kind' => $job->kind, 'commit' => is_string($commit) ? substr($commit, 0, 7) : null,
                    'machineId' => $job->machine_id, 'machine' => $machine?->name, 'at' => $job->finished_at?->toIso8601String(),
                ];
            })->all());
    }
}
