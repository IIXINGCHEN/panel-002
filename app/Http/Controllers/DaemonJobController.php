<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Audit\Audited;
use App\Support\Audit\NotAudited;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\AppDeploys;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

class DaemonJobController extends Controller
{
    #[NotAudited('Reads one job log for the dialog')]
    public function show(Workspace $workspace, Machine $machine, DaemonJob $job): JsonResponse
    {
        abort_unless($machine->workspace_id === $workspace->id && $job->machine_id === $machine->id, 404);
        $seesConsole = Gate::allows('manageMachines', $workspace);
        abort_if($job->kind === 'service_exec' && ! $seesConsole, 404);
        abort_if(in_array($job->kind, DaemonJob::PRIVATE_KINDS, true), 404);

        $job->setRelation('machine', $machine);

        return response()->json($job->toPageProps($seesConsole, true));
    }

    #[Audited]
    public function retry(Request $request, Workspace $workspace, Machine $machine, DaemonJob $job, DaemonJobQueue $queue): JsonResponse
    {
        $this->authorizeJob($workspace, $machine, $job);

        if (! $job->isRetryable()) {
            return response()->json(['error' => 'This deploy was sent before ServerOS kept deploy settings, so it can’t be retried. Deploy it again from the library.'], 422);
        }
        if ($job->isActive() && ! $job->isStale()) {
            return response()->json(['error' => 'This deploy is still running.'], 409);
        }
        // Another deploy of the app that's still going (even quietly) keeps it busy.
        if (is_string($job->service) && ($busy = AppDeploys::busy($machine, $job->service, $job->id)) !== null) {
            return response()->json(['error' => "{$job->service} is deploying now. Wait for it to finish first.", 'jobId' => $busy->id], 409);
        }
        if (($reason = $queue->unavailable($machine, $job->kind)) !== null) {
            return response()->json(['error' => $reason], 409);
        }

        if ($job->isActive()) {
            $queue->stopWaiting($job);
        }

        try {
            $retry = $queue->retry($job, $request->user());
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 503);
        }

        return response()->json(['jobId' => $retry->id, 'state' => 'queued'], 202);
    }

    #[Audited]
    public function abandon(Workspace $workspace, Machine $machine, DaemonJob $job, DaemonJobQueue $queue): JsonResponse
    {
        $this->authorizeJob($workspace, $machine, $job);

        if (! $job->isActive()) {
            return response()->json(['error' => 'This job has already finished.'], 409);
        }

        $queue->stopWaiting($job);
        Activity::record($workspace, 'job.abandon', $job->service ?? $machine->name, $machine, meta: ['kind' => $job->kind]);

        return response()->json(['jobId' => $job->id, 'state' => $job->state]);
    }

    private function authorizeJob(Workspace $workspace, Machine $machine, DaemonJob $job): void
    {
        abort_unless($machine->workspace_id === $workspace->id && $job->machine_id === $machine->id, 404);
        Gate::authorize('manageMachines', $workspace);
    }
}
