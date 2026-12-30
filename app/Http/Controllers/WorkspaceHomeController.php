<?php

namespace App\Http\Controllers;

use App\Http\Resources\MachineResource;
use App\Models\Activity;
use App\Models\AgentFix;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\DaemonJob;
use App\Models\IntegrationIncident;
use App\Models\Machine;
use App\Models\MachinePackageUpdate;
use App\Models\MachineVulnerability;
use App\Models\Monitor;
use App\Models\Project;
use App\Models\ProjectNode;
use App\Models\Vulnerability;
use App\Models\WorkflowRun;
use App\Models\Workspace;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\Deploys\AppDeploys;
use App\Support\Deploys\AppReleases;
use App\Support\Deploys\ServiceLabels;
use App\Support\Edition;
use App\Support\Extensions\Extensions;
use App\Support\Health\WorkspaceHealth;
use App\Support\Licensing\SupportAsk;
use App\Support\Mobile\NativeApp;
use App\Support\Projects\Placement;
use App\Support\Projects\ProjectFacts;
use App\Support\Projects\ProjectIcons;
use App\Support\Updates\PanelUpdates;
use App\Support\Workflows\AgentRuns;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * @phpstan-type HomeIssue array{id: string, severity: string, title: string, detail: string, brief: string, href: string, action: string, since: string|null, machineId: int|null, ask: string|null, dismissible: bool, linked?: array{key: string, url: string}|null}
 * @phpstan-type InfraService array{key: string, name: string, logo: string, icon: string|null}
 * @phpstan-type InfraMachine array{id: int, name: string, provider: string|null, region: string|null, environment: string, connection: string, cpu: int|null, memory: int|null, disk: int|null, services: list<InfraService>, total: int, running: int, failing: int, securityUpdates: int, updatesChecked: bool, lastBackupAt: string|null}
 * @phpstan-type Security array{package: string|null, severity: string|null, cves: int, exploited: int, machines: list<array{id: int, name: string}>, affected: int, critical: int, high: int, updates: int, checkedAt: string|null}
 */
class WorkspaceHomeController extends Controller
{
    private const int BUSIEST = 5;

    private const int GRAPH_MACHINES = 3;

    private const int GRAPH_SOURCES = 2;

    private const int GRAPH_DESTINATIONS = 3;

    private const int BACKUP_LOOKBACK_DAYS = 14;

    /** Machines and services the new dashboard's Home draws; past these they're counted. */
    private const int INFRA_MACHINES = 48;

    private const int INFRA_SERVICES = 6;

    /** Projects on the new dashboard's Home; the rest are on the Projects page. */
    private const int PROJECTS = 6;

    public function __invoke(Request $request, Workspace $workspace, WorkspaceHealth $health): Response|RedirectResponse
    {
        // The welcome steps are for a browser. In the app they wait, and Home's setup guide says what's next.
        if ($workspace->onboarded_at === null && $workspace->owner_id === $request->user()->id && ! NativeApp::is($request)) {
            return to_route('workspace.welcome.show', ['workspace' => $workspace->slug]);
        }

        // ServerOS's agent machines live on the Agents side.
        $machines = $workspace->countedMachines()->orderBy('name')->get();
        AppReleases::preload($machines);

        $monitors = null;
        $monitorsOf = function () use (&$monitors, $workspace, $machines): Collection {
            if ($monitors !== null) {
                return $monitors;
            }
            $byId = $machines->keyBy('id');
            $monitors = $workspace->monitors()->get();
            $missingIds = $monitors
                ->pluck('machine_id')
                ->filter(fn ($id) => $id !== null && ! $byId->has($id))
                ->unique()
                ->values();

            if ($missingIds->isNotEmpty()) {
                $byId = $byId->union(
                    Machine::query()->whereIn('id', $missingIds)->get()->keyBy('id'),
                );
            }

            foreach ($monitors as $monitor) {
                $monitor->setRelation('machine', $monitor->machine_id === null ? null : $byId->get($monitor->machine_id));
            }

            return $monitors;
        };

        /** @var Collection<int, Backup>|null $recentBackups */
        $recentBackups = null;
        $recentBackupsOf = function () use (&$recentBackups, $machines): Collection {
            if ($recentBackups !== null) {
                return $recentBackups;
            }
            $ids = $machines->modelKeys();
            if ($ids === []) {
                /** @var Collection<int, Backup> $empty */
                $empty = new Collection;

                return $recentBackups = $empty;
            }

            return $recentBackups = Backup::query()
                ->whereIn('machine_id', $ids)
                ->whereIn('state', ['succeeded', 'failed'])
                ->where('created_at', '>=', now()->subDays(self::BACKUP_LOOKBACK_DAYS))
                ->orderByDesc('id')
                ->get(['id', 'machine_id', 'state', 'error', 'finished_at', 'created_at']);
        };

        $security = null;
        $securityOf = function () use (&$security, $machines): array {
            return $security ??= $this->security($machines);
        };
        $issues = null;
        $issuesOf = function () use (&$issues, $workspace, $machines, $health, $securityOf, $monitorsOf, $recentBackupsOf): array {
            return $issues ??= $this->issues($workspace, $machines, $health, $securityOf(), $monitorsOf(), $recentBackupsOf());
        };

        return Inertia::render('workspace/Home', [
            'workspace' => $workspace->toPageProps($machines->count()),
            'overview' => fn () => $this->overview($machines, $monitorsOf(), $issuesOf()),
            'issues' => $issuesOf,
            'recentDeploys' => fn () => $this->recentDeploys($machines),
            'busiest' => fn () => $this->busiest($machines),
            // The new dashboard opens on everything you run: the projects, then each machine and the services on it.
            'projects' => fn () => $request->user()->dashboard_design !== null ? $this->projects($workspace) : null,
            'infra' => fn () => $request->user()->dashboard_design !== null ? $this->infra($machines) : null,
            'security' => $securityOf,
            'backups' => fn () => $this->backups($machines, $recentBackupsOf()),
            'panelUpdate' => Edition::installAdmin($request->user(), $workspace) ? PanelUpdates::notice() : null,
            'supportAsk' => SupportAsk::for($workspace, $request->user(), $machines->count()),
            ...app(Extensions::class)->pagePropsFor('workspace/Home', $request, $workspace),
        ]);
    }

    /**
     * @param  Collection<int, Machine>  $machines
     * @return list<array<string, mixed>>
     */
    private function recentDeploys(Collection $machines): array
    {
        if ($machines->isEmpty()) {
            return [];
        }

        $byId = $machines->keyBy('id');

        $jobs = DaemonJob::query()
            ->whereIn('machine_id', $machines->modelKeys())
            ->whereIn('kind', DaemonJob::LONG_KINDS)
            ->whereNotNull('service')
            ->with('user:id,name')
            ->latest()
            ->orderByDesc('id')
            ->limit(5)
            ->get(['id', 'machine_id', 'user_id', 'impersonation_session_id', 'kind', 'service', 'state', 'held', 'phase', 'progress', 'trigger', 'command', 'created_at', 'updated_at']);

        // Check the same specs as the Deploys tab, in one query for up to five apps.
        $candidates = null;
        foreach ($jobs->unique(fn (DaemonJob $job) => [$job->machine_id, $job->service]) as $job) {
            $query = AppDeploys::currentCandidates($byId[$job->machine_id], (string) $job->service)
                ->select(['machine_id', 'service', 'command']);
            $candidates = $candidates === null ? $query : $candidates->unionAll($query);
        }

        $apps = [];
        foreach ($candidates?->get() ?? [] as $candidate) {
            if (AppDeploys::isApp($candidate->command['job'] ?? null)) {
                $apps[$candidate->machine_id][$candidate->service] = true;
            }
        }

        return array_values($jobs->map(function (DaemonJob $job) use ($byId, $apps): array {
            $machine = $byId[$job->machine_id];
            $app = (string) $job->service;
            $serviceKey = null;
            if (isset($apps[$machine->id][$app])) {
                $container = AppReleases::find($machine, $app) ?? Placement::containers($machine, $app)[0] ?? null;
                $serviceKey = $container === null ? "app:{$app}" : AppReleases::routeKey($machine, $container);
            }

            return [
                'id' => $job->id,
                'name' => $machine->service_labels['app:'.$job->service] ?? $job->service,
                'machine' => $machine->name,
                'kind' => $job->kind,
                'state' => $job->isStale() ? 'stale' : $job->state,
                'trigger' => AppDeploys::trigger($job),
                'by' => $job->startedByName(),
                'createdAt' => $job->created_at?->toIso8601String(),
                'machineId' => $machine->id,
                'serviceKey' => $serviceKey,
                'phase' => $job->phase,
                'progress' => $job->progress,
            ];
        })->all());
    }

    /**
     * @param  Collection<int, Machine>  $machines
     * @param  Collection<int, Monitor>  $monitors
     * @param  list<HomeIssue>  $issues
     * @return array{machines: int, online: int, offline: list<string>, connecting: int, services: int, running: int, serviceProblems: int, monitors: int, monitorsDown: int, uptime: float|null, averageCpu: int|null, reporting: int}
     */
    private function overview(Collection $machines, Collection $monitors, array $issues): array
    {
        $connections = $machines->mapWithKeys(fn (Machine $machine) => [$machine->id => MachineResource::connection($machine)]);
        $offline = $machines->filter(fn (Machine $machine) => $connections[$machine->id] === 'offline');
        $reporting = $machines->filter(fn (Machine $machine) => $machine->cpu_percent !== null && $machine->isReporting());
        $watched = $monitors->where('paused', false);

        return [
            'machines' => $machines->count(),
            'online' => $connections->filter(fn (string $connection) => in_array($connection, ['online', 'degraded', 'demo'], true))->count(),
            'offline' => array_values($offline->map(fn (Machine $machine) => $machine->name)->all()),
            'connecting' => $connections->filter(fn (string $connection) => $connection === 'connecting')->count(),
            'services' => (int) $machines->sum('services_count'),
            // What ran on a machine that has gone quiet is from before: it isn't counted as running.
            'running' => (int) $machines->reject(fn (Machine $machine) => $connections[$machine->id] === 'offline')->sum(fn (Machine $machine) => count(array_filter(
                is_array($machine->inventory['services'] ?? null) ? $machine->inventory['services'] : [],
                fn ($service) => is_array($service) && ($service['status'] ?? null) === 'running' && ! ServiceLabels::isHidden($machine, $service),
            ))),
            'serviceProblems' => count(array_filter($issues, fn (array $issue) => preg_match('/^service-\d+-.+-(loop|down|repair)$/', $issue['id']) === 1)),
            'monitors' => $monitors->count(),
            'monitorsDown' => $watched->where('status', 'down')->count(),
            'uptime' => $this->uptime($watched),
            'averageCpu' => $reporting->isEmpty() ? null : (int) round((float) $reporting->avg('cpu_percent')),
            'reporting' => $reporting->count(),
        ];
    }

    /**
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

        return $checks === 0 ? null : round($ok / $checks * 100, 3);
    }

    /**
     * The newest projects as they are in their first environment (Production), the way the Projects page has them.
     *
     * @return array{list: list<array<string, mixed>>, more: int}
     */
    private function projects(Workspace $workspace): array
    {
        $projects = $workspace->projects()
            ->with(['environments', 'nodes.machine'])
            ->latest()
            ->orderByDesc('id')
            ->limit(self::PROJECTS)
            ->get();
        $facts = app(ProjectFacts::class);
        $known = $facts->nodes($projects->flatMap(fn (Project $project) => $project->nodes)->values());

        return [
            'list' => array_values($projects->map(function (Project $project) use ($workspace, $facts, $known): array {
                $first = $project->environments->first();
                $nodes = $project->nodes
                    ->filter(fn (ProjectNode $node) => $first === null || ($node->environment_id ?? $first->id) === $first->id)
                    ->values();

                return [
                    'uid' => $project->uid,
                    'name' => $project->name,
                    'projectIcon' => ProjectIcons::url($project->setRelation('workspace', $workspace)),
                    ...$facts->summary($nodes, $known),
                ];
            })->all()),
            'more' => $projects->count() < self::PROJECTS ? 0 : max(0, $workspace->projects()->count() - self::PROJECTS),
        ];
    }

    /**
     * Every machine with how it's doing and what runs on it, problems first on each.
     *
     * @param  Collection<int, Machine>  $machines
     * @return array{machines: list<InfraMachine>, more: int}
     */
    private function infra(Collection $machines): array
    {
        $shownMachines = $machines->take(self::INFRA_MACHINES);
        $securityUpdates = MachinePackageUpdate::query()
            ->whereIn('machine_id', $shownMachines->modelKeys())
            ->where('security', true)
            ->selectRaw('machine_id, count(*) as waiting')
            ->groupBy('machine_id')
            ->pluck('waiting', 'machine_id');
        $rank = ['failed' => 0, 'restarting' => 0, 'running' => 1];

        $shown = $shownMachines->map(function (Machine $machine) use ($rank, $securityUpdates): array {
            $reporting = $machine->isReporting();
            $memoryBytes = is_numeric($machine->facts['memory_bytes'] ?? null) ? (int) $machine->facts['memory_bytes'] : 0;
            $services = collect(AppReleases::visible($machine))
                ->filter(fn (array $service) => is_string($service['key'] ?? null) && ! ($service['hidden'] ?? false))
                ->sortBy(fn (array $service) => [$rank[$service['status'] ?? ''] ?? 2, self::infraName($service)])
                ->values();

            return [
                'id' => $machine->id,
                'name' => $machine->name,
                'provider' => $machine->provider,
                'region' => $machine->region,
                'environment' => $machine->environment->value,
                'connection' => MachineResource::connection($machine),
                'cpu' => $reporting && $machine->cpu_percent !== null ? (int) round((float) $machine->cpu_percent) : null,
                'memory' => $reporting && $machine->memory_used_mb !== null && $memoryBytes > 0
                    ? (int) min(100, round($machine->memory_used_mb * 1048576 / $memoryBytes * 100))
                    : null,
                'disk' => $machine->fullestDisk(),
                'services' => array_values($services->take(self::INFRA_SERVICES)->map(fn (array $service) => [
                    'key' => (string) $service['key'],
                    'name' => self::infraName($service),
                    'logo' => is_string($service['details']['image'] ?? null) ? $service['details']['image'] : (string) ($service['name'] ?? $service['key']),
                    'icon' => is_string($service['icon'] ?? null) ? $service['icon'] : null,
                ])->all()),
                'total' => $services->count(),
                'running' => $services->where('status', 'running')->count(),
                'failing' => $services->whereIn('status', ['failed', 'restarting'])->count(),
                'securityUpdates' => (int) ($securityUpdates[$machine->id] ?? 0),
                'updatesChecked' => $machine->updates_checked_at !== null,
                'lastBackupAt' => $machine->last_backup_at?->toIso8601String(),
            ];
        });

        return [
            'machines' => array_values($shown->all()),
            'more' => max(0, $machines->count() - self::INFRA_MACHINES),
        ];
    }

    /**
     * A service's name as the Services page shows it: its label, its app, or the compose
     * project ServerOS deployed it as, before the container's own name.
     *
     * @param  array<string, mixed>  $service
     */
    private static function infraName(array $service): string
    {
        foreach (['label', 'app', 'found'] as $field) {
            if (is_string($service[$field] ?? null) && $service[$field] !== '') {
                return $service[$field];
            }
        }
        $project = $service['details']['compose_project'] ?? null;
        if (is_string($project) && str_starts_with($project, 'serveros-') && strlen($project) > 9) {
            return substr($project, 9);
        }

        return ltrim((string) ($service['name'] ?? $service['key'] ?? ''), '/');
    }

    /**
     * @param  Collection<int, Machine>  $machines
     * @return list<array{id: int, name: string, cpu: int}>
     */
    private function busiest(Collection $machines): array
    {
        return array_values($machines
            ->filter(fn (Machine $machine) => $machine->cpu_percent !== null && $machine->isReporting())
            ->sortBy([['cpu_percent', 'desc'], ['name', 'asc']])
            ->take(self::BUSIEST)
            ->map(fn (Machine $machine) => ['id' => $machine->id, 'name' => $machine->name, 'cpu' => (int) round((float) $machine->cpu_percent)])
            ->all());
    }

    /**
     * @param  Collection<int, Machine>  $machines
     * @return Security
     */
    private function security(Collection $machines): array
    {
        $ids = $machines->modelKeys();
        if ($ids === []) {
            return [
                'package' => null,
                'severity' => null,
                'cves' => 0,
                'exploited' => 0,
                'machines' => [],
                'affected' => 0,
                'critical' => 0,
                'high' => 0,
                'updates' => 0,
                'checkedAt' => null,
            ];
        }

        $findings = MachineVulnerability::query()->whereIn('machine_id', $ids)->whereNull('resolved_at')->with('vulnerability')->get();
        $updates = MachinePackageUpdate::query()->whereIn('machine_id', $ids)->where('security', true)->get(['machine_id', 'name']);
        $vulnerabilities = $findings->pluck('vulnerability')->unique('id');
        $order = array_flip(Vulnerability::SEVERITIES);

        $package = $severity = null;
        $cves = $exploited = 0;
        $affected = collect();
        if ($findings->isNotEmpty()) {
            $worst = $findings->groupBy('source')
                ->map(function (BaseCollection $group, string $source) use ($order) {
                    /** @var BaseCollection<int, Vulnerability> $found */
                    $found = $group->pluck('vulnerability')->unique('id');
                    $level = (int) $found->min(fn (Vulnerability $v) => $order[$v->severity] ?? 9);

                    return [
                        'package' => $source,
                        'rank' => (int) $found->min(fn (Vulnerability $v) => $v->rank()),
                        'severity' => Vulnerability::SEVERITIES[$level] ?? 'unknown',
                        'cves' => $found->filter(fn (Vulnerability $v) => ($order[$v->severity] ?? 9) === $level)->count(),
                        'exploited' => $found->where('exploited', true)->count(),
                        'machines' => $group->pluck('machine_id')->unique()->sort()->values(),
                    ];
                })
                ->sortBy(fn (array $p) => [$p['rank'], -$p['cves'], -$p['machines']->count(), $p['package']])
                ->first();
            ['package' => $package, 'severity' => $severity, 'cves' => $cves, 'exploited' => $exploited, 'machines' => $affected] = $worst;
        } elseif ($updates->isNotEmpty()) {
            $most = $updates->groupBy('name')
                ->sortBy(fn (BaseCollection $rows, string $name) => [-$rows->pluck('machine_id')->unique()->count(), $name])
                ->keys()->first();
            $package = (string) $most;
            $affected = $updates->where('name', $package)->pluck('machine_id')->unique()->sort()->values();
        }

        $shown = $package === null
            ? $machines->take(self::GRAPH_MACHINES)
            : $affected->take(self::GRAPH_MACHINES)->map(fn (int $id) => $machines->find($id))->filter();

        return [
            'package' => $package,
            'severity' => $severity,
            'cves' => $cves,
            'exploited' => $exploited,
            'machines' => array_values($shown->map(fn (Machine $machine) => ['id' => $machine->id, 'name' => $machine->name])->all()),
            'affected' => $affected->count(),
            'critical' => $vulnerabilities->where('severity', 'critical')->count(),
            'high' => $vulnerabilities->where('severity', 'high')->count(),
            'updates' => $updates->count(),
            'checkedAt' => $machines->max('updates_checked_at')?->toIso8601String(),
        ];
    }

    /**
     * @param  Collection<int, Machine>  $machines
     * @param  Collection<int, Backup>  $recentBackups
     * @return array{machines: int, covered: int, failed: int, schedule: string|null, lastRunAt: string|null, sources: list<array{id: int, name: string, database: bool, failed: bool}>, destinations: list<array{id: int, name: string, logo: string|null}>}
     */
    private function backups(Collection $machines, Collection $recentBackups): array
    {
        $ids = $machines->modelKeys();
        if ($ids === []) {
            return [
                'machines' => 0,
                'covered' => 0,
                'failed' => 0,
                'schedule' => null,
                'lastRunAt' => null,
                'sources' => [],
                'destinations' => [],
            ];
        }

        $covered = $machines->filter(fn (Machine $machine) => $machine->backup_destination_id !== null && $machine->backup_schedule !== 'off');
        $failed = $recentBackups->unique('machine_id')->where('state', 'failed')->pluck('machine_id');
        $runs = Backup::query()->whereIn('machine_id', $ids)->whereNotIn('trigger', ['pre-restore', 'pre-deploy']);
        $lastRun = (clone $runs)->where('trigger', 'scheduled')->latest()->value('created_at') ?? $runs->latest()->value('created_at');
        $used = $covered->countBy('backup_destination_id');

        return [
            'machines' => $machines->count(),
            'covered' => $covered->count(),
            'failed' => $failed->count(),
            'schedule' => collect(['daily', 'weekly'])
                ->filter(fn (string $schedule) => $covered->contains('backup_schedule', $schedule))
                ->sortByDesc(fn (string $schedule) => $covered->where('backup_schedule', $schedule)->count())
                ->first(),
            'lastRunAt' => $lastRun === null ? null : CarbonImmutable::parse($lastRun)->toIso8601String(),
            'sources' => array_values($covered
                ->sortBy(fn (Machine $machine) => [$failed->contains($machine->id) ? 0 : 1, $machine->name])
                ->take(self::GRAPH_SOURCES)
                ->map(fn (Machine $machine) => [
                    'id' => $machine->id,
                    'name' => $machine->name,
                    'database' => self::onlyDatabases($machine),
                    'failed' => $failed->contains($machine->id),
                ])->all()),
            'destinations' => $used->isEmpty() ? [] : array_values(BackupDestination::query()->whereIn('id', $used->keys())->with('machine')->get()
                ->sortBy(fn (BackupDestination $destination) => [-$used[$destination->id], $destination->name])
                ->take(self::GRAPH_DESTINATIONS)
                ->map(fn (BackupDestination $destination) => [
                    'id' => $destination->id,
                    'name' => $destination->name,
                    'logo' => self::destinationLogo($destination),
                ])->all()),
        ];
    }

    private static function onlyDatabases(Machine $machine): bool
    {
        $services = $machine->backupableServices();

        return $services !== [] && collect($services)->every(fn (array $service) => ($service['kind'] ?? null) === 'database');
    }

    private static function destinationLogo(BackupDestination $destination): ?string
    {
        if ($destination->type !== 's3') {
            return $destination->machine?->provider;
        }
        $host = (string) (parse_url((string) ($destination->settings['endpoint'] ?? ''), PHP_URL_HOST) ?: ($destination->settings['endpoint'] ?? ''));

        return $host === '' ? null : implode('.', array_slice(explode('.', $host), -2));
    }

    /**
     * @param  Collection<int, Machine>  $machines
     * @param  Security  $security
     * @param  Collection<int, Monitor>  $monitors
     * @param  Collection<int, Backup>  $recentBackups
     * @return list<HomeIssue>
     */
    private function issues(Workspace $workspace, Collection $machines, WorkspaceHealth $health, array $security, Collection $monitors, Collection $recentBackups): array
    {
        $issues = [];
        if ($security['package'] !== null && (in_array($security['severity'], Vulnerability::ALERTING, true) || $security['exploited'] > 0)) {
            $issues[] = $this->securityIssue($workspace, $security);
        }

        $fixes = AgentFix::query()->where('workspace_id', $workspace->id)->where('state', 'needs_approval')
            ->latest()->limit(20)->get(['id', 'title']);
        if ($fixes->isNotEmpty()) {
            $title = $fixes->first()->title;
            $issues[] = [
                'id' => 'fixes-waiting',
                'severity' => WorkspaceHealth::WARNING,
                'title' => $fixes->count() === 1
                    ? $this->t('A fix needs your approval')
                    : $this->t(':count fixes need your approval', ['count' => $fixes->count()]),
                'detail' => $title ?? $this->t('An agent found a fix and is waiting for you to approve it.'),
                'brief' => $title ?? $this->t('An agent found a fix and is waiting for you to approve it.'),
                'href' => route('workspace.fixes.index', ['workspace' => $workspace->slug, 'fix' => $fixes->first()->id]),
                'action' => $this->t('Review'),
                'since' => null,
                'machineId' => null,
                'ask' => null,
                'dismissible' => false,
            ];
        }

        $asks = WorkflowRun::query()->whereIn('workflow_id', $workspace->workflows()->select('id'))->where('state', AgentRuns::STATE)
            ->with('workflow:id,name')->latest('id')->limit(20)->get();
        if ($asks->isNotEmpty()) {
            $first = $asks->first();
            $detail = $this->t(':agent wants to run :workflow.', ['agent' => AgentRuns::of($first)['name'] ?? $this->t('An agent'), 'workflow' => $first->workflow->name]);
            $issues[] = [
                'id' => 'agent-runs-waiting',
                'severity' => WorkspaceHealth::WARNING,
                'title' => $asks->count() === 1
                    ? $this->t('An agent is waiting for your approval')
                    : $this->t(':count agent runs need your approval', ['count' => $asks->count()]),
                'detail' => $detail,
                'brief' => $detail,
                'href' => route('workspace.workflows.show', ['workspace' => $workspace->slug, 'workflow' => $first->workflow_id, 'run' => $first->id]),
                'action' => $this->t('Review'),
                'since' => null,
                'machineId' => null,
                'ask' => null,
                'dismissible' => false,
            ];
        }

        $monitorsById = $monitors->keyBy('id');
        $healthIssues = $health->issues($workspace, $machines, $monitors, $recentBackups);
        $linked = $healthIssues === [] ? collect() : IntegrationIncident::query()->whereNotNull('open_key')->whereNotNull('external_url')
            ->whereHas('integration', fn ($q) => $q->where('workspace_id', $workspace->id))
            ->get()->mapWithKeys(fn (IntegrationIncident $i) => [(string) $i->open_key => $i->link()]);
        foreach ($healthIssues as $issue) {
            $source = preg_match('/^(monitor|machine)-(\d+)-(down|offline)$/', $issue['id'], $m) === 1 ? "{$m[1]}:{$m[2]}" : null;
            $issues[] = [
                ...$issue,
                'brief' => $this->brief($issue, $machines, $monitorsById),
                'href' => $workspace->url($issue['href']),
                'dismissible' => true,
                'linked' => $source === null ? null : $linked->get($source),
            ];
        }

        $rank = [WorkspaceHealth::CRITICAL => 0, WorkspaceHealth::WARNING => 1, WorkspaceHealth::NOTICE => 2];
        usort($issues, fn (array $a, array $b) => ($rank[$a['severity']] ?? 3) <=> ($rank[$b['severity']] ?? 3));

        return $issues;
    }

    /**
     * @param  Security  $security
     * @return HomeIssue
     */
    private function securityIssue(Workspace $workspace, array $security): array
    {
        $cves = $security['cves'];
        $title = $cves === 1
            ? $this->t('1 :severity CVE in :package', ['severity' => $security['severity'], 'package' => $security['package']])
            : $this->t(':count :severity CVEs in :package', ['count' => $cves, 'severity' => $security['severity'], 'package' => $security['package']]);
        $exploited = match (true) {
            $security['exploited'] === 1 => $this->t('One is being exploited.'),
            $security['exploited'] > 1 => $this->t(':count are being exploited.', ['count' => $security['exploited']]),
            default => null,
        };
        $brief = trim($exploited.' '.$this->updatesWaiting($security['updates']));
        $fix = $security['affected'] === 1 && isset($security['machines'][0])
            ? $this->t('The fix is ready to install on :machine.', ['machine' => $security['machines'][0]['name']])
            : $this->t('The fix is ready to install on :count machines.', ['count' => $security['affected']]);

        return [
            'id' => 'security-'.$security['package'],
            'severity' => WorkspaceHealth::WARNING,
            'title' => $title,
            'detail' => trim($exploited.' '.$fix),
            'brief' => $brief,
            'href' => route('workspace.updates.index', ['workspace' => $workspace->slug, 'package' => $security['package']]),
            'action' => $this->t('Review'),
            'since' => null,
            'machineId' => null,
            'ask' => null,
            'dismissible' => false,
        ];
    }

    private function updatesWaiting(int $updates): ?string
    {
        return match (true) {
            $updates === 1 => $this->t('1 security update is waiting.'),
            $updates > 1 => $this->t(':count security updates are waiting.', ['count' => $updates]),
            default => null,
        };
    }

    /**
     * @param  array{id: string, detail: string, since: string|null}  $issue
     * @param  Collection<int, Machine>  $machines
     * @param  BaseCollection<int, Monitor>  $monitors
     */
    private function brief(array $issue, Collection $machines, BaseCollection $monitors): string
    {
        $since = $issue['since'] === null ? null : CarbonImmutable::parse($issue['since']);
        preg_match('/^(machine|monitor|service)-(\d+)-/', $issue['id'], $match);
        $kind = $match[1] ?? null;
        $id = isset($match[2]) ? (int) $match[2] : null;

        if ($kind === 'machine' && str_ends_with($issue['id'], '-offline') && $since !== null) {
            return $this->t('Its daemon stopped answering :time.', ['time' => $since->diffForHumans()]);
        }
        if ($kind === 'machine' && str_ends_with($issue['id'], '-memory') && ($machine = $machines->find($id)) !== null) {
            return $this->t(':used of :total in use.', [
                'used' => WorkspaceHealth::bytes((int) $machine->memory_used_mb * 1048576),
                'total' => WorkspaceHealth::bytes((int) ($machine->facts['memory_bytes'] ?? 0)),
            ]);
        }
        if ($kind === 'monitor') {
            $monitor = $monitors->get($id);
            if ($monitor instanceof Monitor && str_ends_with($issue['id'], '-down')) {
                $error = $monitor->last_error ?? $this->t('Checks are failing.');

                return $since === null ? $error : $this->t(':error Down for :time.', ['error' => $error, 'time' => $since->diffForHumans(syntax: CarbonInterface::DIFF_ABSOLUTE)]);
            }
            if ($monitor instanceof Monitor && $monitor->ssl_expires_at !== null && str_ends_with($issue['id'], '-certificate')) {
                return $monitor->ssl_expires_at->isPast()
                    ? $this->t('It expired on :date.', ['date' => $monitor->ssl_expires_at->format('j M')])
                    : $this->t('It expires on :date.', ['date' => $monitor->ssl_expires_at->format('j M')]);
            }
        }
        if ($kind === 'service' && str_ends_with($issue['id'], '-down') && $since !== null) {
            return $this->t('It stopped :time.', ['time' => $since->diffForHumans()]);
        }

        return preg_split('/(?<=[.!?])\s+/u', $issue['detail'], 2)[0] ?? $issue['detail'];
    }

    /**
     * @param  array<string, string|int>  $replace
     */
    private function t(string $text, array $replace = []): string
    {
        return is_string($line = __($text, $replace)) ? $line : $text;
    }

    #[Audited]
    public function dismiss(Request $request, Workspace $workspace, WorkspaceHealth $health): RedirectResponse
    {
        Gate::authorize('manageMachines', $workspace);

        $ids = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['string', 'max:300'],
        ])['ids'];

        $marked = $health->dismiss($workspace, $ids);
        if ($marked > 0) {
            Activity::record($workspace, 'issues.dismiss', $marked === 1 ? '1 item' : "{$marked} items");
        } else {
            AuditContext::nothingChanged();
        }

        return back();
    }
}
