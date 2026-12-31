<?php

namespace App\Support\Projects;

use App\Models\DaemonJob;
use App\Models\Machine;
use App\Support\Deploys\AppDeploys;
use App\Support\Deploys\AppReleases;
use App\Support\Deploys\ServiceLabels;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class Placement
{
    public static function freeName(Machine $machine, string $base): string
    {
        $base = trim((string) preg_replace('/[^a-z0-9-]+/', '-', strtolower($base)), '-') ?: 'app';
        $taken = DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'deploy')->distinct()->pluck('service')->all();
        $name = substr($base, 0, 60);
        for ($i = 2; in_array($name, $taken, true); $i++) {
            $name = substr($base, 0, 56).'-'.$i;
        }

        return $name;
    }

    /**
     * The first port from $port that no deploy on the machine has taken, nor
     * one of $avoid (what else listens there, say).
     *
     * @param  list<int>  $avoid
     */
    public static function freePort(Machine $machine, int $port, array $avoid = []): int
    {
        $used = [...DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'deploy')->get(['command'])
            ->map(fn (DaemonJob $job) => (int) ($job->command['job']['port'] ?? 0))
            ->all(), ...$avoid];
        while (in_array($port, $used, true)) {
            $port++;
        }

        return $port;
    }

    /** @return array{services: list<string>, ports: list<int>} */
    public static function taken(Machine $machine): array
    {
        $services = DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'deploy')
            ->whereIn('state', ['queued', 'running'])->distinct()->pluck('service')->all();
        foreach ($machine->inventory['services'] ?? [] as $found) {
            if (! is_array($found)) {
                continue;
            }
            $project = (string) ($found['details']['compose_project'] ?? '');
            if (str_starts_with($project, 'serveros-')) {
                $services[] = substr($project, strlen('serveros-'));
            } elseif ($project === '' && ($release = AppReleases::parse($found['name'] ?? null)) !== null) {
                $services[] = $release['app'];
            }
        }

        $ports = DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'deploy')
            ->whereIn('service', $services)->get(['command'])
            ->map(fn (DaemonJob $job) => (int) ($job->command['job']['port'] ?? 0))
            ->all();
        foreach ($machine->inventory['listeners'] ?? [] as $listener) {
            if (is_array($listener) && isset($listener['port'])) {
                $ports[] = (int) $listener['port'];
            }
        }

        $services = array_values(array_unique(array_filter($services, fn ($name) => is_string($name) && $name !== '')));
        sort($services);
        $ports = array_values(array_unique(array_filter($ports, fn (int $port) => $port > 0)));
        sort($ports);

        return ['services' => $services, 'ports' => $ports];
    }

    /**
     * The name someone gave a deploy on its service page, or null. A deploy of several services has one
     * only through $web, the container its page opens.
     *
     * @param  array<string, mixed>|null  $web
     */
    public static function label(Machine $machine, string $name, ?array $web = null): ?string
    {
        if ($web !== null) {
            return ServiceLabels::for($machine, $web);
        }
        $containers = self::containers($machine, $name);
        if ($containers === []) {
            return $machine->service_labels["app:{$name}"] ?? null;
        }

        return count(array_unique(array_map(ServiceLabels::identity(...), $containers))) === 1
            ? ServiceLabels::for($machine, $containers[0])
            : null;
    }

    /** @return list<array<string, mixed>> */
    public static function containers(Machine $machine, string $name): array
    {
        $release = '/^serveros-'.preg_quote($name, '/').'-[0-9a-f]{7,12}(?:-b)?$/';
        $found = [];
        foreach ($machine->inventory['services'] ?? [] as $service) {
            if (! is_array($service)) {
                continue;
            }
            $project = $service['details']['compose_project'] ?? null;
            if ($project === "serveros-{$name}" || ($project === null && preg_match($release, (string) ($service['name'] ?? '')) === 1)) {
                $found[] = $service;
            }
        }

        return $found;
    }

    /**
     * The domains other apps on the machine serve, so the dialog can warn
     * before a deploy is turned down for taking one.
     *
     * @return list<array{domain: string, app: string}>
     */
    public static function domains(Machine $machine): array
    {
        $taken = [];
        $apps = self::taken($machine)['services'];
        $deploys = self::latestDeploys($machine, $apps);
        foreach ($apps as $app) {
            foreach ((array) (($deploys[$app] ?? null)?->command['job']['domains'] ?? []) as $domain) {
                if (is_string($domain) && ! str_starts_with($domain, '*.')) {
                    $taken[] = ['domain' => strtolower($domain), 'app' => $app];
                }
            }
        }

        return $taken;
    }

    public static function latestDeploy(Machine $machine, string $name): ?DaemonJob
    {
        return self::newest(self::deploys($machine, $name)->get());
    }

    /**
     * The same for many names at once, in one query. Only what they were sent with is read.
     *
     * @param  list<string>  $names
     * @return array<array-key, DaemonJob> by name
     */
    public static function latestDeploys(Machine $machine, array $names): array
    {
        $found = [];
        // SQLite joins at most 500 at a time.
        foreach (array_chunk(array_unique($names), 100) as $some) {
            $each = array_map(fn (string $name) => self::deploys($machine, $name)->select(['id', 'service', 'command', 'created_at']), $some);
            $all = array_shift($each);
            foreach ($each as $one) {
                $all->unionAll($one);
            }
            foreach ($all->latest()->get()->groupBy('service') as $name => $jobs) {
                $found[$name] = self::newest($jobs);
            }
        }

        return array_filter($found);
    }

    /** @return Builder<DaemonJob> */
    private static function deploys(Machine $machine, string $name): Builder
    {
        return DaemonJob::query()
            ->where('machine_id', $machine->id)
            ->where('kind', 'deploy')
            ->where('service', $name)
            ->whereIn('state', ['queued', 'running', 'succeeded'])
            ->latest()
            ->limit(20);
    }

    /** @param  Collection<int, DaemonJob>  $jobs  newest first */
    private static function newest(Collection $jobs): ?DaemonJob
    {
        return $jobs->first(fn (DaemonJob $job) => AppDeploys::isApp($job->command['job'] ?? null)) ?? $jobs->first();
    }
}
