<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\Audit\NotAudited;
use App\Support\DaemonJobQueue;
use App\Support\Machines\AutoClean;
use App\Support\Machines\DiskGrowth;
use App\Support\Machines\DiskUsage;
use App\Support\Machines\MachinePolicies;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use RuntimeException;

/** Where a machine's disk space went, and clearing what's safe to clear. */
class MachineDiskUsageController extends Controller
{
    /** The names `disk_clean` knows, besides Docker's images and build cache. */
    private const array WHAT = ['packages', 'journal', 'old_logs', 'crash_dumps', 'container_logs'];

    private const array KINDS = ['disk_usage', 'disk_clean'];

    /** The last scan, so the tab opens with an answer. */
    public function latest(Request $request, Workspace $workspace, Machine $machine): JsonResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);
        $path = $this->disk($request, $machine);
        $scan = DiskUsage::latest($machine, $path);

        return response()->json([
            'scan' => $scan === null ? null : DiskUsage::report($scan),
            // Something was cleared since, by itself or with the tab closed.
            'outdated' => $scan !== null && DiskUsage::cleanedSince($machine, $scan),
            'scanning' => DiskUsage::running($machine, 'disk_usage', $path)?->id,
            'cleaning' => DiskUsage::running($machine, 'disk_clean')?->id,
            'growth' => DiskGrowth::for($machine, $path),
            'auto' => AutoClean::present($machine),
        ]);
    }

    #[NotAudited('A read-only scan of the disk')]
    public function store(Request $request, Workspace $workspace, Machine $machine, DaemonJobQueue $queue): JsonResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);
        $path = $this->disk($request, $machine);

        if (($reason = DiskUsage::unavailable($machine)) !== null) {
            return response()->json(['error' => $reason], 409);
        }
        if (($running = DiskUsage::running($machine, 'disk_usage', $path)) !== null) {
            return response()->json(DiskUsage::present($running), 202);
        }

        try {
            $job = $queue->queue($machine, $request->user(), 'disk_usage', ['type' => 'disk_usage', ...($path === '/' ? [] : ['path' => $path])], null, DiskUsage::TIMEOUT);
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 503);
        }

        return response()->json(DiskUsage::present($job), 202);
    }

    #[Audited]
    public function clean(Request $request, Workspace $workspace, Machine $machine, DaemonJobQueue $queue): JsonResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);
        $data = $request->validate([
            'what' => ['array', 'max:10'],
            'what.*' => ['string', Rule::in(self::WHAT)],
            'images' => ['array', 'max:500'],
            'images.*' => ['string', 'regex:/^sha256:[a-f0-9]{64}$/'],
            'build_cache' => ['boolean'],
        ]);
        $what = array_values(array_unique($data['what'] ?? []));
        $images = array_values(array_unique($data['images'] ?? []));
        $cache = (bool) ($data['build_cache'] ?? false);
        if ($what === [] && $images === [] && ! $cache) {
            return response()->json(['error' => __('Pick something to clear first.')], 422);
        }
        if (($images !== [] || $cache) && ! MachinePolicies::for($machine)->docker_cleanup) {
            return response()->json(['error' => __(MachinePolicies::KEEPS_DOCKER)], 409);
        }
        if (! DaemonJobQueue::canCleanDisk($machine)) {
            return response()->json(['error' => __('Its ServerOS daemon is too old to free up space for you. Update it from the machine’s page first.')], 409);
        }
        if (($reason = $queue->unavailable($machine)) !== null) {
            return response()->json(['error' => $reason], 409);
        }
        if (($running = DiskUsage::running($machine, 'disk_clean')) !== null) {
            AuditContext::nothingChanged();

            return response()->json(DiskUsage::presentClean($running), 202);
        }

        try {
            $job = $queue->queue($machine, $request->user(), 'disk_clean', ['type' => 'disk_clean', 'what' => $what, 'images' => $images, 'build_cache' => $cache], null, DiskUsage::CLEAN_TIMEOUT);
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 503);
        }
        Activity::record($workspace, 'machine.disk_clean', $machine->name, $machine, $request->user(), [
            'what' => [...($cache ? ['build_cache'] : []), ...($images !== [] ? ['images'] : []), ...$what],
        ]);

        return response()->json(DiskUsage::presentClean($job), 202);
    }

    /** Whether it's cleared by itself, and when. */
    #[Audited]
    public function schedule(Request $request, Workspace $workspace, Machine $machine): JsonResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);
        $when = $request->validate(['when' => ['required', 'string', Rule::in(AutoClean::SCHEDULES)]])['when'];

        if ($when !== 'off' && ! DaemonJobQueue::canCleanDisk($machine)) {
            return response()->json(['error' => __('Its ServerOS daemon is too old to free up space for you. Update it from the machine’s page first.')], 409);
        }
        if ($when === $machine->disk_clean_schedule) {
            AuditContext::nothingChanged();
        } else {
            $machine->forceFill(['disk_clean_schedule' => $when])->save();
            Activity::record($workspace, 'machine.disk_clean_schedule', $machine->name, $machine, $request->user(), ['when' => $when]);
        }

        return response()->json(AutoClean::present($machine));
    }

    public function show(Workspace $workspace, Machine $machine, DaemonJob $job): JsonResponse
    {
        abort_unless($machine->workspace_id === $workspace->id && $job->machine_id === $machine->id && in_array($job->kind, self::KINDS, true), 404);
        Gate::authorize('manageMachines', $workspace);

        return response()->json($job->kind === 'disk_clean' ? DiskUsage::presentClean($job) : DiskUsage::report($job));
    }

    /** Which of the machine's disks they're looking at: its main one, unless they picked another. */
    private function disk(Request $request, Machine $machine): string
    {
        $data = $request->validate(['path' => ['nullable', 'string', Rule::in(['/', ...array_column($machine->volumes(), 'mount')])]]);

        return $data['path'] ?? '/';
    }
}
