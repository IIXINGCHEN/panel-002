<?php

namespace App\Support\Imports\Coolify;

use App\Support\Deploys\EnvFile;
use App\Support\Images\ImageReference;
use App\Support\Imports\Dokploy\DokploySnapshot;
use App\Support\Imports\ImportFailed;
use App\Support\Integrations\IntegrationFailed;
use App\Support\Integrations\PinnedAddress;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads a Coolify install (v4) through its API with a token that can read
 * secrets (read and read:sensitive), into the same snapshot as Dokploy's, so
 * the preview, the move and the data copy work the same. Coolify's resources
 * become the snapshot's services:
 *
 * - an application: an app from its repository or image, or a Compose app
 *   when its build pack is Docker Compose;
 * - a service (one-click, or a Compose file pasted in): a Compose app from
 *   the file Coolify keeps, with its env (SERVICE_URL_*, SERVICE_PASSWORD_*);
 * - a database (PostgreSQL, MySQL, MariaDB, MongoDB, Redis or Valkey, KeyDB,
 *   Dragonfly, ClickHouse): a database with its credentials. An environment
 *   lists the first five; the rest come from the list of every database.
 *
 * Each keeps Coolify's uuid as its appName: it's the database's host on
 * Coolify's network (what apps' env names), and its container's name.
 * Coolify has filled in shared variables ({{project.X}}) in what it answers.
 *
 * @phpstan-import-type Snapshot from DokploySnapshot
 */
final class CoolifyApi
{
    private const TIMEOUT = 20;

    public const MAX_RESPONSE_BYTES = 4 * 1024 * 1024;

    /** Coolify's lists of databases in an environment, and the snapshot kind each is. */
    private const DATABASES = ['postgresqls' => 'postgres', 'mysqls' => 'mysql', 'mariadbs' => 'mariadb', 'mongodbs' => 'mongo', 'redis' => 'redis'];

    /** Databases an environment doesn't list, by their type in the list of every database, and the snapshot kind each is. */
    private const OTHER_DATABASES = ['standalone-keydb' => 'keydb', 'standalone-dragonfly' => 'dragonfly', 'standalone-clickhouse' => 'clickhouse'];

    /** @var array<int, list<array<string, mixed>>>|null those databases, by the id of their environment, once asked for */
    private ?array $others = null;

    /** @var array<string, array{serverId: string, name: string, ipAddress: string|null}> Coolify's other servers, by uuid; its own host isn't one */
    private array $servers = [];

    public function __construct(private readonly string $url, private readonly string $token) {}

    /** The address as kept: its scheme, host, port and path, without /api or a trailing slash. */
    public static function normalise(string $url): ?string
    {
        return PinnedAddress::normalise($url, '#/api(/.*)?$#');
    }

    /**
     * @return Snapshot
     *
     * @throws ImportFailed
     */
    public function read(): array
    {
        $version = $this->version();
        foreach ($this->list('/servers') as $server) {
            if (is_string($server['uuid'] ?? null) && ($server['is_coolify_host'] ?? false) !== true) {
                $this->servers[$server['uuid']] = [
                    'serverId' => $server['uuid'],
                    'name' => is_string($server['name'] ?? null) ? $server['name'] : 'Server',
                    'ipAddress' => is_string($server['ip'] ?? null) && filter_var($server['ip'], FILTER_VALIDATE_IP) !== false ? $server['ip'] : null,
                ];
            }
        }

        $trees = [];
        $count = 0;
        $skipped = 0;
        foreach ($this->list('/projects') as $project) {
            if (! is_string($project['uuid'] ?? null)) {
                continue;
            }
            $detail = $this->get('/projects/'.rawurlencode($project['uuid']));
            $environments = [];
            $services = [];
            foreach (is_array($detail) ? (array) ($detail['environments'] ?? []) : [] as $environment) {
                if (! is_array($environment) || ! is_string($environment['uuid'] ?? null)) {
                    continue;
                }
                $environments[] = ['environmentId' => $environment['uuid'], 'name' => $environment['name'] ?? 'production', 'env' => ''];
                $resources = $this->get('/projects/'.rawurlencode($project['uuid']).'/'.rawurlencode($environment['uuid']));
                if (! is_array($resources)) {
                    continue;
                }
                $others = is_int($environment['id'] ?? null) ? ($this->others()[$environment['id']] ?? []) : [];
                foreach ($this->rows($resources, $others, DokploySnapshot::MAX_SERVICES - $count, $skipped) as $row) {
                    $services[] = [...$row, 'environmentId' => $environment['uuid']];
                    $count++;
                }
            }
            $trees[] = [
                'project' => ['projectId' => $project['uuid'], 'name' => $project['name'] ?? null, 'env' => ''],
                'tags' => [],
                'environments' => $environments,
                'services' => $services,
            ];
        }

        return DokploySnapshot::make($trees, array_values($this->servers), $version, DokploySnapshot::capped($skipped));
    }

    /**
     * An environment's resources, as the rows DokploySnapshot reads.
     *
     * Each is asked about only once it's known to fit in what one import
     * reads ($room), so one past the limit costs no calls; those are counted
     * in $skipped instead.
     *
     * @param  array<string, mixed>  $resources
     * @param  list<array<string, mixed>>  $others  its databases the environment doesn't list
     * @return list<array<string, mixed>>
     *
     * @throws ImportFailed
     */
    private function rows(array $resources, array $others, int $room, int &$skipped): array
    {
        /** @var list<\Closure(): array<string, mixed>> $pending */
        $pending = [];
        foreach ((array) ($resources['applications'] ?? []) as $app) {
            if (is_array($app) && is_string($app['uuid'] ?? null)) {
                $pending[] = fn () => $this->application($app);
            }
        }
        foreach ((array) ($resources['services'] ?? []) as $service) {
            if (is_array($service) && is_string($service['uuid'] ?? null)) {
                $pending[] = fn () => $this->service($service);
            }
        }
        $seen = [];
        foreach (self::DATABASES as $list => $kind) {
            foreach ((array) ($resources[$list] ?? []) as $database) {
                if (is_array($database) && is_string($database['uuid'] ?? null)) {
                    $pending[] = fn () => $this->database($kind, $database);
                    $seen[$database['uuid']] = true;
                }
            }
        }
        foreach ($others as $database) {
            $kind = self::OTHER_DATABASES[$database['database_type'] ?? null] ?? null;
            if ($kind !== null && is_string($database['uuid'] ?? null) && ! isset($seen[$database['uuid']])) {
                $pending[] = fn () => $this->database($kind, $database);
            }
        }
        $room = max(0, $room);
        $skipped += max(0, count($pending) - $room);

        return array_map(fn (\Closure $row) => $row(), array_slice($pending, 0, $room));
    }

    /**
     * The workspace's KeyDB, Dragonfly and ClickHouse databases, by the id
     * of their environment: Coolify lists them only with every database.
     * A Coolify without that call (it answers 404) has none to add; any
     * other failure fails the read, rather than leave them out unsaid.
     *
     * @return array<int, list<array<string, mixed>>>
     *
     * @throws ImportFailed
     */
    private function others(): array
    {
        if ($this->others !== null) {
            return $this->others;
        }
        $all = $this->list('/databases', optional: true);
        $this->others = [];
        foreach ($all as $database) {
            if (isset(self::OTHER_DATABASES[$database['database_type'] ?? null]) && is_int($database['environment_id'] ?? null)) {
                $this->others[$database['environment_id']][] = $database;
            }
        }

        return $this->others;
    }

    /**
     * @param  array<string, mixed>  $app
     * @return array<string, mixed>
     */
    private function application(array $app): array
    {
        $uuid = (string) $app['uuid'];
        $detail = $this->get('/applications/'.rawurlencode($uuid));
        $detail = is_array($detail) ? [...$app, ...$detail] : $app;
        $pack = (string) ($detail['build_pack'] ?? 'nixpacks');
        $compose = $pack === 'dockercompose';
        $exposed = self::exposed($detail['ports_exposes'] ?? null);

        $row = [
            'kind' => $compose ? 'compose' : 'application',
            ($compose ? 'composeId' : 'applicationId') => $uuid,
            'appName' => $uuid,
            'name' => $detail['name'] ?? $uuid,
            'serverId' => $this->server($detail['destination']['server']['uuid'] ?? null),
            'env' => $this->env('/applications/'.rawurlencode($uuid).'/envs', app: true),
            'domains' => self::domains((string) ($detail['fqdn'] ?? ''), $exposed, $detail['settings']['is_stripprefix_enabled'] ?? null),
            'ports' => self::ports((string) ($detail['ports_mappings'] ?? '')),
            'mounts' => $this->mounts('/applications/'.rawurlencode($uuid).'/storages'),
            'port' => $exposed,
            'replicas' => 1,
            // Counted as lists: Coolify keeps no redirects of its own, and basic auth is one setting.
            'redirects' => [],
            'security' => ($detail['is_http_basic_auth_enabled'] ?? false) === true ? [true] : [],
            'isPreviewDeploymentsActive' => ($detail['settings']['is_preview_deployments_enabled'] ?? false) === true,
            'registryUrl' => null,
        ];

        if ($pack === 'dockerimage') {
            $image = (string) ($detail['docker_registry_image_name'] ?? '');
            $tag = (string) ($detail['docker_registry_image_tag'] ?? '');

            return [...$row, 'sourceType' => 'docker', 'dockerImage' => $tag !== '' && ! str_contains($image, '@') ? "{$image}:{$tag}" : $image];
        }

        $repo = trim((string) ($detail['git_repository'] ?? ''));
        // A Dockerfile written into Coolify, with no repository to build it from.
        if ($repo === '') {
            return [...$row, 'sourceType' => 'inline', 'buildType' => $pack];
        }
        $branch = (string) ($detail['git_branch'] ?? '') ?: null;
        $path = trim((string) ($detail['base_directory'] ?? ''), '/') ?: null;
        $source = (string) ($detail['source_type'] ?? '');
        $sourceId = $detail['source_id'] ?? null;
        $row += match (true) {
            // Coolify's own "Public GitHub" source (id 0) reads public repositories without an app.
            str_ends_with($source, 'GithubApp') && $sourceId !== 0 && $sourceId !== null => ['sourceType' => 'github', 'owner' => strtok($repo, '/') ?: null, 'repository' => self::after($repo, '/'), 'branch' => $branch, 'buildPath' => $path, 'githubId' => (string) $sourceId],
            str_ends_with($source, 'GitlabApp') => ['sourceType' => 'gitlab', 'gitlabPathNamespace' => $repo, 'gitlabBranch' => $branch, 'gitlabBuildPath' => $path, 'gitlabId' => (string) $sourceId],
            default => ['sourceType' => 'git', 'customGitUrl' => self::gitUrl($repo, $detail['private_key_id'] ?? null), 'customGitBranch' => $branch, 'customGitBuildPath' => $path],
        };
        if ($compose) {
            return [...$row, 'composeType' => 'docker-compose', 'composePath' => ltrim((string) ($detail['docker_compose_location'] ?? 'docker-compose.yaml'), '/')];
        }

        return [...$row,
            'buildType' => match ($pack) {
                'static' => 'static',
                'dockerfile' => 'dockerfile',
                'railpack' => 'railpack',
                default => 'nixpacks',
            },
            'dockerfile' => $pack === 'dockerfile' ? ltrim((string) ($detail['dockerfile_location'] ?? 'Dockerfile'), '/') : null,
        ];
    }

    /**
     * A service, one-click or a Compose file pasted in: a Compose app from
     * the file Coolify keeps. Its domains are its containers' own.
     *
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private function service(array $service): array
    {
        $uuid = (string) $service['uuid'];
        $detail = $this->get('/services/'.rawurlencode($uuid));
        $detail = is_array($detail) ? [...$service, ...$detail] : $service;
        $domains = [];
        foreach ((array) ($detail['applications'] ?? []) as $container) {
            if (is_array($container) && is_string($container['name'] ?? null)) {
                foreach (self::domains((string) ($container['fqdn'] ?? ''), null) as $domain) {
                    $domains[] = [...$domain, 'serviceName' => $container['name']];
                }
            }
        }
        $file = (string) ($detail['docker_compose_raw'] ?? '');
        // Every service has a Compose file: an empty one is one the token can't see.
        if ($file === '' && array_key_exists('docker_compose_raw', $detail)) {
            throw self::hidden();
        }

        return [
            'kind' => 'compose',
            'composeId' => $uuid,
            'appName' => $uuid,
            'name' => $detail['name'] ?? $uuid,
            'serverId' => $this->server($detail['server']['uuid'] ?? null),
            'sourceType' => 'raw',
            'composeType' => 'docker-compose',
            'composeFile' => $file !== '' ? self::declareVolumes($file) : null,
            'env' => $this->env('/services/'.rawurlencode($uuid).'/envs'),
            'domains' => $domains,
            'replicas' => 1,
        ];
    }

    /**
     * @param  array<string, mixed>  $database
     * @return array<string, mixed>
     */
    private function database(string $kind, array $database): array
    {
        $uuid = (string) $database['uuid'];
        $detail = $this->get('/databases/'.rawurlencode($uuid));
        $d = is_array($detail) ? [...$database, ...$detail] : $database;
        // Coolify always has a database's address; a token without read:sensitive gets it as null, with its passwords.
        if (array_key_exists('internal_db_url', $d) && $d['internal_db_url'] === null) {
            throw self::hidden();
        }
        $s = fn (string $key): ?string => is_string($d[$key] ?? null) && $d[$key] !== '' ? $d[$key] : null;
        // Coolify's Redis runs Valkey unless it was set to Redis's own image: it moves as the Valkey it is.
        if ($kind === 'redis' && ($image = ImageReference::parse((string) $s('image'))) !== null && $image->repository === 'valkey/valkey') {
            $kind = 'valkey';
        }
        // What apps reach it at, and its logins, as Coolify lays each engine's out.
        $credentials = match ($kind) {
            'postgres' => ['databaseName' => $s('postgres_db'), 'databaseUser' => $s('postgres_user'), 'databasePassword' => $s('postgres_password')],
            'mysql' => ['databaseName' => $s('mysql_database'), 'databaseUser' => $s('mysql_user'), 'databasePassword' => $s('mysql_password'), 'databaseRootPassword' => $s('mysql_root_password')],
            'mariadb' => ['databaseName' => $s('mariadb_database'), 'databaseUser' => $s('mariadb_user'), 'databasePassword' => $s('mariadb_password'), 'databaseRootPassword' => $s('mariadb_root_password')],
            'mongo' => ['databaseName' => $s('mongo_initdb_database'), 'databaseUser' => $s('mongo_initdb_root_username'), 'databasePassword' => $s('mongo_initdb_root_password')],
            // Coolify leaves a Redis password out of its own field but keeps it in the database's address.
            'redis', 'valkey' => ['databasePassword' => $s('redis_password') ?? self::password($s('internal_db_url'))],
            'keydb' => ['databasePassword' => $s('keydb_password') ?? self::password($s('internal_db_url'))],
            'dragonfly' => ['databasePassword' => $s('dragonfly_password') ?? self::password($s('internal_db_url'))],
            'clickhouse' => ['databaseName' => $s('clickhouse_db'), 'databaseUser' => $s('clickhouse_admin_user'), 'databasePassword' => $s('clickhouse_admin_password')],
            default => [],
        };

        return [
            'kind' => $kind,
            $kind.'Id' => $uuid,
            'appName' => $uuid,
            'name' => $d['name'] ?? $uuid,
            'serverId' => $this->server($d['destination']['server']['uuid'] ?? null),
            'dockerImage' => $s('image'),
            'env' => '',
            'externalPort' => ($d['is_public'] ?? false) === true && is_numeric($d['public_port'] ?? null) ? (int) $d['public_port'] : null,
            'mounts' => $this->mounts('/databases/'.rawurlencode($uuid).'/storages'),
            ...array_filter($credentials, fn (?string $v) => $v !== null),
        ];
    }

    /**
     * A resource's own env, as Coolify filled it in, without its copy for
     * preview deploys. A variable with no value is one never set (a Compose
     * file's ${NAME:-default}), so it's left out and its default applies.
     * An app whose every variable comes back without a value is one the
     * token can't see: a token without read:sensitive gets them that way.
     *
     * @throws ImportFailed
     */
    private function env(string $path, bool $app = false): string
    {
        $lines = [];
        $unset = 0;
        foreach ($this->list($path) as $variable) {
            $key = $variable['key'] ?? null;
            if (! is_string($key) || ! preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', $key) || ($variable['is_preview'] ?? false) === true) {
                continue;
            }
            $value = $variable['real_value'] ?? $variable['value'] ?? null;
            if (! is_scalar($value)) {
                $unset++;

                continue;
            }
            $lines[$key] = EnvFile::line($key, (string) $value);
        }
        if ($app && $lines === [] && $unset > 0) {
            throw self::hidden();
        }

        return implode("\n", $lines);
    }

    /**
     * A resource's volumes, folders and files, as Dokploy's mounts are kept.
     * Older Coolify versions have no storages call (it answers 404): then it
     * has none. Any other failure fails the read, so nothing moves without
     * volumes it has.
     *
     * @return list<array<string, mixed>>
     */
    private function mounts(string $path): array
    {
        $storages = $this->get($path, optional: true);
        $mounts = [];
        foreach (is_array($storages) ? (array) ($storages['persistent_storages'] ?? []) : [] as $storage) {
            if (is_array($storage) && is_string($storage['mount_path'] ?? null)) {
                $host = is_string($storage['host_path'] ?? null) && $storage['host_path'] !== '' ? $storage['host_path'] : null;
                $mounts[] = ['type' => $host !== null ? 'bind' : 'volume', 'volumeName' => $storage['name'] ?? null, 'hostPath' => $host, 'mountPath' => $storage['mount_path']];
            }
        }
        foreach (is_array($storages) ? (array) ($storages['file_storages'] ?? []) : [] as $file) {
            if (is_array($file) && is_string($file['mount_path'] ?? null) && ($file['is_directory'] ?? false) !== true) {
                $mounts[] = ['type' => 'file', 'filePath' => basename($file['mount_path']), 'content' => is_string($file['content'] ?? null) ? $file['content'] : null, 'mountPath' => $file['mount_path']];
            }
        }

        return $mounts;
    }

    /** One of Coolify's other servers, or null for its own host, which is the machine the import moves to. */
    private function server(mixed $uuid): ?string
    {
        return is_string($uuid) && isset($this->servers[$uuid]) ? $uuid : null;
    }

    /**
     * Coolify's version, which also tells it's Coolify answering.
     *
     * @throws ImportFailed
     */
    private function version(): string
    {
        $body = $this->get('/version', raw: true);
        $version = trim(is_string($body) ? $body : '', " \n\"");
        if (preg_match('/^v?(\d+\.\d+[0-9A-Za-z.\-]*)$/', $version, $m) !== 1) {
            throw new ImportFailed(self::t('That address answered, but not like Coolify does. Check it’s the address you open Coolify at.'), 'url');
        }
        if ((int) $m[1] < 4) {
            throw new ImportFailed(self::t('ServerOS reads Coolify 4 and later. Update Coolify, then import it.'), 'url');
        }

        return $m[1];
    }

    /**
     * A call that answers with a list.
     *
     * @return list<array<string, mixed>>
     *
     * @throws ImportFailed
     */
    private function list(string $path, bool $optional = false): array
    {
        $body = $this->get($path, optional: $optional);

        return is_array($body) && array_is_list($body) ? array_values(array_filter($body, 'is_array')) : [];
    }

    /**
     * What Coolify answered, decoded (or as text, for /version). A call
     * that's optional answers null when Coolify doesn't have it (404).
     *
     * @throws ImportFailed
     */
    private function get(string $path, bool $raw = false, bool $optional = false): mixed
    {
        $address = "{$this->url}/api/v1{$path}";
        try {
            $options = PinnedAddress::options($address);
        } catch (IntegrationFailed $e) {
            throw new ImportFailed($e->getMessage(), 'url');
        }

        for ($attempt = 1; ; $attempt++) {
            // Stopped once it's more than any answer of Coolify's needs, so a server answering forever can't fill the panel's memory.
            $tooLarge = false;
            $limit = ['progress' => function ($total, $received) use (&$tooLarge) {
                if ($received > self::MAX_RESPONSE_BYTES) {
                    $tooLarge = true;
                    throw new \RuntimeException('Too large.');
                }
            }];
            try {
                $response = Http::withOptions([...$options, ...$limit])
                    ->withToken($this->token)
                    ->accept('application/json')
                    ->timeout(self::TIMEOUT)
                    ->get($address);
            } catch (\Throwable $e) {
                if ($tooLarge) {
                    throw new ImportFailed(self::t('Coolify’s answer for :path was larger than ServerOS reads.', ['path' => $path]));
                }
                if ($e instanceof ConnectionException || $e instanceof TransferException) {
                    throw new ImportFailed(self::t('ServerOS couldn’t reach Coolify at that address. Check it’s right and that this panel can reach it.'), 'url');
                }

                throw $e;
            }
            $wait = (int) ($response->header('Retry-After') ?: 2);
            if ($response->status() === 429 && $attempt < 4 && $wait <= 10) {
                sleep(max(1, $wait));

                continue;
            }
            break;
        }

        if ($response->status() === 401) {
            throw new ImportFailed(self::t('Coolify turned down that API token. Make a new one in Coolify under Keys & Tokens, API tokens, with read and read:sensitive.'), 'api_key');
        }
        if ($response->status() === 403) {
            throw new ImportFailed(self::t('Coolify’s API is off, or doesn’t take calls from this panel. In Coolify, turn on the API under Settings, Advanced, and allow this panel’s address.'), 'url');
        }
        if ($response->status() === 404 && $optional) {
            return null;
        }
        if ($response->status() === 404 && ($path === '/version' || $path === '/projects')) {
            throw new ImportFailed(self::t('That address answered, but not like Coolify does. Check it’s the address you open Coolify at.'), 'url');
        }
        if (strlen($response->body()) > self::MAX_RESPONSE_BYTES) {
            throw new ImportFailed(self::t('Coolify’s answer for :path was larger than ServerOS reads.', ['path' => $path]));
        }
        if (! $response->successful()) {
            throw new ImportFailed(self::t('Coolify answered :path with an error (:status).', ['path' => $path, 'status' => (string) $response->status()]));
        }
        if ($raw) {
            return $response->body();
        }
        $body = $response->json();
        if ($body === null) {
            throw new ImportFailed(self::t('That address answered, but not like Coolify does. Check it’s the address you open Coolify at.'), 'url');
        }

        return $body;
    }

    /**
     * Its domains: Coolify keeps them as one comma-separated line of
     * addresses, a port on one being the container's port it goes to.
     * Whether it takes a path off before the app sees it is a setting, only
     * known when its answer has it.
     *
     * @return list<array{host: string, path: string, stripPath: bool|null, port: int|null, https: bool}>
     */
    private static function domains(string $fqdn, ?int $exposed, mixed $strip = null): array
    {
        $domains = [];
        foreach (array_filter(array_map('trim', explode(',', $fqdn))) as $address) {
            $parts = parse_url(str_contains($address, '://') ? $address : "http://{$address}");
            $host = $parts === false ? '' : strtolower((string) ($parts['host'] ?? ''));
            if ($parts === false || $host === '') {
                continue;
            }
            $domains[] = [
                'host' => $host,
                'path' => (string) ($parts['path'] ?? '') ?: '/',
                'stripPath' => is_bool($strip) ? $strip : null,
                'port' => isset($parts['port']) ? (int) $parts['port'] : $exposed,
                'https' => strtolower((string) ($parts['scheme'] ?? 'http')) === 'https',
            ];
        }

        return $domains;
    }

    /**
     * The Compose file with every named volume its services use declared:
     * Coolify keeps a one-click service's file without its top-level
     * volumes and adds them when it deploys, and Compose won't run a file
     * that uses a volume it doesn't declare. A file it can't read is kept
     * as it is, for the move to say so.
     */
    private static function declareVolumes(string $file): string
    {
        try {
            $compose = Yaml::parse($file);
        } catch (ParseException) {
            return $file;
        }
        if (! is_array($compose) || ! is_array($compose['services'] ?? null)) {
            return $file;
        }
        $declared = is_array($compose['volumes'] ?? null) ? $compose['volumes'] : [];
        $missing = [];
        foreach ($compose['services'] as $service) {
            foreach (is_array($service) && is_array($service['volumes'] ?? null) ? $service['volumes'] : [] as $volume) {
                // name:/path, not ./folder:/path, /folder:/path, ${VAR}:/path or an anonymous /path.
                $source = match (true) {
                    is_string($volume) && str_contains($volume, ':') => explode(':', $volume, 2)[0],
                    is_array($volume) && ($volume['type'] ?? 'volume') === 'volume' => $volume['source'] ?? null,
                    default => null,
                };
                if (is_string($source) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*$/', $source) === 1 && ! array_key_exists($source, $declared)) {
                    $missing[$source] = [];
                }
            }
        }
        if ($missing === []) {
            return $file;
        }
        $compose['volumes'] = $declared + $missing;

        return Yaml::dump($compose, 10, 2);
    }

    /** The first port it says it listens on (Coolify's "3000,8080"). */
    private static function exposed(mixed $ports): ?int
    {
        $first = trim(explode(',', is_scalar($ports) ? (string) $ports : '')[0]);

        return ctype_digit($first) && (int) $first > 0 && (int) $first < 65536 ? (int) $first : null;
    }

    /**
     * Ports it publishes on the server, from Coolify's "8080:80,5353:53/udp".
     *
     * @return list<array{publishedPort: int, targetPort: int, protocol: string}>
     */
    private static function ports(string $mappings): array
    {
        $ports = [];
        foreach (array_filter(array_map('trim', explode(',', $mappings))) as $mapping) {
            if (preg_match('/^(?:[\d.]+:)?(\d+):(\d+)(?:\/(tcp|udp))?$/', $mapping, $m) === 1) {
                $ports[] = ['publishedPort' => (int) $m[1], 'targetPort' => (int) $m[2], 'protocol' => $m[3] ?? 'tcp'];
            }
        }

        return $ports;
    }

    /** A repository's address to clone: https for owner/name, as it is otherwise. */
    private static function gitUrl(string $repo, mixed $privateKey): string
    {
        if (preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo) === 1 && $privateKey === null) {
            return "https://github.com/{$repo}";
        }

        return $repo;
    }

    private static function after(string $text, string $separator): ?string
    {
        $at = strpos($text, $separator);

        return $at === false ? null : (substr($text, $at + 1) ?: null);
    }

    /** The password in a database's address (redis://default:secret@host:6379/0). */
    private static function password(?string $url): ?string
    {
        $password = $url === null ? null : parse_url($url, PHP_URL_PASS);

        return is_string($password) && $password !== '' ? rawurldecode($password) : null;
    }

    private static function hidden(): ImportFailed
    {
        return new ImportFailed(self::t('That API token can’t see secrets, so the apps would move without their env and passwords. Make one in Coolify under Keys & Tokens, API tokens, with read and read:sensitive.'), 'api_key');
    }

    /** @param  array<string, string>  $replace */
    private static function t(string $text, array $replace = []): string
    {
        return is_string($line = __($text, $replace)) ? $line : $text;
    }
}
