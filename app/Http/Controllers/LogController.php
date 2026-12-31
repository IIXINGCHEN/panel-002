<?php

namespace App\Http\Controllers;

use App\Jobs\DeleteLogLines;
use App\Models\Activity;
use App\Models\LogEntry;
use App\Models\Machine;
use App\Models\Workspace;
use App\Models\WorkspaceLogStore;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\ClassicDashboard;
use App\Support\Explore\ExploreError;
use App\Support\Explore\Scope;
use App\Support\Explore\Sources;
use App\Support\Explore\Sources\LogsSource;
use App\Support\Explore\Window;
use App\Support\Explore\Words;
use App\Support\Logs\LogCharts;
use App\Support\Logs\LogCounts;
use App\Support\Logs\LogDeletion;
use App\Support\Logs\LogGroups;
use App\Support\Logs\LogOverview;
use App\Support\Logs\LogQuota;
use App\Support\Logs\LogStore;
use App\Support\Logs\LogTextSearch;
use App\Support\Otel\LogTraces;
use App\Support\StatusPages\StatusReport;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use PDOException;

/** @phpstan-type Filters array{machine: int|null, service: string|null, level: string|null, q: string|null, range: string|null, from: int|null, to: int|null} */
class LogController extends Controller
{
    public const PAGE = 200;

    public const FOLLOW_LIMIT = 500;

    public const CONTEXT = 40;

    public const RANGES = ['15m' => 15, '1h' => 60, '6h' => 360, '24h' => 1440, '7d' => 10080, '30d' => 43200];

    /** Every line that's kept, however old. */
    private const string EVERYTHING = 'all';

    /** What the page starts with, when there's anything in it. */
    private const string USUAL_RANGE = '24h';

    /** Past this many machines, only the ones that logged in the window are asked for their lines, and only the last day for their services. */
    private const int MANY_MACHINES = 20;

    /** Each machine's newest lines come from its own index; this many are asked for in one query. */
    private const int MACHINES_AT_ONCE = 100;

    private const array VIEWS = ['lines', 'groups', 'charts'];

    public function index(Request $request, Workspace $workspace): Response
    {
        $machines = $workspace->machines()->orderBy('name')->get();
        $view = $request->validate(['view' => ['nullable', Rule::in(self::VIEWS)]])['view'] ?? 'lines';
        $filters = $this->filters($request, $machines);
        $connection = LogStore::connection($workspace);
        $external = LogStore::isExternal($workspace);
        $classic = ClassicDashboard::chosenBy($request->user());
        $down = null;
        if (! $classic && ! $request->hasAny(['range', 'from']) && $filters['q'] === null) {
            try {
                $filters['range'] = $this->usualRange($connection, $machines, $filters);
            } catch (QueryException|PDOException $down) {
                $filters['range'] = self::USUAL_RANGE;
            }
        }

        $read = null;
        $load = function () use (&$read, $workspace, $connection, $machines, $filters, $external, $down): array {
            if ($read !== null) {
                return $read;
            }
            $store = ['external' => $external, 'status' => 'ok', 'error' => null];

            try {
                if ($down !== null) {
                    throw $down;
                }
                [$lines, $searchedTo] = $this->newest($connection, $machines, $filters, self::PAGE + 1);
                $services = $this->services($machines, $connection);
                $shipping = LogEntry::on($connection)->whereIn('machine_id', $machines->modelKeys())->exists();
                if ($store['external']) {
                    $this->answered($workspace);
                }
            } catch (QueryException|PDOException $e) {
                $store = $this->unreachable($workspace, $e);
                $lines = collect();
                $services = $this->services($machines, null);
                $shipping = true;
            }

            return $read = ['lines' => $lines, 'searchedTo' => $searchedTo ?? null, 'services' => $services, 'shipping' => $shipping, 'store' => $store];
        };

        return Inertia::render('workspace/Logs', [
            'workspace' => $workspace->toPageProps(),
            'machines' => $machines->map(fn (Machine $machine) => [
                'id' => $machine->id,
                'name' => $machine->name,
            ])->values(),
            'services' => fn () => $load()['services'],
            'filters' => $filters,
            'view' => $view,
            'lines' => fn () => $this->shown($workspace, $load()['lines']->take(self::PAGE)->reverse()),
            'hasOlder' => fn () => $load()['lines']->count() > self::PAGE || $load()['searchedTo'] !== null,
            'searchedTo' => fn () => $load()['searchedTo'],
            'retentionDays' => $workspace->logRetentionDays(),
            'quota' => LogQuota::today($workspace),
            'canDelete' => Gate::allows('manageMachines', $workspace),
            'shipping' => fn () => $load()['shipping'],
            'logStore' => fn () => $load()['store'],
            'canManage' => Gate::allows('manageMachines', $workspace),
            'ai' => Words::ready($workspace),
            'charts' => fn () => $view === 'charts' ? LogCharts::for($workspace, $filters['service'] !== null, $filters['machine'] !== null) : [],
            'sources' => fn () => array_values(array_filter(Sources::catalogue(new Scope($workspace)), fn (array $source) => $source['key'] === LogsSource::KEY)),
            'dashboards' => fn () => $workspace->chartDashboards()->orderBy('name')->get(['id', 'name'])->map->only(['id', 'name'])->values(),
            // After the page: they add up every count in the window, or read a few thousand lines.
            'overview' => $classic ? null : Inertia::defer(fn () => $this->answering($workspace, fn () => $this->overview($workspace, $connection, $machines, $filters)), 'overview'),
            'groups' => $view === 'groups'
                ? Inertia::defer(fn () => $this->answering($workspace, fn () => $this->groups($connection, $machines, $filters)), 'groups')
                : null,
            ...($classic ? ['histogram' => Inertia::defer(fn () => $this->answering($workspace, fn () => $this->histogram($workspace, $connection, $machines, $filters)))] : []),
        ]);
    }

    public function feed(Request $request, Workspace $workspace): JsonResponse
    {
        $machines = $workspace->machines()->get(['machines.id']);
        $cursor = $request->validate([
            'after' => ['nullable', 'integer', 'min:0'],
            'before' => ['nullable', 'integer', 'min:1'],
            'around' => ['nullable', 'integer', 'min:1'],
        ]);
        $filters = isset($cursor['around']) ? null : $this->filters($request, $machines);

        try {
            return $this->lines($workspace, $machines, $cursor, $filters);
        } catch (QueryException|PDOException $e) {
            return $this->unavailable($workspace, $e);
        }
    }

    /**
     * @param  EloquentCollection<int, Machine>  $machines
     * @param  array<string, mixed>  $cursor
     * @param  Filters|null  $filters
     */
    private function lines(Workspace $workspace, EloquentCollection $machines, array $cursor, ?array $filters): JsonResponse
    {
        $connection = LogStore::connection($workspace);

        if ($filters === null) {
            return $this->around($workspace, $connection, $machines, (int) $cursor['around']);
        }

        if (isset($cursor['before'])) {
            [$lines, $searchedTo] = $this->newest($connection, $machines, $filters, self::PAGE + 1, before: (int) $cursor['before']);

            return response()->json([
                'lines' => $this->shown($workspace, $lines->take(self::PAGE)->reverse()),
                'hasOlder' => $lines->count() > self::PAGE || $searchedTo !== null,
                'searchedTo' => $searchedTo,
            ]);
        }

        [$lines] = $this->newest($connection, $machines, $filters, self::FOLLOW_LIMIT + 1, after: (int) ($cursor['after'] ?? 0));

        return response()->json([
            'lines' => $this->shown($workspace, $lines->take(self::FOLLOW_LIMIT)->reverse()),
            'skipped' => $lines->count() > self::FOLLOW_LIMIT,
        ]);
    }

    public function deletion(Request $request, Workspace $workspace): JsonResponse
    {
        Gate::authorize('manageMachines', $workspace);
        $machines = $workspace->machines()->get();
        $filters = $this->filters($request, $machines);
        $since = $this->since($filters);
        [$machineIds, $scope] = $this->deletionScope($request, $machines, $filters, $since);
        $connection = LogStore::connection($workspace);

        try {
            $upTo = (int) LogEntry::on($connection)->max('id');
            $count = LogDeletion::count($machineIds, $scope, $upTo, $connection);
        } catch (QueryException|PDOException $e) {
            return $this->unavailable($workspace, $e);
        }

        return response()->json([
            'count' => $count,
            'upTo' => $upTo,
            'since' => $since,
        ]);
    }

    #[Audited]
    public function destroy(Request $request, Workspace $workspace): JsonResponse
    {
        Gate::authorize('manageMachines', $workspace);
        $machines = $workspace->machines()->get();
        $filters = $this->filters($request, $machines);
        $pinned = $request->validate([
            'up_to' => ['required', 'integer', 'min:0'],
            'since' => [Rule::requiredIf($filters['range'] !== null), 'nullable', 'integer', 'min:0'],
        ]);
        [$machineIds, $scope] = $this->deletionScope($request, $machines, $filters, $filters['range'] !== null ? (int) $pinned['since'] : $this->since($filters));
        $upTo = (int) $pinned['up_to'];
        $connection = LogStore::connection($workspace);

        try {
            $count = LogDeletion::count($machineIds, $scope, $upTo, $connection);
            if ($count === 0) {
                AuditContext::nothingChanged();

                return response()->json(['deleted' => 0, 'queued' => false]);
            }

            $queued = $count > LogDeletion::SYNC_LIMIT;
            if ($queued) {
                DeleteLogLines::dispatch($workspace->id, $machineIds, $scope, $upTo);
            } else {
                LogDeletion::run($machineIds, $scope, $upTo, $connection);
            }
        } catch (QueryException|PDOException $e) {
            AuditContext::nothingChanged();

            return $this->unavailable($workspace, $e);
        }

        $machine = count($machineIds) === 1 ? $machines->firstWhere('id', $machineIds[0]) : null;
        Activity::record($workspace, 'service.logs_delete', $machine?->name, $machine instanceof Machine ? $machine : null, meta: array_filter([
            'count' => $count,
            'selected' => $scope['ids'] !== null ? count($scope['ids']) : null,
            'service' => $scope['ids'] === null ? $filters['service'] : null,
            'level' => $scope['ids'] === null ? $filters['level'] : null,
            'range' => $scope['ids'] === null ? $filters['range'] : null,
            'from' => $scope['ids'] === null ? $filters['from'] : null,
            'to' => $scope['ids'] === null ? $filters['to'] : null,
            'search' => $scope['ids'] === null && $filters['q'] !== null ? true : null,
            'queued' => $queued ?: null,
        ], fn ($value) => $value !== null));

        return response()->json(['deleted' => $count, 'queued' => $queued]);
    }

    /**
     * @param  EloquentCollection<int, Machine>  $machines
     * @param  Filters  $filters
     * @return array{0: list<int>, 1: array{service: string|null, level: string|null, q: string|null, since: int|null, until: int|null, ids: list<int>|null}}
     */
    private function deletionScope(Request $request, EloquentCollection $machines, array $filters, ?int $since): array
    {
        $data = $request->validate([
            'ids' => ['nullable', 'array', 'max:'.self::FOLLOW_LIMIT],
            'ids.*' => ['integer', 'min:1'],
        ]);
        $ids = array_values(array_unique(array_map('intval', $data['ids'] ?? [])));

        if ($ids === [] && $since === null && $filters['service'] === null) {
            throw ValidationException::withMessages(['scope' => 'Pick a time range or a service first, so a delete can’t take every line at once.']);
        }

        $machineIds = $filters['machine'] !== null && $ids === []
            ? [$filters['machine']]
            : array_values($machines->map(fn (Machine $machine) => $machine->id)->all());

        return [$machineIds, [
            'service' => $filters['service'],
            'level' => $filters['level'],
            'q' => $filters['q'],
            'since' => $since,
            'until' => $this->until($filters),
            'ids' => $ids === [] ? null : $ids,
        ]];
    }

    /**
     * @param  EloquentCollection<int, Machine>  $machines
     */
    private function around(Workspace $workspace, string $connection, EloquentCollection $machines, int $id): JsonResponse
    {
        $line = LogEntry::on($connection)->whereIn('machine_id', $machines->modelKeys())->find($id);
        abort_if($line === null, 404);

        $same = fn () => LogEntry::on($connection)
            ->where('machine_id', $line->machine_id)
            ->where('service', $line->service);

        $before = $same()->where('id', '<', $line->id)->orderByDesc('id')->limit(self::CONTEXT)->get()->reverse();
        $after = $same()->where('id', '>', $line->id)->orderBy('id')->limit(self::CONTEXT)->get();

        return response()->json([
            'lines' => $this->shown($workspace, $before->push($line)->concat($after)),
        ]);
    }

    /**
     * @param  EloquentCollection<int, Machine>  $machines
     * @return Filters a range of null, and no times to go between, is every line that's kept
     */
    private function filters(Request $request, EloquentCollection $machines): array
    {
        $data = $request->validate([
            'machine' => ['nullable', 'integer', Rule::in($machines->modelKeys())],
            'service' => ['nullable', 'string', 'max:200'],
            'level' => ['nullable', Rule::in(['error', 'warn'])],
            'q' => ['nullable', 'string', 'max:200'],
            'range' => ['nullable', Rule::in([...array_keys(self::RANGES), self::EVERYTHING])],
            'from' => ['nullable', 'integer', 'min:1', 'required_with:to'],
            'to' => ['nullable', 'integer', 'gt:from', 'required_with:from'],
        ]);
        $between = isset($data['from'], $data['to']);

        return [
            'machine' => isset($data['machine']) ? (int) $data['machine'] : null,
            'service' => $data['service'] ?? null,
            'level' => $data['level'] ?? null,
            'q' => isset($data['q']) && trim($data['q']) !== '' ? trim($data['q']) : null,
            'range' => $between || ($data['range'] ?? null) === self::EVERYTHING ? null : $data['range'] ?? null,
            'from' => $between ? (int) $data['from'] : null,
            'to' => $between ? (int) $data['to'] : null,
        ];
    }

    /** @param  Filters  $filters */
    private function since(array $filters): ?int
    {
        return match (true) {
            $filters['range'] !== null => now()->subMinutes(self::RANGES[$filters['range']])->getTimestampMs(),
            $filters['from'] !== null => $filters['from'] * 1000,
            default => null,
        };
    }

    /** @param  Filters  $filters */
    private function until(array $filters): ?int
    {
        return $filters['to'] === null ? null : $filters['to'] * 1000;
    }

    /**
     * The last day when something was logged in it, and everything that's kept when it wasn't.
     *
     * @param  EloquentCollection<int, Machine>  $machines
     * @param  Filters  $filters
     */
    private function usualRange(string $connection, EloquentCollection $machines, array $filters): ?string
    {
        $since = $this->since([...$filters, 'range' => self::USUAL_RANGE]);

        return $this->logged($connection, $machines, $filters, $since)->exists() ? self::USUAL_RANGE : null;
    }

    /**
     * The minutes with lines that match, all but the text.
     *
     * @param  EloquentCollection<int, Machine>  $machines
     * @param  Filters  $filters
     */
    private function logged(string $connection, EloquentCollection $machines, array $filters, ?int $since): QueryBuilder
    {
        return DB::connection($connection)->table('log_counts')
            ->whereIntegerInRaw('machine_id', $this->picked($machines, $filters))
            ->when($filters['service'] !== null, fn (QueryBuilder $q) => $q->where('service', $filters['service']))
            ->when($filters['level'] !== null, fn (QueryBuilder $q) => $q->whereIn('level', $filters['level'] === 'error' ? ['error'] : ['error', 'warn']))
            ->when($since !== null, fn (QueryBuilder $q) => $q->where('minute', '>=', $since - $since % LogCounts::MINUTE))
            ->when($filters['to'] !== null, fn (QueryBuilder $q) => $q->where('minute', '<', $filters['to'] * 1000));
    }

    /**
     * @param  EloquentCollection<int, Machine>  $machines
     * @param  Filters  $filters
     * @return list<int>
     */
    private function picked(EloquentCollection $machines, array $filters): array
    {
        return $filters['machine'] !== null ? [$filters['machine']] : array_values($machines->map(fn (Machine $machine) => $machine->id)->all());
    }

    /**
     * The machines worth asking for their lines: with many of them, the ones that logged nothing are left out.
     *
     * @param  EloquentCollection<int, Machine>  $machines
     * @param  Filters  $filters
     * @return list<int>
     */
    private function logging(string $connection, EloquentCollection $machines, array $filters): array
    {
        $ids = $this->picked($machines, $filters);
        if (count($ids) <= self::MANY_MACHINES) {
            return $ids;
        }

        return array_values($this->logged($connection, $machines, $filters, $this->since($filters))->distinct()->pluck('machine_id')->map(fn (mixed $id) => (int) $id)->all());
    }

    /**
     * Lines as the page shows them, each with the trace it was written in when there is one.
     *
     * @param  Collection<int, LogEntry>  $lines
     * @return list<array<string, mixed>>
     */
    private function shown(Workspace $workspace, Collection $lines): array
    {
        $traces = LogTraces::of($workspace, $lines);

        return array_values($lines->map(fn (LogEntry $line) => [...$line->toPageProps(), 'trace' => $traces[$line->id] ?? null])->all());
    }

    /**
     * The newest lines that match, and, when a text or level search stopped before reaching the
     * oldest line, the id it got back to, so the next page can go on from there.
     *
     * @param  EloquentCollection<int, Machine>  $machines
     * @param  Filters  $filters
     * @param  int|null  $each  the most from one machine
     * @return array{0: Collection<int, LogEntry>, 1: int|null}
     */
    private function newest(string $connection, EloquentCollection $machines, array $filters, int $limit, ?int $before = null, ?int $after = null, ?int $each = null): array
    {
        $since = $this->since($filters);
        $until = $this->until($filters);
        $floor = $since !== null ? LogTextSearch::floor($connection, $since) : 0;
        if ($floor === null) {
            return [collect(), null];
        }
        $ceiling = $until !== null ? LogTextSearch::ceiling($connection, $until) : null;
        $before = $before !== null && $ceiling !== null ? min($before, $ceiling) : $before ?? $ceiling;
        $ids = $after !== null ? $this->picked($machines, $filters) : $this->logging($connection, $machines, $filters);

        $page = function (int $lower, ?int $upper, int $need) use ($connection, $ids, $filters, $since, $until, $after, $each): Collection {
            $found = collect($ids)->chunk(self::MACHINES_AT_ONCE)->flatMap(function (Collection $some) use ($connection, $filters, $since, $until, $after, $each, $lower, $upper, $need) {
                $all = null;
                foreach ($some as $id) {
                    $one = $this->query($connection, $id, $filters, $since, $until)
                        ->where('id', '>=', $lower)
                        ->when($upper !== null, fn (Builder $q) => $q->where('id', '<', $upper))
                        ->when($after !== null, fn (Builder $q) => $q->where('id', '>', $after))
                        ->orderByDesc('id')
                        ->limit(min($need, $each ?? $need))
                        ->select('id')
                        ->toBase();
                    $all = $all === null ? $one : $all->unionAll($one);
                }

                return $all === null ? [] : DB::connection($connection)->query()->fromSub($all, 'newest')->orderByDesc('id')->limit($need)->pluck('id');
            })->sortDesc()->take($need);

            return $found->isEmpty() ? collect() : LogEntry::on($connection)->whereKey($found->values()->all())->orderByDesc('id')->get()->toBase();
        };

        if ($after === null && ($filters['q'] !== null || $filters['level'] !== null)) {
            return LogTextSearch::newest($connection, fn (int $lower, int $upper, int $need) => $page($lower, $upper, $need), $limit, $before, $floor);
        }

        return [$page($floor, $before, $limit), null];
    }

    /**
     * @param  Filters  $filters
     * @return Builder<LogEntry>
     */
    private function query(string $connection, int $machineId, array $filters, ?int $since, ?int $until): Builder
    {
        return LogEntry::on($connection)
            ->where('machine_id', $machineId)
            ->when($filters['service'], fn (Builder $q, string $service) => $q->where('service', $service))
            ->when($filters['level'], fn (Builder $q, string $level) => $q->whereIn('level', $level === 'error' ? ['error'] : ['error', 'warn']))
            ->when($since !== null, fn (Builder $q) => $q->where('logged_at', '>=', $since))
            ->when($until !== null, fn (Builder $q) => $q->where('logged_at', '<', $until))
            ->when($filters['q'], fn (Builder $q, string $text) => $q->whereLike('message', '%'.addcslashes($text, '%_\\').'%'));
    }

    /**
     * @param  EloquentCollection<int, Machine>  $machines
     * @return list<array{int, string}>
     */
    private function thatLogged(string $connection, EloquentCollection $machines): array
    {
        if ($machines->count() > self::MANY_MACHINES) {
            return array_values(DB::connection($connection)->table('log_counts')
                ->whereIntegerInRaw('machine_id', $machines->modelKeys())
                ->where('minute', '>=', now()->subDay()->getTimestampMs())
                ->distinct()
                ->get(['machine_id', 'service'])
                ->map(fn (object $row) => [(int) (get_object_vars($row)['machine_id'] ?? 0), (string) (get_object_vars($row)['service'] ?? '')])
                ->all());
        }

        return array_values($machines->flatMap(fn (Machine $machine) => array_map(
            fn (string $service) => [$machine->id, $service],
            $this->loggedServices($connection, $machine->id),
        ))->all());
    }

    /** @return list<string> */
    private function loggedServices(string $connection, int $machineId): array
    {
        $rows = DB::connection($connection)->select(
            'with recursive found(service, depth) as (
                select min(service), 1 from log_entries where machine_id = ?
                union all
                select (select min(service) from log_entries where machine_id = ? and service > found.service), depth + 1
                from found where found.service is not null and depth < 500
            )
            select service from found where service is not null',
            [$machineId, $machineId],
        );

        return array_values(array_map(fn (object $row) => (string) (get_object_vars($row)['service'] ?? ''), $rows));
    }

    /**
     * @param  EloquentCollection<int, Machine>  $machines
     * @return list<array{machineId: int, name: string, label: string, app: string}>
     */
    private function services(EloquentCollection $machines, ?string $connection): array
    {
        $services = [];

        foreach ($machines as $machine) {
            foreach ($machine->inventory['services'] ?? [] as $service) {
                if (is_array($service) && is_string($service['name'] ?? null) && preg_match('/^(docker|systemd):/', (string) ($service['key'] ?? '')) === 1) {
                    $services["{$machine->id}|{$service['name']}"] = [$machine->id, $service['name']];
                }
            }
        }

        foreach ($connection === null ? [] : $this->thatLogged($connection, $machines) as [$machineId, $service]) {
            $services["{$machineId}|{$service}"] = [$machineId, $service];
        }

        $list = array_map(fn (array $s) => [
            'machineId' => $s[0],
            'name' => $s[1],
            'label' => StatusReport::friendlyName($s[1]),
            'app' => Scope::app($s[1]),
        ], array_values($services));

        usort($list, fn (array $a, array $b) => [$a['machineId'], $a['label']] <=> [$b['machineId'], $b['label']]);

        return $list;
    }

    /**
     * @param  EloquentCollection<int, Machine>  $machines
     * @param  Filters  $filters
     * @return array<string, mixed>
     */
    private function overview(Workspace $workspace, string $connection, EloquentCollection $machines, array $filters): array
    {
        $overview = new LogOverview($connection, array_values($machines->map(fn (Machine $machine) => $machine->id)->all()));

        return $overview->read(
            $this->window($workspace, $overview, $filters),
            $filters['machine'],
            $filters['service'],
            compare: $filters['range'] !== null && self::RANGES[$filters['range']] * 2 <= $workspace->logRetentionDays() * 1440,
        );
    }

    /**
     * The same counts, as the frozen Classic page draws them.
     *
     * @param  EloquentCollection<int, Machine>  $machines
     * @param  Filters  $filters
     * @return array{bucketMinutes: int, buckets: list<array{at: int, lines: int, warn: int, error: int}>}
     */
    private function histogram(Workspace $workspace, string $connection, EloquentCollection $machines, array $filters): array
    {
        $overview = new LogOverview($connection, $this->picked($machines, ['machine' => null] + $filters));
        $chart = $overview->chart($this->window($workspace, $overview, $filters), $filters['machine'], $filters['service']);
        $shown = match ($filters['level']) {
            'error' => ['error'],
            'warn' => ['error', 'warn'],
            default => LogEntry::LEVELS,
        };

        return [
            'bucketMinutes' => max(1, intdiv($chart['step'], 60)),
            'buckets' => array_map(fn (int $at, int $i) => [
                'at' => $at * 1000,
                'lines' => array_sum(array_map(fn (string $level) => $chart['levels'][$level][$i], $shown)),
                'warn' => $filters['level'] === 'error' ? 0 : $chart['levels']['warn'][$i],
                'error' => $chart['levels']['error'][$i],
            ], $chart['at'], array_keys($chart['at'])),
        ];
    }

    /**
     * The same time as the lines, as the charts have it.
     *
     * @param  Filters  $filters
     */
    private function window(Workspace $workspace, LogOverview $overview, array $filters): Window
    {
        if ($filters['range'] !== null) {
            return Window::last($filters['range']);
        }
        $now = now()->getTimestamp();
        try {
            return Window::between($filters['from'] ?? max($overview->since() ?? 0, $now - $workspace->logRetentionDays() * 86400, $now - Window::LONGEST), $filters['to'] ?? $now + 1);
        } catch (ExploreError) {
            return Window::last('5m');
        }
    }

    /**
     * @param  EloquentCollection<int, Machine>  $machines
     * @param  Filters  $filters
     * @return array{groups: list<array<string, mixed>>, read: int, more: bool}
     */
    private function groups(string $connection, EloquentCollection $machines, array $filters): array
    {
        $each = max(25, intdiv(LogGroups::LINES * 2, max(1, count($this->logging($connection, $machines, $filters)))));
        [$lines, $searchedTo] = $this->newest($connection, $machines, $filters, LogGroups::LINES + 1, each: $each);

        return [
            'groups' => LogGroups::of($lines->take(LogGroups::LINES)),
            'read' => min(LogGroups::LINES, $lines->count()),
            'more' => $searchedTo !== null || $lines->count() > LogGroups::LINES,
        ];
    }

    /**
     * Nothing, when a workspace's own log database can't be reached.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T|null
     */
    private function answering(Workspace $workspace, Closure $read): mixed
    {
        try {
            return $read();
        } catch (QueryException|PDOException $e) {
            $this->unreachable($workspace, $e);

            return null;
        }
    }

    private function answered(Workspace $workspace): void
    {
        if (WorkspaceLogStore::query()->where('workspace_id', $workspace->id)->where('status', '!=', 'ok')->exists()) {
            LogStore::markOk($workspace);
        }
    }

    /** @return array{external: bool, status: string, error: string|null} */
    private function unreachable(Workspace $workspace, QueryException|PDOException $e): array
    {
        if (! LogStore::isExternal($workspace)) {
            throw $e;
        }
        LogStore::markUnreachable($workspace, $e);

        return ['external' => true, 'status' => 'unreachable', 'error' => LogStore::reason($e)];
    }

    private function unavailable(Workspace $workspace, QueryException|PDOException $e): JsonResponse
    {
        $this->unreachable($workspace, $e);

        return response()->json(['message' => 'Can’t reach your log database right now. Try again in a minute.'], 503);
    }
}
