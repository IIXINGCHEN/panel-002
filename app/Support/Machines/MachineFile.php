<?php

namespace App\Support\Machines;

use App\Mcp\Tools\Deploy\Deploys;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Support\Deploys\AppDeploys;
use App\Support\Deploys\AppNodes;
use App\Support\Deploys\AppReleases;
use App\Support\Deploys\BuildSettings;
use App\Support\Deploys\ImageDeploy;
use App\Support\Deploys\ServiceLabels;
use App\Support\ScheduledTasks;

/**
 * Everything ServerOS set up on a machine, as one portable file: the apps it
 * deployed (from their last deploy), what it can't set up again elsewhere and
 * why, and the machine's own settings. Setting values, file contents and
 * scheduled commands are never in it, since they can hold secrets.
 *
 * @phpstan-type App array{name: string, source: string, repo: string|null, commit: string|null, image: string|null, digest: string|null, build: array<string, string>|null, base_dir: mixed, dockerfile: mixed, compose_file: mixed, files: list<string>, env: list<string>, port: int|null, domains: list<string>, https: bool|null, health: array<mixed>|null, data: list<string>, services: list<string>}
 */
final class MachineFile
{
    public const string KIND = 'serveros-machine';

    public const int VERSION = 1;

    /** @return array<string, mixed> */
    public static function for(Machine $machine): array
    {
        $apps = self::apps($machine);
        $copies = self::copies($machine);
        $inApps = [];
        foreach ([...$apps, ...$copies] as $app) {
            $inApps = [...$inApps, ...$app['services']];
        }

        return [
            'kind' => self::KIND,
            'version' => self::VERSION,
            'exported_at' => now()->toIso8601String(),
            'machine' => self::machine($machine),
            'apps' => array_map(fn (array $app) => array_diff_key($app, ['services' => true]), $apps),
            'copies' => array_map(fn (array $copy) => ['name' => $copy['name'], 'of_machine' => $copy['machine']], $copies),
            'not_moved' => self::notMoved($machine, $inApps),
            'scheduled' => self::scheduled($machine),
            'firewall' => ['opened' => self::openedPorts($machine)],
            // Whether a Cloudflare Tunnel serves the apps; never its token.
            'tunnel' => CloudflareTunnel::active($machine) ? ['provider' => 'cloudflare', 'tunnel_id' => $machine->tunnel['tunnel_id'] ?? null] : null,
        ];
    }

    /**
     * Ports ServerOS opened on the machine's firewall and hasn't closed since,
     * like "8080/tcp", from the firewall changes it made.
     *
     * @return list<string>
     */
    public static function openedPorts(Machine $machine): array
    {
        $rules = [];
        $jobs = DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'firewall_rule')
            ->where('state', 'succeeded')->orderBy('created_at')->get(['command']);
        foreach ($jobs as $job) {
            $rule = $job->command['job']['rule'] ?? null;
            $action = $job->command['job']['action'] ?? null;
            if (is_string($rule) && preg_match('#^\d{1,5}/(tcp|udp)$#', $rule) === 1 && in_array($action, ['open', 'close'], true)) {
                $rules[$rule] = $action;
            }
        }
        $opened = array_keys(array_filter($rules, fn (string $action) => $action === 'open'));
        sort($opened);

        return $opened;
    }

    /**
     * Apps ServerOS deployed and still finds on the machine, by name, each
     * with the inventory keys of its containers. Copies of another
     * machine's app aren't among them.
     *
     * @return list<App>
     */
    public static function apps(Machine $machine): array
    {
        $apps = [];
        foreach (self::found($machine) as $name => $services) {
            if (AppNodes::copyOf($machine, (string) $name) !== null) {
                continue;
            }
            $spec = Deploys::lastDeploy($machine, (string) $name)?->command['job'] ?? null;
            if (is_array($spec)) {
                $apps[] = self::app($machine, (string) $name, $spec, $services);
            }
        }

        return $apps;
    }

    /**
     * Copies of apps on other machines that run here. The app's own machine
     * keeps them, so they aren't set up again as apps of their own.
     *
     * @return list<array{name: string, machine: string, services: list<string>}>
     */
    public static function copies(Machine $machine): array
    {
        $copies = [];
        foreach (self::found($machine) as $name => $services) {
            if (($of = AppNodes::copyOf($machine, (string) $name)) !== null) {
                $copies[] = ['name' => (string) $name, 'machine' => $of['machine'], 'services' => array_map(fn (array $s) => (string) $s['key'], $services)];
            }
        }

        return $copies;
    }

    /**
     * What the machine runs for each app, by the app's name.
     *
     * @return array<array-key, list<array<string, mixed>>>
     */
    private static function found(Machine $machine): array
    {
        $found = [];
        foreach ($machine->inventory['services'] ?? [] as $service) {
            if (is_array($service) && is_string($service['key'] ?? null) && ($name = self::appOf($service)) !== null) {
                $found[$name][] = $service;
            }
        }
        ksort($found);

        return $found;
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  list<array<string, mixed>>  $services
     * @return App
     */
    private static function app(Machine $machine, string $name, array $spec, array $services): array
    {
        $repo = is_string($spec['repo'] ?? null) ? $spec['repo'] : '';
        $health = is_array($spec['health'] ?? null) ? $spec['health'] : null;
        $env = array_map('strval', array_keys((array) ($spec['env'] ?? [])));
        $image = AppDeploys::isImage($spec) ? self::image($machine, $name, $spec) : null;
        // An image app's only file is the Dockerfile that names the image.
        $files = $image !== null ? [] : array_map('strval', array_keys((array) ($spec['files'] ?? [])));
        sort($env);
        sort($files);
        $data = [];
        foreach ($services as $service) {
            $method = $service['details']['backup'] ?? null;
            if (is_string($method) && $method !== '' && $method !== 'none' && ! in_array($method, $data, true)) {
                $data[] = $method;
            }
        }
        sort($data);

        return [
            'name' => $name,
            'source' => match (true) {
                $image !== null => 'image',
                $repo === '' => 'stack',
                Deploys::fromUpload($repo) => 'upload',
                default => 'git',
            },
            'repo' => Deploys::publicRepo($repo),
            'commit' => $repo === '' ? null : (AppDeploys::liveCommit($machine, $name, $spec) ?: null),
            'image' => $image['reference'] ?? null,
            'digest' => $image['digest'] ?? null,
            'build' => $repo === '' ? null : self::build($spec),
            'base_dir' => $spec['base_dir'] ?? null,
            'dockerfile' => $image !== null ? null : ($spec['dockerfile'] ?? null),
            'compose_file' => $spec['compose_file'] ?? null,
            'files' => $files,
            'env' => $env,
            'port' => isset($spec['port']) ? (int) $spec['port'] : null,
            'domains' => array_values(array_map('strval', (array) ($spec['domains'] ?? []))),
            'https' => isset($spec['https']) ? (bool) $spec['https'] : null,
            'health' => $health === null ? null : array_intersect_key($health, array_flip(['path', 'expected_status', 'timeout_secs', 'retries'])),
            'data' => $data,
            'services' => array_map(fn (array $s) => (string) $s['key'], $services),
        ];
    }

    /**
     * The image the app runs now, which a rollback may have put back.
     *
     * @param  array<string, mixed>  $spec
     * @return array{reference: string|null, digest: string|null}
     */
    private static function image(Machine $machine, string $name, array $spec): array
    {
        $live = AppReleases::live($machine)[$name] ?? null;
        if ($live !== null && ! str_starts_with((string) ($spec['commit'] ?? ''), $live)) {
            $spec = DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'deploy')->where('service', $name)
                ->where('state', 'succeeded')->latest()->limit(50)->get()
                ->map(fn (DaemonJob $job): array => (array) ($job->command['job'] ?? []))
                ->first(fn (array $job) => AppDeploys::isImage($job) && str_starts_with((string) ($job['commit'] ?? ''), $live)) ?? $spec;
        }
        if (($found = ImageDeploy::of($spec)) !== null) {
            return ['reference' => $found['reference']->display(), 'digest' => $found['digest']];
        }
        [$reference, $digest] = array_pad(explode('@', (string) BuildSettings::fromSpec($spec)->image, 2), 2, null);

        return ['reference' => $reference ?: null, 'digest' => $digest];
    }

    /**
     * How the app is built from its code. The values its build reads
     * (build.args) are left out.
     *
     * @param  array<string, mixed>  $spec
     * @return array<string, string>
     */
    private static function build(array $spec): array
    {
        $build = BuildSettings::fromSpec($spec);

        return array_filter([
            'method' => $build->method,
            'target' => $build->target,
            'install_command' => $build->installCommand,
            'build_command' => $build->buildCommand,
            'start_command' => $build->startCommand,
        ], fn (?string $value) => $value !== null);
    }

    /** @param  array<string, mixed>  $service */
    private static function appOf(array $service): ?string
    {
        $project = (string) ($service['details']['compose_project'] ?? '');
        if (str_starts_with($project, 'serveros-')) {
            return substr($project, strlen('serveros-'));
        }

        return $project === '' ? (AppReleases::parse($service['name'] ?? null)['app'] ?? null) : null;
    }

    /**
     * @param  list<string>  $inApps
     * @return list<array{key: string, name: string, kind: string, reason: string}>
     */
    public static function notMoved(Machine $machine, array $inApps): array
    {
        $rows = [];
        foreach ($machine->inventory['services'] ?? [] as $service) {
            if (! is_array($service) || ! is_string($service['key'] ?? null) || in_array($service['key'], $inApps, true)) {
                continue;
            }
            $managed = ($service['managed'] ?? false) === true || ($service['details']['managed'] ?? null) === 'true';

            $rows[] = [
                'key' => $service['key'],
                'name' => ServiceLabels::display($machine, $service),
                'kind' => (string) ($service['kind'] ?? 'other'),
                'reason' => match (true) {
                    ! $managed => 'ServerOS only watches it, so it doesn’t know how it was set up.',
                    ($service['origin'] ?? null) !== 'created' => 'It was adopted: ServerOS didn’t set it up, so it can’t set it up again elsewhere.',
                    default => 'ServerOS has no deploy of it to repeat.',
                },
            ];
        }

        return $rows;
    }

    /**
     * Scheduled tasks someone set up on the machine. ServerOS's own are left
     * out, and so are the ones the OS or its packages put there: the
     * destination has its own of those.
     *
     * @return list<array{kind: string, schedule: string, user: string|null, service: string|null}>
     */
    public static function scheduled(Machine $machine): array
    {
        $rows = [];
        foreach (ScheduledTasks::for($machine) as $task) {
            if (! $task['ours'] && ! ScheduledTasks::fromSystem($task)) {
                $rows[] = ['kind' => $task['kind'], 'schedule' => $task['schedule'], 'user' => $task['user'], 'service' => $task['service']['name'] ?? null];
            }
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private static function machine(Machine $machine): array
    {
        $facts = $machine->facts ?? [];

        return [
            'name' => $machine->name,
            'environment' => $machine->environment->value,
            'provider' => $machine->provider,
            'region' => $machine->region,
            'tags' => $machine->tags()->orderBy('tags.name')->pluck('tags.name')->all(),
            'os' => trim(($facts['os_name'] ?? $facts['os'] ?? '').' '.($facts['os_version'] ?? '')) ?: null,
            'arch' => $facts['arch'] ?? null,
            'cpu_cores' => $facts['cpu_cores'] ?? null,
            'memory_bytes' => $facts['memory_bytes'] ?? null,
            'docker_version' => $facts['docker_version'] ?? null,
            'daemon_version' => $machine->daemon_version,
            'proxy' => $machine->proxy,
            'backup_schedule' => $machine->backup_schedule,
        ];
    }
}
