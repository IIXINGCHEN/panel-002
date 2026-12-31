<?php

namespace App\Support\Deploys;

use App\Models\DaemonJob;
use App\Models\Machine;
use App\Support\Projects\Placement;
use Illuminate\Database\Eloquent\Collection;

/** The latest deploys on some machines, as Home and the phone's widgets list them. */
final class RecentDeploys
{
    /**
     * @param  Collection<int, Machine>  $machines
     * @return list<array{id: string, name: string, machine: string, kind: string, state: string, trigger: string, by: string|null, createdAt: string|null, machineId: int, serviceKey: string|null, phase: string|null, progress: int|null}>
     */
    public static function of(Collection $machines, int $limit = 5): array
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
            ->limit($limit)
            ->get(['id', 'machine_id', 'user_id', 'impersonation_session_id', 'kind', 'service', 'state', 'held', 'phase', 'progress', 'trigger', 'command', 'created_at', 'updated_at']);

        // Check the same specs as the Deploys tab, in one query for all of them.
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
}
