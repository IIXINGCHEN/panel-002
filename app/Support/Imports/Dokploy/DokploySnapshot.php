<?php

namespace App\Support\Imports\Dokploy;

/**
 * What an import read from Dokploy, in one shape whichever way it was read
 * (its API or an export file): projects, their environments and services,
 * and the servers they run on. Dokploy's rows are kept to what moving them
 * needs; secrets (env, database passwords, registry passwords) stay in, which
 * is why the snapshot is only ever stored encrypted and never sent to a page.
 *
 * @phpstan-type Domain array{host: string, path: string, strip: bool|null, internal: string, port: int|null, https: bool, service: string|null}
 * @phpstan-type Mount array{type: string, name: string|null, hostPath: string|null, filePath: string|null, content: string|null, mountPath: string}
 * @phpstan-type Port array{published: int, target: int, protocol: string}
 * @phpstan-type Service array{id: string, kind: string, name: string, appName: string, server: string|null, source: string|null, repo: string|null, branch: string|null, path: string|null, gitProvider: bool, image: string|null, build: string|null, dockerfile: string|null, composeType: string|null, composeFile: string|null, composePath: string|null, env: string, domains: list<Domain>, mounts: list<Mount>, ports: list<Port>, port: int|null, replicas: int, redirects: int, security: int, previews: bool, registry: bool, database: array<string, string>, externalPort: int|null}
 * @phpstan-type Environment array{id: string, name: string, env: string, services: list<Service>}
 * @phpstan-type Project array{id: string, name: string, env: string, tags: list<array{name: string, color: string|null}>, environments: list<Environment>}
 * @phpstan-type Server array{id: string, name: string, ip: string|null}
 * @phpstan-type Snapshot array{version: string|null, projects: list<Project>, servers: list<Server>, warnings: list<string>}
 */
final class DokploySnapshot
{
    public const KINDS = ['application', 'compose', 'postgres', 'mysql', 'mariadb', 'mongo', 'redis', 'valkey', 'keydb', 'dragonfly', 'clickhouse', 'libsql'];

    /** The most services one import reads. */
    public const MAX_SERVICES = 300;

    /** The most an import keeps, as JSON: every service's settings and env, which is a few kilobytes each. */
    public const MAX_BYTES = 8 * 1024 * 1024;

    /**
     * @param  list<array<string, mixed>>  $trees  one per project: a project row with its environments, and the services as export files list them (each with its kind and environmentId)
     * @param  list<array<string, mixed>>  $servers
     * @param  list<string>  $warnings
     * @return Snapshot
     */
    public static function make(array $trees, array $servers = [], ?string $version = null, array $warnings = []): array
    {
        $projects = [];
        $count = 0;
        $skipped = 0;
        foreach ($trees as $tree) {
            $project = is_array($tree['project'] ?? null) ? $tree['project'] : [];
            $environments = [];
            foreach ((array) ($tree['environments'] ?? []) as $environment) {
                if (! is_array($environment) || ! is_string($environment['environmentId'] ?? null)) {
                    continue;
                }
                $environments[$environment['environmentId']] = [
                    'id' => $environment['environmentId'],
                    'name' => self::text($environment['name'] ?? null, 'production'),
                    'env' => self::text($environment['env'] ?? null),
                    'services' => [],
                ];
            }
            foreach ((array) ($tree['services'] ?? []) as $row) {
                if (! is_array($row)) {
                    continue;
                }
                if ($count >= self::MAX_SERVICES) {
                    $skipped++;

                    continue;
                }
                $environmentId = $row['environmentId'] ?? null;
                $service = self::service($row);
                if ($service === null || ! is_string($environmentId) || ! isset($environments[$environmentId])) {
                    continue;
                }
                $environments[$environmentId]['services'][] = $service;
                $count++;
            }
            $projects[] = [
                'id' => self::text($project['projectId'] ?? null),
                'name' => self::text($project['name'] ?? null, 'Dokploy project'),
                'env' => self::text($project['env'] ?? null),
                'tags' => array_values(array_filter(array_map(
                    fn ($tag) => is_array($tag) && is_string($tag['name'] ?? null) && $tag['name'] !== ''
                        ? ['name' => mb_substr($tag['name'], 0, 60), 'color' => is_string($tag['color'] ?? null) ? $tag['color'] : null]
                        : null,
                    (array) ($tree['tags'] ?? []),
                ))),
                'environments' => array_values($environments),
            ];
        }

        return [
            'version' => $version,
            'projects' => $projects,
            'servers' => array_values(array_filter(array_map(fn (array $server) => is_string($server['serverId'] ?? null) ? [
                'id' => $server['serverId'],
                'name' => self::text($server['name'] ?? null, 'Server'),
                'ip' => is_string($server['ipAddress'] ?? null) && $server['ipAddress'] !== '' ? $server['ipAddress'] : null,
            ] : null, $servers))),
            'warnings' => array_values(array_unique([...$warnings, ...self::capped($skipped)])),
        ];
    }

    /**
     * Says so when there were more services than one import reads.
     *
     * @return list<string>
     */
    public static function capped(int $skipped): array
    {
        if ($skipped === 0) {
            return [];
        }
        $said = __('ServerOS reads :max services at most, so :count more aren’t shown here.', ['max' => (string) self::MAX_SERVICES, 'count' => (string) $skipped]);

        return [is_string($said) ? $said : 'ServerOS reads '.self::MAX_SERVICES." services at most, so {$skipped} more aren’t shown here."];
    }

    /**
     * How many services a snapshot holds.
     *
     * @param  Snapshot  $snapshot
     */
    public static function count(array $snapshot): int
    {
        $count = 0;
        foreach ($snapshot['projects'] as $project) {
            foreach ($project['environments'] as $environment) {
                $count += count($environment['services']);
            }
        }

        return $count;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return Service|null
     */
    private static function service(array $row): ?array
    {
        $kind = $row['kind'] ?? null;
        if (! in_array($kind, self::KINDS, true)) {
            return null;
        }
        $id = $row[$kind.'Id'] ?? null;
        $appName = $row['appName'] ?? null;
        if (! is_string($appName) || $appName === '') {
            return null;
        }
        $app = $kind === 'application' || $kind === 'compose';
        $source = $app ? self::text($row['sourceType'] ?? null, $kind === 'compose' ? 'raw' : 'docker') : null;
        [$repo, $branch, $path] = $app ? self::repository($source, $row) : [null, null, null];

        return [
            'id' => is_string($id) && $id !== '' ? $id : $appName,
            'kind' => $kind,
            'name' => self::text($row['name'] ?? null, $appName),
            'appName' => $appName,
            'server' => is_string($row['serverId'] ?? null) && $row['serverId'] !== '' ? $row['serverId'] : null,
            'source' => $source,
            'repo' => $repo,
            'branch' => $branch,
            'path' => $path,
            'gitProvider' => array_filter([$row['githubId'] ?? null, $row['gitlabId'] ?? null, $row['giteaId'] ?? null, $row['bitbucketId'] ?? null]) !== []
                || is_array($row['github'] ?? null) || is_array($row['gitlab'] ?? null),
            'image' => is_string($row['dockerImage'] ?? null) && $row['dockerImage'] !== '' ? $row['dockerImage'] : null,
            'build' => $kind === 'application' && $source !== 'docker' ? self::text($row['buildType'] ?? null, 'nixpacks') : null,
            'dockerfile' => is_string($row['dockerfile'] ?? null) && $row['dockerfile'] !== '' ? $row['dockerfile'] : null,
            'composeType' => $kind === 'compose' ? self::text($row['composeType'] ?? null, 'docker-compose') : null,
            'composeFile' => $kind === 'compose' && is_string($row['composeFile'] ?? null) && $row['composeFile'] !== '' ? $row['composeFile'] : null,
            'composePath' => $kind === 'compose' && is_string($row['composePath'] ?? null) && $row['composePath'] !== '' ? $row['composePath'] : null,
            'env' => self::text($row['env'] ?? null),
            'domains' => array_values(array_filter(array_map(fn ($d) => is_array($d) && is_string($d['host'] ?? null) && $d['host'] !== '' && ($d['domainType'] ?? null) !== 'preview' ? [
                'host' => strtolower($d['host']),
                'path' => self::sitePath($d['path'] ?? null),
                // Null when the platform doesn't say.
                'strip' => is_bool($d['stripPath'] ?? null) ? $d['stripPath'] : null,
                'internal' => self::sitePath($d['internalPath'] ?? null),
                'port' => is_int($d['port'] ?? null) ? $d['port'] : null,
                'https' => ($d['https'] ?? false) === true,
                'service' => is_string($d['serviceName'] ?? null) && $d['serviceName'] !== '' ? $d['serviceName'] : null,
            ] : null, (array) ($row['domains'] ?? [])))),
            'mounts' => array_values(array_filter(array_map(fn ($m) => is_array($m) && is_string($m['mountPath'] ?? null) && in_array($m['type'] ?? null, ['bind', 'volume', 'file'], true) ? [
                'type' => $m['type'],
                'name' => is_string($m['volumeName'] ?? null) && $m['volumeName'] !== '' ? $m['volumeName'] : null,
                'hostPath' => is_string($m['hostPath'] ?? null) && $m['hostPath'] !== '' ? $m['hostPath'] : null,
                'filePath' => is_string($m['filePath'] ?? null) && $m['filePath'] !== '' ? $m['filePath'] : null,
                'content' => is_string($m['content'] ?? null) ? $m['content'] : null,
                'mountPath' => $m['mountPath'],
            ] : null, (array) ($row['mounts'] ?? [])))),
            'ports' => array_values(array_filter(array_map(fn ($p) => is_array($p) && is_int($p['publishedPort'] ?? null) && is_int($p['targetPort'] ?? null) ? [
                'published' => $p['publishedPort'],
                'target' => $p['targetPort'],
                'protocol' => ($p['protocol'] ?? 'tcp') === 'udp' ? 'udp' : 'tcp',
            ] : null, (array) ($row['ports'] ?? [])))),
            // The port it listens on, when the platform keeps it apart from its domains (Coolify does).
            'port' => is_int($row['port'] ?? null) && $row['port'] > 0 && $row['port'] < 65536 ? $row['port'] : null,
            'replicas' => is_int($row['replicas'] ?? null) ? max(1, $row['replicas']) : 1,
            'redirects' => count((array) ($row['redirects'] ?? [])),
            'security' => count((array) ($row['security'] ?? [])),
            'previews' => ($row['isPreviewDeploymentsActive'] ?? false) === true,
            'registry' => array_filter([$row['registryId'] ?? null, $row['registry'] ?? null, $row['registryUrl'] ?? null]) !== [],
            'database' => array_filter([
                'name' => $row['databaseName'] ?? null,
                'user' => $row['databaseUser'] ?? null,
                'password' => $row['databasePassword'] ?? null,
                'rootPassword' => $row['databaseRootPassword'] ?? null,
            ], fn ($v) => is_string($v) && $v !== ''),
            'externalPort' => is_int($row['externalPort'] ?? null) ? $row['externalPort'] : null,
        ];
    }

    /**
     * Where an app's code comes from: a repository it names, its branch, and
     * the folder in it to build.
     *
     * @param  array<string, mixed>  $row
     * @return array{0: string|null, 1: string|null, 2: string|null}
     */
    private static function repository(?string $source, array $row): array
    {
        $s = fn (string $key) => is_string($row[$key] ?? null) && trim($row[$key]) !== '' ? trim($row[$key]) : null;
        $join = fn (?string $owner, ?string $name) => $owner !== null && $name !== null ? "{$owner}/{$name}" : $name;

        return match ($source) {
            'github' => [$join($s('owner'), $s('repository')), $s('branch'), $s('buildPath')],
            'gitlab' => [$s('gitlabPathNamespace') ?? $join($s('gitlabOwner'), $s('gitlabRepository')), $s('gitlabBranch'), $s('gitlabBuildPath')],
            'gitea' => [$join($s('giteaOwner'), $s('giteaRepository')), $s('giteaBranch'), $s('giteaBuildPath')],
            'bitbucket' => [$join($s('bitbucketOwner'), $s('bitbucketRepositorySlug') ?? $s('bitbucketRepository')), $s('bitbucketBranch'), $s('bitbucketBuildPath')],
            'git' => [$s('customGitUrl'), $s('customGitBranch'), $s('customGitBuildPath')],
            default => [null, null, null],
        };
    }

    /** A path on a domain, like `/docs` with no slash at the end, or `/` for all of it. */
    private static function sitePath(mixed $path): string
    {
        return '/'.trim(is_string($path) ? $path : '', '/');
    }

    private static function text(mixed $value, string $default = ''): string
    {
        return is_string($value) && trim($value) !== '' ? $value : $default;
    }
}
