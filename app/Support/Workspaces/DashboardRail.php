<?php

namespace App\Support\Workspaces;

use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\Request;

/**
 * The side rail on the new dashboard: every machine in the workspace as one small square, so
 * which are up and which need a look shows on every page. Only for people on the new dashboard,
 * and only on a workspace's pages.
 */
final class DashboardRail
{
    /** Squares beyond this are counted, not drawn. */
    public const int LIMIT = 40;

    /** @return array{machines: list<array{id: int, name: string, state: string}>, more: int}|null */
    public static function for(Request $request): ?array
    {
        $workspace = $request->route('workspace');
        $user = $request->user();

        if (! $request->routeIs('workspace.*') || ! $workspace instanceof Workspace || ! $user instanceof User || $user->dashboard_design !== 'new') {
            return null;
        }

        // Agent machines live on the Agents side, as on Services.
        $machines = $workspace->countedMachines()
            ->orderBy('name')
            ->limit(self::LIMIT)
            ->get(['id', 'name', 'uid', 'last_seen_at', 'disconnected_at', 'reboot_required', 'restarts']);
        $total = $machines->count() < self::LIMIT ? $machines->count() : $workspace->countedMachines()->count();

        return [
            'machines' => array_values($machines->map(fn (Machine $machine) => [
                'id' => $machine->id,
                'name' => $machine->name,
                'state' => self::state($machine),
            ])->all()),
            'more' => $total - $machines->count(),
        ];
    }

    /** waiting: not connected yet; offline; restart: up, but updates wait on a reboot; online. */
    public static function state(Machine $machine): string
    {
        return match (true) {
            $machine->uid === null => 'waiting',
            ! $machine->isOnline() => 'offline',
            $machine->needsReboot() => 'restart',
            default => 'online',
        };
    }
}
