<?php

namespace App\Http\Controllers;

use App\Http\Resources\MachineResource;
use App\Models\Activity;
use App\Models\Backup;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\MachineSample;
use App\Models\MaintenanceWindow;
use App\Models\ProjectNode;
use App\Models\ServiceGroup;
use App\Models\Workspace;
use App\Support\Admin\Impersonation;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\ConsoleLock;
use App\Support\DaemonJobQueue;
use App\Support\Extensions\Extensions;
use App\Support\Files\FileJobs;
use App\Support\Firewall;
use App\Support\Health\WorkspaceHealth;
use App\Support\Imports\Installs;
use App\Support\Integrations\Servers\CloudServers;
use App\Support\Integrations\Tailscale\TailscaleDevices;
use App\Support\Machines\MachineMoves;
use App\Support\Machines\MachinePolicies;
use App\Support\Machines\PackageUpdates;
use App\Support\Machines\Readme\MachineReadmes;
use App\Support\Machines\SshAccess;
use App\Support\SavedViews\SavedViews;
use App\Support\ScheduledTasks;
use App\Support\ServiceTemplates\ServiceTemplateCatalog;
use App\Support\Tags\Tags;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class MachineController extends Controller
{
    private const RANGES = ['1h' => 3600, '6h' => 21600, '24h' => 86400, '7d' => 604800, '30d' => 2592000];

    public function index(Request $request, Workspace $workspace): Response
    {
        // ServerOS's agent machines live on the Agents side.
        $machines = $workspace->countedMachines()->with('tags')->orderBy('name')->get();
        MachineResource::preload($machines);

        return Inertia::render('workspace/Machines', [
            'workspace' => $workspace->toPageProps($machines->count()),
            'machines' => array_map(
                fn (array $machine) => [...$machine, 'inventory' => MachineResource::listInventory($machine['inventory'])],
                MachineResource::collection($machines)->resolve(),
            ),
            'tags' => Tags::forPage($workspace),
            ...SavedViews::props($request, $workspace, 'machines'),
            'fleetStatus' => ['live' => (bool) $workspace->fleetStatusPage?->live()],
        ]);
    }

    public function show(Request $request, Workspace $workspace, Machine $machine, ServiceTemplateCatalog $templates, ConsoleLock $console, MachineReadmes $readmes): Response
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);

        $tab = $request->route('tab');
        $user = $request->user();
        $defaultTab = $tab === null && MachineReadmes::opensFirst($machine, $user) ? 'readme' : 'overview';
        $onReadme = $tab === 'readme' || $defaultTab === 'readme';
        if ($onReadme && ! Impersonation::active($request)) {
            MachineReadmes::seen($machine, $user);
        }
        $readme = fn () => $readmes->page($machine, $user);

        $range = array_key_exists((string) $request->query('range'), self::RANGES)
            ? (string) $request->query('range')
            : '24h';
        $seesConsole = Gate::allows('manageMachines', $workspace);

        return Inertia::render('workspace/MachineShow', [
            'workspace' => $workspace->toPageProps(),
            'machine' => [
                ...(new MachineResource($machine))->resolve(),
                'firewall' => Firewall::view($machine),
                'serviceStats' => (object) $machine->serviceStatsNow(),
                'otherProcesses' => $machine->otherProcessesNow(),
                'plannedMaintenance' => MaintenanceWindow::query()
                    ->where('machine_id', $machine->id)
                    ->whereIn('state', ['scheduled', 'active'])
                    ->with('creator:id,name')
                    ->orderBy('starts_at')
                    ->limit(10)
                    ->get()
                    ->map(fn (MaintenanceWindow $w) => $w->toCard())
                    ->all(),
            ],
            'recent' => fn () => MachineSample::history($machine, 3600),
            'day' => fn () => MachineSample::history($machine, self::RANGES['24h']),
            'live' => fn () => $this->live($machine),
            'traffic' => fn () => MachineSample::monthTraffic($machine),
            'overview' => fn () => $this->overview($machine),
            'range' => $range,
            'history' => Inertia::optional(fn () => MachineSample::history($machine, self::RANGES[$range])),
            'scheduled' => fn () => ScheduledTasks::for($machine),
            'issues' => fn () => app(WorkspaceHealth::class)->forMachine($machine),
            'defaultTab' => $defaultTab,
            'readme' => $onReadme ? $readme : Inertia::optional($readme),
            'access' => fn () => SshAccess::view($workspace, $machine, $request->user()),
            'cloudServer' => fn () => $seesConsole ? CloudServers::machineProps($machine) : null,
            'dockerCleanup' => fn () => MachinePolicies::for($machine)->docker_cleanup,
            'diskReport' => fn () => [
                'ready' => $ready = DaemonJobQueue::canCleanDisk($machine),
                'update' => ! $ready && DaemonJobQueue::cleanDiskReleased(),
            ],
            'tailnet' => fn () => $seesConsole ? TailscaleDevices::machineProps($machine) : null,
            'importPlatform' => fn () => Gate::allows('manageSettings', $workspace) ? Installs::on($machine) : null,
            'serviceGroups' => fn () => $machine->serviceGroups()->orderBy('name')->get()
                ->map(fn (ServiceGroup $group) => $group->toPageProps())
                ->all(),
            'templates' => Inertia::defer(fn () => $templates->toPageProps($machine)),
            'deployEnabled' => (bool) config('daemon.commands_enabled') && filled(config('daemon.gateway_internal_url')),
            'deployWorkflows' => fn () => [
                'available' => $workspace->hasAutomations(),
                'count' => $workspace->workflows()->whereIn('trigger', ['webhook', 'deploy.finished'])->count(),
            ],
            'jobs' => fn () => $this->recentJobs($machine, $seesConsole),
            'files' => fn () => [
                'places' => FileJobs::places($machine),
                'maxWrite' => FileJobs::MAX_WRITE_BYTES,
                'maxRead' => FileJobs::MAX_READ_BYTES,
            ],
            'consoleLock' => fn () => [
                'twoFactorEnabled' => ! $console->requiresSetup($request->user()),
                'authenticator' => $request->user()->hasEnabledTwoFactorAuthentication(),
                'passkey' => $console->passkeyWorks($request->user()),
                'unlockedUntil' => $console->unlockedUntil()?->toIso8601String(),
                'minutes' => ConsoleLock::MINUTES,
            ],
        ]);
    }

    /**
     * The twenty newest jobs, without their logs. Succeeded release logs are
     * most of the page, and nothing reads them until a log is opened.
     *
     * @return list<array<string, mixed>>
     */
    private function recentJobs(Machine $machine, bool $seesConsole): array
    {
        $jobs = DaemonJob::query()
            ->where('machine_id', $machine->id)
            ->whereNotIn('kind', ['discover', ...DaemonJob::PRIVATE_KINDS])
            ->latest()
            ->limit(20)
            ->get([
                'id', 'machine_id', 'kind', 'service', 'command', 'state', 'phase', 'progress',
                'result', 'error', 'held', 'created_at', 'updated_at',
            ]);

        $jobs->each(fn (DaemonJob $job) => $job->setRelation('machine', $machine));

        $withLog = $jobs->filter(function (DaemonJob $job) use ($seesConsole) {
            if ($job->kind === 'service_exec') {
                return $seesConsole;
            }

            return in_array($job->state, ['failed', 'timed_out', 'refused'], true);
        });

        if ($withLog->isNotEmpty()) {
            $logs = DaemonJob::query()->whereKey($withLog->modelKeys())->get(['id', 'log'])->keyBy('id');
            foreach ($withLog as $job) {
                $job->setAttribute('log', $logs->get($job->id)->log ?? []);
            }
        }

        return array_values($jobs
            ->map(fn (DaemonJob $job) => $job->toPageProps($seesConsole, $job->kind === 'service_exec'))
            ->all());
    }

    /** @return array<string, mixed> */
    private function overview(Machine $machine): array
    {
        $backups = Backup::query()
            ->where('machine_id', $machine->id)
            ->with(['machine', 'destination'])
            ->latest('id')
            ->limit(20)
            ->get();

        return [
            'projects' => ProjectNode::query()->where('machine_id', $machine->id)->distinct()->count('project_id'),
            'updates' => [
                'count' => $machine->updates_count,
                'security' => $machine->security_updates_count,
                'checkedAt' => $machine->updates_checked_at?->toIso8601String(),
                'rebootRequired' => $machine->needsReboot(),
                'packages' => array_slice(PackageUpdates::sorted($packages = PackageUpdates::stored($machine)), 0, 200),
                ...PackageUpdates::plan($machine, $packages),
            ],
            'backup' => [
                'schedule' => $machine->backup_schedule,
                'destination' => $machine->backupDestination?->name,
            ],
            'backups' => $backups->map(fn (Backup $backup) => $backup->toPageProps())->all(),
        ];
    }

    /** @return array{cpu: int|null, memoryMb: int|null, load: list<float>|null, processes: int|null, networkIn: int|null, networkOut: int|null, at: string|null, last: array{at: string, cpu: int|null, memoryMb: int|null}|null} */
    private function live(Machine $machine): array
    {
        $now = $machine->isReporting();
        $readAt = $machine->readingAt();

        return [
            'cpu' => $now ? $machine->cpu_percent : null,
            'memoryMb' => $now ? $machine->memory_used_mb : null,
            'load' => ! $now || $machine->load_1 === null || $machine->load_5 === null || $machine->load_15 === null
                ? null
                : [$machine->load_1, $machine->load_5, $machine->load_15],
            'processes' => $now ? $machine->processes : null,
            'networkIn' => $now ? $machine->net_rx_rate : null,
            'networkOut' => $now ? $machine->net_tx_rate : null,
            'at' => $machine->telemetry_ts === null ? null : CarbonImmutable::createFromTimestamp($machine->telemetry_ts)->toIso8601String(),
            'last' => $now || $readAt === null ? null : [
                'at' => $readAt->toIso8601String(),
                'cpu' => $machine->cpu_percent,
                'memoryMb' => $machine->memory_used_mb,
            ],
        ];
    }

    #[Audited]
    public function destroy(Request $request, Workspace $workspace, Machine $machine, Extensions $extensions): RedirectResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);
        if (($moving = MachineMoves::blocksRemoval($machine)) !== null) {
            AuditContext::nothingChanged();
            Inertia::flash('toast', ['type' => 'error', 'message' => $moving]);

            return back();
        }

        $name = $machine->name;
        $rented = $extensions->isRented($machine);
        // The dialog that warns about the server says so. The classic dashboard's promises it keeps running.
        if ($rented && ! $request->boolean('server')) {
            AuditContext::nothingChanged();
            Inertia::flash('toast', ['type' => 'error', 'message' => __(':name runs on a server you rent here. Delete that server instead: it goes for good, with everything on it.', ['name' => $name])]);

            return back();
        }

        Activity::record($workspace, 'machine.remove', $name);
        $machine->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => $rented ? __('Deleted :name and its server.', ['name' => $name]) : "Removed {$name}."]);

        return to_route('workspace.machines.index', $workspace->slug);
    }
}
