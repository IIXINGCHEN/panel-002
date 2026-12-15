<?php

namespace App\Support\Push;

use App\Models\Workspace;

/**
 * Sample alerts for trying phone notifications in the ServerOS app: worded the way the real ones
 * will be, about this workspace's own machines, and opening its own pages when tapped.
 */
final class TestPushes
{
    /** @return list<array{key: string, message: array{title: string, body: string, path: string, thread: string}}> */
    public static function for(Workspace $workspace): array
    {
        $machine = $workspace->machines()->orderBy('name')->first(['id', 'name']);
        $name = $machine === null ? 'web-01' : $machine->name;
        $machinePath = self::path($workspace, $machine === null ? '/machines' : '/machines/'.$machine->id);
        $machineThread = 'machine:'.($machine === null ? 'sample' : $machine->id);

        $samples = [
            'offline' => new PushMessage(
                __('Machine offline'),
                __(':machine in :workspace stopped reporting 5 minutes ago.', ['machine' => $name, 'workspace' => $workspace->name]),
                $machinePath,
                $machineThread,
            ),
            'deploy' => new PushMessage(
                __('Deploy failed'),
                __(':app on :machine: the build step failed.', ['app' => 'api', 'machine' => $name]),
                $machinePath,
                $machineThread,
            ),
            'backup' => new PushMessage(
                __('Backup failed'),
                __('The nightly backup on :machine didn’t finish.', ['machine' => $name]),
                self::path($workspace, '/backups'),
                'backups',
            ),
            'approval' => new PushMessage(
                __('Approval needed'),
                __('A fix on :machine is waiting for your approval.', ['machine' => $name]),
                self::path($workspace, '/fixes'),
                'fixes',
            ),
            'signin' => new PushMessage(
                __('New sign-in'),
                __('Your account signed in on a new device.'),
                self::path($workspace, '/settings/security'),
                'account',
            ),
        ];

        return array_map(
            fn (string $key, PushMessage $message) => ['key' => $key, 'message' => $message->toArray()],
            array_keys($samples),
            array_values($samples),
        );
    }

    /** The workspace page's path on its dashboard host, without the host. */
    private static function path(Workspace $workspace, string $path): string
    {
        $url = $workspace->url($path);
        $query = parse_url($url, PHP_URL_QUERY);

        return (parse_url($url, PHP_URL_PATH) ?: '/').(is_string($query) && $query !== '' ? '?'.$query : '');
    }
}
