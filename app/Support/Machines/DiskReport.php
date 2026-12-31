<?php

namespace App\Support\Machines;

use App\Models\Machine;
use App\Support\Deploys\AppReleases;
use App\Support\Deploys\ServiceLabels;
use App\Support\Files\FileJobs;

/**
 * A disk scan in the words of the Storage tab: the space by type, by app and
 * by folder, and what can be cleared safely. Needs a scan with a `tree`
 * (serveroshq/daemon#105).
 *
 * @phpstan-type Part array{key: string, bytes: int}
 * @phpstan-type App array{key: string, name: string, kind: string, path: string|null, image: string|null, icon: string|null, service: string|null, running: bool|null, count: int, bytes: int, data: int, images: int, written: int, logs: int}
 * @phpstan-type Clearable array{key: string, bytes: int, count: int|null, safe: bool, names: list<string>, ids?: list<string>}
 */
final class DiskReport
{
    /** Rows smaller than this say nothing useful. */
    private const int SMALL = 1024 * 1024;

    private const int MAX_APPS = 60;

    private const array DATABASES = [
        '/var/lib/postgresql' => 'PostgreSQL', '/var/lib/pgsql' => 'PostgreSQL', '/var/lib/mysql' => 'MySQL', '/var/lib/mariadb' => 'MariaDB',
        '/var/lib/mongodb' => 'MongoDB', '/var/lib/mongo' => 'MongoDB', '/var/lib/redis' => 'Redis', '/var/lib/valkey' => 'Valkey',
        '/var/lib/clickhouse' => 'ClickHouse', '/var/lib/elasticsearch' => 'Elasticsearch', '/var/lib/opensearch' => 'OpenSearch',
        '/var/lib/influxdb' => 'InfluxDB', '/var/lib/prometheus' => 'Prometheus',
    ];

    private const string VOLUMES_DIR = '/var/lib/serveros/volumes';

    private const array APP_DATA = [FileJobs::APPS_DIR, self::VOLUMES_DIR, '/var/lib/pterodactyl/volumes'];

    private const array BACKUPS = ['/var/lib/serveros/backups', '/var/lib/serveros-backups', '/var/backups'];

    private const array FILES = ['/home', '/root', '/srv', '/var/www', '/opt', '/data', '/mnt', '/media'];

    /** Folders whose own folders are each a site or an app. */
    private const array SITES = ['/var/www', '/srv'];

    /** @var array<string, int> every folder and file of 10 MB or more */
    private array $sizes = [];

    /** @var array<string, true> which of them are files */
    private array $files = [];

    /** @var array<string, array<string, mixed>> the machine's containers in its inventory, by name */
    private array $services = [];

    /** @var array<string, mixed>|null Docker, when its images and volumes are on this disk */
    private ?array $store = null;

    /** @var list<array{id: string, names: list<string>, size: int, own: int, containers: list<string>}> */
    private array $images = [];

    /** @param  array<string, mixed>  $result */
    private function __construct(private readonly Machine $machine, private readonly array $result)
    {
        foreach ($result['tree'] as $node) {
            if (is_array($node) && is_string($node['path'] ?? null) && is_int($node['bytes'] ?? null)) {
                $this->sizes[$node['path']] = $node['bytes'];
                if (($node['file'] ?? false) === true) {
                    $this->files[$node['path']] = true;
                }
            }
        }
        foreach ($machine->inventory['services'] ?? [] as $service) {
            if (is_array($service) && str_starts_with((string) ($service['key'] ?? ''), 'docker:')) {
                $this->services[ltrim((string) ($service['name'] ?? ''), '/')] = $service;
            }
        }
        $store = $result['store'] ?? null;
        if (is_array($store) && ($store['here'] ?? false) === true) {
            $this->store = $store;
            foreach (self::rows($store['images'] ?? null) as $image) {
                $size = self::int($image['size'] ?? null);
                $this->images[] = [
                    'id' => (string) ($image['id'] ?? ''),
                    'names' => self::strings($image['tags'] ?? null) ?: self::strings($image['digests'] ?? null),
                    'size' => $size,
                    'own' => max(0, $size - self::int($image['shared'] ?? null)),
                    'containers' => self::strings($image['containers'] ?? null),
                ];
            }
        }
    }

    /**
     * Null for a scan by a daemon that couldn't tell this much yet.
     *
     * @param  array<string, mixed>  $result
     * @return array{parts: list<Part>, apps: list<App>, clear: list<Clearable>, held: list<array{process: string, bytes: int}>, tree: list<array{path: string, bytes: int, file: bool}>, docker: array<string, mixed>|null, closed: string|null, keepsDocker: bool}|null
     */
    public static function from(Machine $machine, array $result): ?array
    {
        if (! is_array($result['tree'] ?? null)) {
            return null;
        }
        $report = new self($machine, $result);
        $cleanup = MachinePolicies::for($machine)->docker_cleanup;

        return [
            'parts' => $report->parts(),
            'apps' => $report->apps(),
            'clear' => $report->clearable($cleanup),
            'held' => array_map(fn (array $held) => ['process' => (string) ($held['process'] ?? ''), 'bytes' => self::int($held['bytes'] ?? null)], self::rows($result['held'] ?? null)),
            'tree' => array_map(fn (array $node) => [
                'path' => (string) ($node['path'] ?? ''), 'bytes' => self::int($node['bytes'] ?? null), 'file' => ($node['file'] ?? false) === true,
            ], self::rows($result['tree'])),
            'docker' => $report->store === null ? null : DockerListing::from($report->store),
            // Docker names what's in here, so its folders aren't listed.
            'closed' => is_string($report->store['folder'] ?? null) ? $report->store['folder'] : null,
            'keepsDocker' => ! $cleanup,
        ];
    }

    /**
     * What to clear when nobody is there to pick: only what the tab ticks by
     * itself, and Docker's wherever it keeps its images. One built in the
     * last day may be about to run, so it stays.
     *
     * @param  array<string, mixed>  $result
     * @return array{what: list<string>, images: list<string>, build_cache: bool, bytes: int}|null
     */
    public static function safe(Machine $machine, array $result): ?array
    {
        if (! is_array($result['tree'] ?? null)) {
            return null;
        }
        $store = is_array($result['store'] ?? null) ? $result['store'] : null;
        $images = self::rows($store['images'] ?? null);
        if ($store !== null) {
            $result['store'] = [
                ...$store, 'here' => true,
                // On another disk the scan didn't measure what its folder takes.
                ...(($store['here'] ?? false) === true ? [] : ['bytes' => PHP_INT_MAX]),
                'images' => array_values(array_filter($images, fn (array $image) => self::int($image['created'] ?? null) < now()->subDay()->getTimestamp())),
            ];
        }
        $rows = array_column(array_filter(
            (new self($machine, $result))->clearable(MachinePolicies::for($machine)->docker_cleanup),
            fn (array $row) => $row['safe'],
        ), null, 'key');

        return [
            'what' => array_values(array_diff(array_keys($rows), ['images', 'build_cache'])),
            'images' => $rows['images']['ids'] ?? [],
            'build_cache' => isset($rows['build_cache']),
            'bytes' => (int) array_sum(array_column($rows, 'bytes')),
        ];
    }

    /**
     * What takes the space, in a fixed order. It adds up to what's used.
     *
     * @return list<Part>
     */
    private function parts(): array
    {
        $root = $this->dockerRoot();
        $folders = [
            ...array_fill_keys(self::FILES, 'files'),
            ...array_fill_keys(self::BACKUPS, 'backups'),
            ...array_fill_keys(array_keys(self::DATABASES), 'databases'),
            ...array_fill_keys(self::APP_DATA, 'apps'),
            '/var/log' => 'logs',
        ];
        if ($root !== null) {
            $folders["{$root}/volumes"] = 'apps';
            $folders["{$root}/containers"] = 'logs';
        }
        $store = $this->store['folder'] ?? null;
        if (is_string($store)) {
            $folders[$store] = 'store';
        }
        foreach ($this->services as $service) {
            foreach ($this->mounts($service) as $path) {
                $folders[$path] ??= 'apps';
            }
        }

        $parts = array_fill_keys(['apps', 'images', 'build_cache', 'databases', 'logs', 'files', 'backups', 'other', 'store'], 0);
        foreach ($this->own(array_keys($folders)) as $path => $bytes) {
            $parts[$folders[$path]] += $bytes;
        }

        // Docker counts what its images and cache share in both, so the two
        // are fitted to what the folder really takes.
        $written = min($parts['store'], $this->written());
        $left = $parts['store'] - $written;
        $cache = self::int($this->store['build_cache']['size'] ?? null);
        $layers = self::int($this->store['layers'] ?? null);
        $parts['build_cache'] = $layers < $left ? min($cache, $left - $layers) : (int) ($left * ($cache / max(1, $cache + $layers)));
        $parts['images'] = $left - $parts['build_cache'];
        $parts['apps'] += $written;
        unset($parts['store']);

        $used = is_int($this->result['used'] ?? null) ? $this->result['used'] : null;
        $rest = $used === null ? 0 : max(0, $used - array_sum($parts));
        // On a disk of its own, what isn't an app's or Docker's is somebody's files.
        $parts[($this->result['path'] ?? '/') === '/' ? 'other' : 'files'] += $rest;

        $shown = array_filter($parts, fn (int $bytes) => $bytes >= self::SMALL);

        return array_map(fn (string $key, int $bytes) => ['key' => $key, 'bytes' => $bytes], array_keys($shown), $shown);
    }

    /**
     * What each app, stack, database and site takes, biggest first.
     *
     * @return list<App>
     */
    private function apps(): array
    {
        $volumes = [];
        foreach (self::rows($this->store['volumes'] ?? null) as $volume) {
            $volumes[(string) ($volume['name'] ?? '')] = self::int($volume['size'] ?? null);
        }
        $images = array_column($this->images, null, 'id');

        /** @var array<string, array<string, mixed>> $groups */
        $groups = [];
        $claims = [];
        $taken = [];
        foreach (self::rows($this->store['container_list'] ?? null) as $container) {
            $name = (string) ($container['name'] ?? '');
            $service = $this->services[$name] ?? null;
            [$key, $label, $kind] = $this->group($container, $name, $service);
            $group = $groups[$key] ??= [...self::app($key, $label, $kind), 'running' => false, 'uses' => []];

            $group['running'] = $group['running'] || ($container['running'] ?? false) === true;
            $group['count']++;
            $group['written'] += self::int($container['written'] ?? null);
            $group['logs'] += $this->sizes[$this->dockerRoot().'/containers/'.($container['id'] ?? '')] ?? 0;
            if (is_array($service)) {
                $group['icon'] ??= ServiceLabels::iconUrl($this->machine, $service);
                if ($kind !== 'project' && ($group['service'] === null || ($container['running'] ?? false) === true)) {
                    $group['service'] = AppReleases::routeKey($this->machine, $service);
                }
            }
            foreach (self::strings($container['volumes'] ?? null) as $volume) {
                // A volume two of them share is the first one's.
                if (! isset($taken[$volume])) {
                    $taken[$volume] = true;
                    $group['data'] += $volumes[$volume] ?? 0;
                }
            }
            $image = $images[(string) ($container['image'] ?? '')] ?? null;
            if ($image !== null) {
                $group['uses'][$image['id']] = $image;
                if ($group['image'] === null || ($container['running'] ?? false) === true) {
                    $group['image'] = $image['names'][0] ?? $group['image'];
                }
            }
            foreach ($this->mounts($service) as $path) {
                $claims[$path] ??= $key;
            }
            if ($kind === 'app') {
                $claims[FileJobs::APPS_DIR.'/'.preg_replace('/[^A-Za-z0-9_-]/', '-', substr($key, 4))] ??= $key;
            }
            $groups[$key] = $group;
        }

        foreach (self::DATABASES as $path => $name) {
            if (isset($this->sizes[$path]) && ! isset($claims[$path])) {
                $groups[$path] = [...self::app($path, $name, 'database'), 'path' => $path];
                $claims[$path] = $path;
            }
        }
        foreach (array_keys($this->sizes) as $path) {
            if (in_array(dirname($path), self::SITES, true) && ! isset($this->files[$path]) && ! isset($claims[$path])) {
                $groups[$path] = [...self::app($path, basename($path), 'folder'), 'path' => $path];
                $claims[$path] = $path;
            }
        }
        foreach ($this->own(array_keys($claims)) as $path => $bytes) {
            $groups[$claims[$path]]['data'] += $bytes;
        }

        $unused = array_diff_key($volumes, $taken);
        $unused = array_filter($unused, fn (string $name) => ! $this->mounted($name), ARRAY_FILTER_USE_KEY);
        if ($unused !== []) {
            $groups['volumes'] = [...self::app('volumes', '', 'volumes'), 'count' => count($unused), 'data' => array_sum($unused)];
        }

        $apps = [];
        foreach ($groups as $group) {
            $uses = array_values($group['uses'] ?? []);
            $group['images'] = array_sum(array_column($uses, 'own'));
            if (count($uses) > 1) {
                // Releases of one app are nearly the same image: what they share is the app's too.
                $group['images'] += max(array_map(fn (array $image) => $image['size'] - $image['own'], $uses));
            }
            $group['bytes'] = $group['data'] + $group['images'] + $group['written'] + $group['logs'];
            unset($group['uses']);
            if ($group['bytes'] >= self::SMALL) {
                $apps[] = $group;
            }
        }
        usort($apps, fn (array $a, array $b) => $b['bytes'] <=> $a['bytes']);

        /** @var list<App> */
        return array_slice($apps, 0, self::MAX_APPS);
    }

    /**
     * What `disk_clean` can clear, with whether it's safe to tick for them.
     *
     * @return list<Clearable>
     */
    private function clearable(bool $docker): array
    {
        $clean = is_array($this->result['clean'] ?? null) ? $this->result['clean'] : [];
        $rows = [];
        if ($docker && $this->store !== null) {
            $unused = array_values(array_filter($this->images, fn (array $image) => $image['containers'] === []));
            $kept = array_sum(array_column(array_filter($this->images, fn (array $image) => $image['containers'] !== []), 'own'));
            // Never more than the folder holds: Docker counts shared layers in each.
            $room = max(0, self::int($this->store['bytes'] ?? null) - $this->written() - $kept);
            $images = min($room, (int) array_sum(array_column($unused, 'size')));
            $rows[] = ['key' => 'build_cache', 'bytes' => min($room - $images, self::int($this->store['build_cache']['reclaimable'] ?? null)), 'count' => null, 'safe' => true, 'names' => []];
            $rows[] = ['key' => 'images', 'bytes' => $images, 'count' => count($unused), 'safe' => true,
                'names' => array_map(fn (array $image) => $image['names'][0] ?? substr(str_replace('sha256:', '', $image['id']), 0, 12), $unused),
                'ids' => array_column($unused, 'id')];
        }
        $rows[] = ['key' => 'packages', 'bytes' => self::int($clean['packages'] ?? null), 'count' => null, 'safe' => true, 'names' => []];
        $rows[] = ['key' => 'journal', 'bytes' => self::int($clean['journal'] ?? null), 'count' => null, 'safe' => true, 'names' => []];
        foreach (['old_logs' => true, 'crash_dumps' => false] as $key => $safe) {
            $rows[] = ['key' => $key, 'bytes' => self::int($clean[$key]['bytes'] ?? null), 'count' => self::int($clean[$key]['count'] ?? null), 'safe' => $safe, 'names' => []];
        }
        $logs = self::rows($clean['container_logs'] ?? null);
        $rows[] = ['key' => 'container_logs', 'bytes' => (int) array_sum(array_map(fn (array $log) => self::int($log['bytes'] ?? null), $logs)), 'count' => count($logs), 'safe' => false,
            'names' => array_map(fn (array $log) => (string) ($log['container'] ?? ''), $logs)];

        return array_values(array_filter($rows, fn (array $row) => $row['bytes'] >= self::SMALL));
    }

    /**
     * Each folder without the other listed folders inside it, so nothing is
     * counted twice. Only the ones the scan found.
     *
     * @param  list<string>  $paths
     * @return array<string, int>
     */
    private function own(array $paths): array
    {
        $own = [];
        $paths = array_values(array_filter(array_unique($paths), fn (string $path) => isset($this->sizes[$path])));
        sort($paths);
        $above = [];
        foreach ($paths as $path) {
            while ($above !== [] && ! str_starts_with($path, end($above).'/')) {
                array_pop($above);
            }
            if ($above !== []) {
                $own[end($above)] -= $this->sizes[$path];
            }
            $own[$path] = $this->sizes[$path];
            $above[] = $path;
        }

        return array_map(fn (int $bytes) => max(0, $bytes), $own);
    }

    /**
     * An app ServerOS deployed, a compose project, or a container by itself.
     *
     * @param  array<string, mixed>  $container
     * @param  array<string, mixed>|null  $service
     * @return array{0: string, 1: string, 2: string}
     */
    private function group(array $container, string $name, ?array $service): array
    {
        $app = is_string($container['app'] ?? null) && $container['app'] !== '' ? $container['app'] : (AppReleases::parse($name)['app'] ?? null);
        if ($app !== null) {
            return ["app:{$app}", $this->machine->service_labels["app:{$app}"] ?? $app, 'app'];
        }
        if (is_string($container['project'] ?? null) && $container['project'] !== '') {
            return ["project:{$container['project']}", $container['project'], 'project'];
        }

        return ["container:{$name}", $service === null ? $name : ServiceLabels::display($this->machine, $service), 'container'];
    }

    /**
     * The machine's own folders a container uses, leaving out ones that hold
     * more than its data (a monitor that reads all of /var, say).
     *
     * @param  array<string, mixed>|null  $service
     * @return list<string>
     */
    private function mounts(?array $service): array
    {
        $paths = [];
        $root = $this->dockerRoot();
        $shared = [...self::FILES, ...self::BACKUPS, ...self::APP_DATA, '/var/log', '/usr/lib', $root ?? '/var/lib/docker'];
        foreach (explode(', ', (string) ($service['details']['mounts'] ?? '')) as $mount) {
            $path = rtrim(substr($mount, 0, (int) strrpos($mount, ':')), '/');
            if (! isset($this->sizes[$path]) || ($root !== null && str_starts_with($path, "{$root}/"))) {
                continue;
            }
            foreach ($shared as $folder) {
                if ($path === $folder || str_starts_with($folder, "{$path}/")) {
                    continue 2;
                }
            }
            $paths[] = $path;
        }

        return $paths;
    }

    /** Whether Docker says a container uses the volume, one it didn't list with it. */
    private function mounted(string $volume): bool
    {
        foreach (self::rows($this->store['volumes'] ?? null) as $row) {
            if (($row['name'] ?? null) === $volume) {
                return self::strings($row['containers'] ?? null) !== [];
            }
        }

        return false;
    }

    private function dockerRoot(): ?string
    {
        return is_string($this->store['root'] ?? null) ? rtrim($this->store['root'], '/') : null;
    }

    /** What containers wrote outside their volumes. */
    private function written(): int
    {
        return (int) array_sum(array_map(fn (array $container) => self::int($container['written'] ?? null), self::rows($this->store['container_list'] ?? null)));
    }

    /** @return array<string, mixed> */
    private static function app(string $key, string $name, string $kind): array
    {
        return [
            'key' => $key, 'name' => $name, 'kind' => $kind, 'path' => null, 'image' => null, 'icon' => null, 'service' => null,
            'running' => null, 'count' => 0, 'bytes' => 0, 'data' => 0, 'images' => 0, 'written' => 0, 'logs' => 0,
        ];
    }

    private static function int(mixed $value): int
    {
        return is_int($value) || is_float($value) ? max(0, (int) $value) : 0;
    }

    /** @return list<array<string, mixed>> */
    private static function rows(mixed $value): array
    {
        return array_values(array_filter(is_array($value) ? $value : [], 'is_array'));
    }

    /** @return list<string> */
    private static function strings(mixed $value): array
    {
        return array_values(array_filter(is_array($value) ? $value : [], 'is_string'));
    }
}
