<?php

namespace App\Http\Controllers;

use App\Models\DaemonJob;
use App\Models\Workspace;
use App\Support\Deploys\AppDeploys;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Every deploy and rollback across the workspace's machines, newest first.
 * Each app's own page keeps its full history; this is the recent ones in
 * one place.
 */
class DeploymentController extends Controller
{
    public const int LIMIT = 100;

    public function index(Workspace $workspace): Response
    {
        // ServerOS's agent machines live on the Agents side, as on Services.
        $jobs = DaemonJob::query()
            ->whereIn('machine_id', $workspace->countedMachines()->select('id'))
            ->whereIn('kind', DaemonJob::LONG_KINDS)
            ->whereNotNull('service')
            // daemon_version is what a failed deploy's explanation reads.
            ->with(['user:id,name', 'machine:id,name,daemon_version,service_labels'])
            ->latest()
            ->limit(self::LIMIT)
            ->get();

        return Inertia::render('workspace/Deployments', [
            'workspace' => $workspace->toPageProps(),
            'deploys' => $jobs->map(fn (DaemonJob $job) => [
                ...AppDeploys::row($job),
                'machine' => ['id' => $job->machine->id, 'name' => $job->machine->name],
                'service' => (string) $job->service,
                'name' => $job->machine->service_labels['app:'.$job->service] ?? (string) $job->service,
            ])->values(),
            'limit' => self::LIMIT,
        ]);
    }
}
