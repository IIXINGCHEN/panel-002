<?php

namespace App\Support\Workspaces;

use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\Request;

/**
 * The machines count in the new dashboard's top bar: the state of each machine in the workspace,
 * so how many are up shows on every page. Not for people still on the original
 * dashboard, and only on a workspace's pages.
 */
final class DashboardRail
{
    /** Machines beyond this are counted, without their state. */
    public const int LIMIT = 40;

    /** @return array{machines: list<array{id: int, name: string, state: string}>, more: int}|null */
    public static function for(Request $request): ?array
    {
        $workspace = $request->route('workspace');
        $user = $request->user();

        if (! $request->routeIs('workspace.*') || ! $workspace instanceof Workspace || ! $user instanceof User || $user->dashboard_design === null) {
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
