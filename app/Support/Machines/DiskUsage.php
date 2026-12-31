<?php

namespace App\Support\Machines;

use App\Mcp\McpContext;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Support\DaemonJobQueue;
use App\Support\Health\WorkspaceHealth;

final class DiskUsage
{
    public const TIMEOUT = 180;

    public const CLEAN_TIMEOUT = 900;

    public static function unavailable(Machine $machine): ?string
    {
        if (! DaemonJobQueue::canScanDisk($machine)) {
            return 'Its ServerOS daemon is too old to say what’s using the disk. Update it from the machine’s page first.';
        }

        return app(DaemonJobQueue::class)->unavailable($machine);
    }

    /** The last scan of that disk that worked. A folder an assistant looked into isn't one. */
    public static function latest(Machine $machine, string $path = '/'): ?DaemonJob
    {
        return DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'disk_usage')
            ->where('state', 'succeeded')->where('result->path', $path)->latest()->first();
    }

    public static function cleanedSince(Machine $machine, DaemonJob $scan): bool
    {
        return DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'disk_clean')
            ->where('state', 'succeeded')->where('finished_at', '>=', $scan->finished_at)->exists();
    }

    /** One still going, of that disk or a clean-up. */
    public static function running(Machine $machine, string $kind, ?string $path = null): ?DaemonJob
    {
        return DaemonJob::query()->where('machine_id', $machine->id)->where('kind', $kind)
            ->whereIn('state', ['queued', 'accepted', 'running'])->latest()->limit(5)->get()
            ->first(fn (DaemonJob $job) => ! $job->isStale() && ($path === null || ($job->command['job']['path'] ?? '/') === $path));
    }

    /**
     * The scan with everything the Storage tab shows. An assistant gets
     * present(), without the hundreds of folders.
     *
     * @return array<string, mixed>
     */
    public static function report(DaemonJob $job): array
    {
        return [...self::present($job), 'report' => is_array($job->result) ? DiskReport::from($job->machine, $job->result) : null];
    }

    /**
     * The report without its hundreds of folders, for an assistant: the space
     * by type and by app, and what's safe to clear. Null for one folder's
     * scan, and for a daemon that can't tell yet.
     *
     * @return array<string, mixed>|null
     */
    public static function space(DaemonJob $job): ?array
    {
        $result = is_array($job->result) ? $job->result : [];
        if (! in_array($result['path'] ?? null, ['/', ...array_column($job->machine->volumes(), 'mount')], true)
            || ($report = DiskReport::from($job->machine, $result)) === null) {
            return null;
        }

        return [
            'parts' => $report['parts'],
            'apps' => array_map(fn (array $app) => array_intersect_key($app, array_flip(['name', 'kind', 'path', 'running', 'bytes', 'data', 'images', 'written', 'logs'])), array_slice($report['apps'], 0, 20)),
            'clear' => array_map(fn (array $row) => array_diff_key($row, ['ids' => true]), $report['clear']),
            'held' => $report['held'],
        ];
    }

    /** @return array<string, mixed> */
    public static function presentClean(DaemonJob $job): array
    {
        $result = is_array($job->result) ? $job->result : [];
        $list = fn (string $key) => array_values(array_filter(is_array($result[$key] ?? null) ? $result[$key] : [], 'is_array'));

        return [
            'jobId' => $job->id,
            'state' => $job->isStale() ? 'stale' : $job->state,
            'finished' => in_array($job->state, McpContext::FINISHED, true),
            'error' => $job->error,
            'freed' => is_int($result['freed'] ?? null) ? $result['freed'] : null,
            'done' => array_map(fn (array $row) => ['what' => (string) ($row['what'] ?? ''), 'bytes' => (int) ($row['bytes'] ?? 0)], $list('done')),
            'skipped' => array_map(fn (array $row) => ['what' => (string) ($row['what'] ?? ''), 'reason' => (string) ($row['reason'] ?? '')], $list('skipped')),
        ];
    }

    /** @return array<string, mixed> */
    public static function present(DaemonJob $job): array
    {
        $result = is_array($job->result) ? $job->result : [];
        $dirs = array_values(array_filter(
            is_array($result['dirs'] ?? null) ? $result['dirs'] : [],
            fn ($dir) => is_array($dir) && is_string($dir['path'] ?? null) && is_int($dir['bytes'] ?? null),
        ));
        $docker = array_values(array_filter(is_array($result['docker'] ?? null) ? $result['docker'] : [], 'is_array'));

        return [
            'jobId' => $job->id,
            'state' => $job->isStale() ? 'stale' : $job->state,
            'finished' => in_array($job->state, McpContext::FINISHED, true),
            'error' => $job->error,
            'scannedAt' => $job->finished_at?->toIso8601String(),
            'path' => $result['path'] ?? null,
            'total' => $result['total'] ?? null,
            'used' => $result['used'] ?? null,
            'available' => $result['available'] ?? null,
            'partial' => (bool) ($result['partial'] ?? false),
            'dirs' => array_map(fn (array $dir) => ['path' => $dir['path'], 'bytes' => $dir['bytes']], $dirs),
            'journal' => is_int($result['journal'] ?? null) ? $result['journal'] : null,
            'docker' => $docker,
            'suggestions' => $result === [] ? [] : self::suggestions($dirs, $result['journal'] ?? null, MachinePolicies::for($job->machine)->docker_cleanup ? $docker : []),
        ];
    }

    /**
     * @param  list<array{path: string, bytes: int}>  $dirs
     * @param  list<array<string, mixed>>  $docker
     * @return list<array{title: string, detail: string, command: string|null}>
     */
    private static function suggestions(array $dirs, mixed $journal, array $docker): array
    {
        $size = fn (string $path) => collect($dirs)->firstWhere('path', $path)['bytes'] ?? 0;
        $out = [];

        if (is_int($journal) && $journal >= 500 * 1024 * 1024) {
            $out[] = ['title' => __('The system journal takes :size', ['size' => WorkspaceHealth::bytes($journal)]),
                'detail' => __('Old journal entries are safe to drop. This keeps the newest 200 MB.'),
                'command' => 'journalctl --vacuum-size=200M'];
        }

        $reclaim = collect($docker)
            ->filter(fn (array $row) => is_string($row['reclaimable'] ?? null) && ! str_starts_with($row['reclaimable'], '0B'))
            ->map(fn (array $row) => "{$row['kind']}: ".preg_replace('/\s*\(.*$/', '', $row['reclaimable']))
            ->values();
        if ($reclaim->isNotEmpty()) {
            $out[] = ['title' => __('Docker could reclaim space'),
                'detail' => __(':list. This removes images no container uses, stopped containers, unused networks and the build cache. Volumes are kept.', ['list' => $reclaim->implode(', ')]),
                'command' => 'docker system prune -a'];
        }

        if ($size('/var/cache/apt') >= 200 * 1024 * 1024) {
            $out[] = ['title' => __('The package cache takes :size', ['size' => WorkspaceHealth::bytes($size('/var/cache/apt'))]),
                'detail' => __('Downloaded packages that are already installed. Safe to clear.'),
                'command' => 'apt-get clean'];
        }

        foreach (['/var/lib/postgresql' => 'Postgres', '/var/lib/mysql' => 'MySQL', '/var/lib/mongodb' => 'MongoDB', '/var/lib/docker/volumes' => 'Docker volumes'] as $path => $what) {
            if ($size($path) >= 1024 * 1024 * 1024) {
                $out[] = ['title' => __(':what data takes :size', ['what' => $what, 'size' => WorkspaceHealth::bytes($size($path))]),
                    'detail' => __('Usually a table that grows without limit, like logs or events. Find it and prune old rows rather than deleting files here.'),
                    'command' => null];
            }
        }

        $logs = $size('/var/log') - (is_int($journal) ? $journal : 0);
        if ($logs >= 1024 * 1024 * 1024) {
            $out[] = ['title' => __('Log files in /var/log take :size', ['size' => WorkspaceHealth::bytes($logs)]),
                'detail' => __('Check logrotate covers whatever writes them, and remove old rotated files (*.gz, *.1).'),
                'command' => null];
        }

        return $out;
    }
}
