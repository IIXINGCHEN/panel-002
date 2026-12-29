<?php

namespace App\Http\Controllers;

use App\Http\Resources\MachineResource;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\ServiceGroup;
use App\Models\Workspace;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\AppDeploys;
use App\Support\Deploys\AppReleases;
use App\Support\Imports\Imports;
use App\Support\ServiceTemplates\ServiceTemplateCatalog;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ServiceController extends Controller
{
    public function index(Workspace $workspace, ServiceTemplateCatalog $templates): Response
    {
        // ServerOS's agent machines live on the Agents side.
        $machines = $workspace->countedMachines()->orderBy('name')->get();
        AppReleases::preload($machines);
        $machineIds = $machines->modelKeys();

        return Inertia::render('workspace/Services', [
            'workspace' => $workspace->toPageProps($machines->count()),
            'services' => $machines->flatMap(function (Machine $machine) {
                $stats = $machine->serviceStatsNow();

                return collect(AppReleases::visible($machine))
                    ->filter(fn (array $service) => isset($service['key']))
                    ->map(fn (array $service) => [
                        ...$service,
                        'machine' => ['id' => $machine->id, 'name' => $machine->name],
                        'stat' => $stats[$service['key']] ?? null,
                    ]);
            })->values(),
            'groups' => $machineIds === [] ? [] : ServiceGroup::query()->whereIn('machine_id', $machineIds)->orderBy('name')->get()
                ->map(fn (ServiceGroup $group) => [...$group->toPageProps(), 'machineId' => $group->machine_id]),
            'machines' => $machines->map(fn (Machine $machine) => [
                'id' => $machine->id,
                'name' => $machine->name,
                'connection' => MachineResource::connection($machine),
                'provider' => $machine->provider ?: null,
                'iconUrl' => $machine->iconUrl(),
                'lastSeen' => $machine->last_seen_at?->diffForHumans(['short' => true]),
                'scanned' => $machine->inventory !== null,
                'scannedAt' => $machine->inventory['scanned_at'] ?? null,
                'memoryBytes' => is_numeric($machine->facts['memory_bytes'] ?? null) ? (int) $machine->facts['memory_bytes'] : null,
            ]),
            'deploys' => $machineIds === [] ? [] : self::deploys($machineIds)->map(fn (DaemonJob $job) => [
                'id' => $job->id,
                'machineId' => $job->machine_id,
                'service' => $job->service,
                'state' => $job->state,
                'phase' => $job->phase,
                'progress' => $job->progress,
                'createdAt' => $job->created_at?->toIso8601String(),
                'removed' => AppDeploys::removed($machines->firstOrFail('id', $job->machine_id), $job),
            ])->values(),
            'adopts' => $machineIds === [] ? [] : self::adopts($machineIds)->map(fn (DaemonJob $job) => [
                'id' => $job->id,
                'machineId' => $job->machine_id,
                'service' => $job->service,
                'state' => $job->state,
                'error' => is_array($job->error) ? Arr::only($job->error, ['message', 'next_step']) : null,
            ])->values(),
            'templates' => fn () => $templates->toPageProps(),
            'importSetup' => Inertia::optional(fn () => Gate::allows('manageSettings', $workspace) ? Imports::setup($workspace) : null),
            'deployEnabled' => (bool) config('daemon.commands_enabled') && filled(config('daemon.gateway_internal_url')),
        ]);
    }

    /**
     * The same deploys a machine's page lists while a service builds: ones
     * still moving, and ones started in the last ten minutes. Nothing
     * older than the deploy timeout can still be moving, which keeps the read
     * on the (machine_id, created_at) index, and a moving one with no update
     * in ten minutes is stuck (its machine went away), so it's left out.
     *
     * @param  array<int, int|string>  $machineIds
     * @return Collection<int, DaemonJob>
     */
    private static function deploys(array $machineIds): Collection
    {
        $jobs = fn () => DaemonJob::query()
            ->whereIn('machine_id', $machineIds)
            ->where('kind', 'deploy')
            ->where('created_at', '>=', now()->subSeconds(DaemonJobQueue::DEPLOY_TIMEOUT_SECS));
        $moving = ['queued', 'accepted', 'running'];

        // Moving ones are fetched apart, so a busy workspace's finished deploys can't push them out.
        return $jobs()->whereIn('state', $moving)->where('updated_at', '>=', now()->subMinutes(DaemonJob::STALE_AFTER_MINUTES))->get()
            ->concat($jobs()->whereNotIn('state', $moving)->where('created_at', '>=', now()->subMinutes(10))->latest()->limit(50)->get())
            ->sortByDesc('created_at');
    }

    /**
     * @param  array<int, int|string>  $machineIds
     * @return Collection<int, DaemonJob>
     */
    private static function adopts(array $machineIds): Collection
    {
        return DaemonJob::query()
            ->whereIn('machine_id', $machineIds)
            ->where('kind', 'adopt')
            ->where('created_at', '>=', now()->subMinutes(DaemonJob::STALE_AFTER_MINUTES))
            ->latest()
            ->limit(50)
            ->get();
    }
}
