<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * A machine's own history, for its History tab: every deploy, patch, change, access and backup on
 * it, newest first, from the workspace's record. Kept as long as the record is (a year).
 */
class MachineHistoryController extends Controller
{
    public const int PAGE = 40;

    /**
     * What each filter on the tab holds. A pattern ending in "." or "_" is a prefix; any other is
     * one action.
     *
     * @var array<string, list<string>>
     */
    public const array KINDS = [
        'deploys' => ['service.deploy', 'service.deploy_done', 'service.deploy_failed', 'service.rollback', 'app.'],
        'updates' => ['machine.update', 'machine.update_done', 'machine.update_failed', 'machine.cves_fixed', 'machine.packages_add', 'updates.', 'machine.daemon_update', 'machine.daemon_updated', 'daemon.'],
        'changes' => [
            'machine.firewall', 'machine.environment', 'machine.rename', 'machine.metadata', 'machine.policy', 'machine.traffic', 'machine.tunnel',
            'machine.tailnet_', 'machine.log_', 'machine.reboot', 'machine.restart_services', 'machine.docker_', 'machine.disk_clean', 'machine.disk_clean_schedule', 'machine.maintenance', 'machine.server_', 'machine.snapshot_',
            'service.start', 'service.stop', 'service.restart', 'service.reload', 'service.adopt', 'service.repair', 'service.image_update',
            'service.clone', 'service.hide', 'service.unhide', 'service.rename', 'service.remove', 'file.', 'console.command',
        ],
        'access' => ['machine.ssh_access.', 'console.unlock'],
        'backups' => ['backup.', 'backups.'],
    ];

    public function index(Request $request, Workspace $workspace, Machine $machine): JsonResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);
        $data = $request->validate([
            'kind' => ['nullable', Rule::in(array_keys(self::KINDS))],
            'before' => ['nullable', 'integer', 'min:1'],
        ]);

        $entries = Activity::query()
            ->where('workspace_id', $workspace->id)
            ->where('machine_id', $machine->id)
            ->when($data['kind'] ?? null, fn (Builder $q, string $kind) => self::scope($q, self::KINDS[$kind]))
            ->when($data['before'] ?? null, fn (Builder $q, int|string $id) => $q->where('id', '<', (int) $id))
            ->with(['user:id,name,email,avatar_path'])
            ->orderByDesc('id')
            ->limit(self::PAGE + 1)
            ->get();

        $details = Gate::allows('manageMachines', $workspace);

        return response()->json([
            'entries' => $entries->take(self::PAGE)->map(fn (Activity $a) => [
                'id' => $a->id,
                'at' => $a->created_at->toIso8601String(),
                'user' => ($actor = ActivityLine::actor($a)) === null ? null : ['name' => $actor['name'], 'avatar' => $actor['avatar'], 'support' => $actor['support']],
                'action' => $a->action,
                'via' => ActivityController::via($a),
                ...ActivityLine::describe($a, $details),
            ])->values(),
            'hasMore' => $entries->count() > self::PAGE,
            'keepDays' => $workspace->activityRetentionDays(),
            'canExport' => Gate::allows('manageSettings', $workspace),
        ]);
    }

    /**
     * @param  Builder<Activity>  $query
     * @param  list<string>  $patterns
     */
    private static function scope(Builder $query, array $patterns): void
    {
        $query->where(function (Builder $q) use ($patterns) {
            foreach ($patterns as $pattern) {
                str_ends_with($pattern, '.') || str_ends_with($pattern, '_')
                    ? $q->orWhereRaw('substr(action, 1, ?) = ?', [strlen($pattern), $pattern])
                    : $q->orWhere('action', $pattern);
            }
        });
    }
}
