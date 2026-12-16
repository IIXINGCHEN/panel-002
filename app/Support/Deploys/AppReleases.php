<?php

namespace App\Support\Deploys;

use App\Models\DaemonJob;
use App\Models\Machine;
use Illuminate\Database\Eloquent\Collection;

final class AppReleases
{
    /** @var \WeakMap<Machine, array<string, string>>|null */
    private static ?\WeakMap $live = null;

    /**
     * The app and commit of a release's container, and which copy of the
     * release it is: 1 for the release's own, 2 and up for the copies a
     * scaled app runs beside it (`-c2`).
     *
     * @return array{app: string, commit: string, copy: int}|null
     */
    public static function parse(?string $containerName): ?array
    {
        if (! preg_match('/^\/?serveros-(.+)-([0-9a-f]{12})(?:-b)?(?:-c([0-9]+))?$/', (string) $containerName, $match)) {
            return null;
        }

        return ['app' => $match[1], 'commit' => $match[2], 'copy' => isset($match[3]) ? (int) $match[3] : 1];
    }

    /** @param  array<string, mixed>  $service */
    public static function isCopy(array $service): bool
    {
        return (self::parse(is_string($service['name'] ?? null) ? $service['name'] : null)['copy'] ?? 1) > 1;
    }

    /**
     * Preload live release commits for a collection of machines in one query.
     *
     * @param  Collection<int, Machine>  $machines
     */
    public static function preload(Collection $machines): void
    {
        if ($machines->isEmpty()) {
            return;
        }

        self::$live ??= new \WeakMap;

        $missing = $machines->filter(fn (Machine $machine) => ! isset(self::$live[$machine]));
        if ($missing->isEmpty()) {
            return;
        }

        $grouped = DaemonJob::query()
            ->whereIn('machine_id', $missing->modelKeys())
            ->whereIn('kind', ['deploy', 'rollback'])
            ->where('state', 'succeeded')
            ->orderBy('created_at')
            ->get(['machine_id', 'kind', 'service', 'command', 'result'])
            ->groupBy('machine_id');

        foreach ($missing as $machine) {
            $jobs = $grouped->get($machine->id);
            self::$live[$machine] = $jobs === null ? [] : self::mapLiveJobs($jobs);
        }
    }

    /** @return array<string, string> */
    public static function live(Machine $machine): array
    {
        self::$live ??= new \WeakMap;

        return self::$live[$machine] ??= self::mapLiveJobs(
            DaemonJob::query()
                ->where('machine_id', $machine->id)
                ->whereIn('kind', ['deploy', 'rollback'])
                ->where('state', 'succeeded')
                ->orderBy('created_at')
                ->get(['kind', 'service', 'command', 'result']),
        );
    }

    /**
     * @param  \Illuminate\Support\Collection<int, DaemonJob>  $jobs
     * @return array<string, string>
     */
    private static function mapLiveJobs(\Illuminate\Support\Collection $jobs): array
    {
        return $jobs
            ->filter(fn (DaemonJob $job) => is_string($job->service) && ($job->kind === 'rollback'
                ? is_string($job->result['commit'] ?? null)
                : AppDeploys::isApp($job->command['job'] ?? null)))
            ->mapWithKeys(fn (DaemonJob $job) => [$job->service => substr((string) ($job->kind === 'rollback'
                ? $job->result['commit']
                : ($job->command['job']['commit'] ?? '')), 0, 12)])
            ->all();
    }

    /** @param  array<string, mixed>  $service */
    public static function retired(Machine $machine, array $service): bool
    {
        $release = self::parse($service['name'] ?? null);
        if ($release === null) {
            return false;
        }
        $live = self::live($machine)[$release['app']] ?? null;

        return $live !== null && $live !== $release['commit'];
    }

    /**
     * @param  list<array<string, mixed>>|null  $services
     * @return list<array<string, mixed>>
     */
    public static function visible(Machine $machine, ?array $services = null): array
    {
        $visible = [];
        foreach ($services ?? ($machine->inventory['services'] ?? []) as $service) {
            // A scaled app's copies are the app: it's listed once.
            if (! is_array($service) || self::retired($machine, $service) || self::isCopy($service)) {
                continue;
            }
            $release = self::parse($service['name'] ?? null);
            if ($release !== null && isset(self::live($machine)[$release['app']])) {
                $service['app'] = $release['app'];
            }
            $service['ports'] = is_array($service['ports'] ?? null) ? array_values($service['ports']) : [];
            $service['label'] = ServiceLabels::for($machine, $service);
            $service['found'] = ContainerNames::found($service);
            $service['icon'] = ServiceLabels::iconUrl($machine, $service);
            $service['hidden'] = ServiceLabels::isHidden($machine, $service);
            $visible[] = $service;
        }

        return $visible;
    }

    /** @param  array<string, mixed>  $service */
    public static function routeKey(Machine $machine, array $service): string
    {
        $release = self::parse($service['name'] ?? null);

        return $release !== null && isset(self::live($machine)[$release['app']]) ? 'app:'.$release['app'] : (string) ($service['key'] ?? '');
    }

    /** @return array<string, mixed>|null */
    public static function find(Machine $machine, string $app): ?array
    {
        $live = self::live($machine)[$app] ?? null;
        $fallback = null;
        foreach ($machine->inventory['services'] ?? [] as $service) {
            $release = is_array($service) ? self::parse($service['name'] ?? null) : null;
            if ($release === null || $release['app'] !== $app || $release['copy'] > 1) {
                continue;
            }
            if ($release['commit'] === $live) {
                return $service;
            }
            $fallback ??= $service;
        }

        return $fallback;
    }
}
