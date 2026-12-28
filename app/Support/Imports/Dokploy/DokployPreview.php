<?php

namespace App\Support\Imports\Dokploy;

use App\Models\Machine;
use App\Models\Workspace;
use App\Support\DaemonJobQueue;
use App\Support\Integrations\GitLab\GitLabRepositories;
use App\Support\Projects\Placement;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * What an import would do with each Dokploy service: the ServerOS app it
 * becomes, and whether it's ready to move, needs something first (a git
 * connection, a server joined, a domain freed), or can't move yet. It reads
 * the snapshot and the workspace and changes nothing.
 *
 * @phpstan-import-type Snapshot from DokploySnapshot
 * @phpstan-import-type Service from DokploySnapshot
 *
 * @phpstan-type Note array{tone: string, text: string}
 * @phpstan-type ComposeData array{shared: list<string>, wiped: list<string>, outside: list<string>, kept: list<string>, own: bool}
 * @phpstan-type Row array{key: string, project: string, environment: string, name: string, kind: string, type: string, from: string|null, target: string, state: string, notes: list<Note>, domains: list<string>, server: string|null}
 */
final class DokployPreview
{
    public const READY = 'ready';

    public const INPUT = 'input';

    public const SKIP = 'skip';

    public const DATABASES = ['postgres' => 'PostgreSQL', 'mysql' => 'MySQL', 'mariadb' => 'MariaDB', 'mongo' => 'MongoDB', 'redis' => 'Redis', 'valkey' => 'Valkey', 'keydb' => 'KeyDB', 'dragonfly' => 'Dragonfly', 'clickhouse' => 'ClickHouse', 'libsql' => 'LibSQL'];

    /** Where the daemon keeps each app's folder: a Compose app runs from compose/ in it. */
    private const APPS = '/var/lib/serveros/apps';

    private const BUILDERS = ['nixpacks' => 'Nixpacks', 'heroku_buildpacks' => 'Heroku buildpacks', 'paketo_buildpacks' => 'Paketo buildpacks', 'static' => 'a static build'];

    /** @var list<string> */
    private array $names;

    /** @var array<string, string> domain => the app on the machine that serves it */
    private array $domains;

    /** @var array<string, string> domain => the app in this import that takes it first */
    private array $claimed = [];

    /** @var array<string, bool> GitHub account => whether it's limited to chosen repositories */
    private array $githubAccounts = [];

    private bool $gitlab;

    /** @var array<string, Machine> Dokploy server id => the workspace machine at its address */
    private array $joined = [];

    /** @var array<string, string> */
    private array $serverNames = [];

    /**
     * @param  Snapshot  $snapshot
     * @param  list<string>  $own  apps this import already put on the machine, which don't count as taken
     * @param  array<string, string>  $pinned  the name each service this import is moving or has moved has, by key: it keeps it, and nothing else gets it
     * @param  string  $platform  the name of the platform it was read from (Platform::name), in what it says
     */
    public function __construct(private readonly array $snapshot, Workspace $workspace, private readonly ?Machine $machine, array $own = [], private readonly array $pinned = [], private readonly string $platform = 'Dokploy')
    {
        $this->names = $machine === null ? [] : array_values(array_unique([...array_diff(Placement::taken($machine)['services'], $own), ...array_values($pinned)]));
        $this->domains = $machine === null ? [] : array_filter(array_column(Placement::domains($machine), 'app', 'domain'), fn (string $app) => ! in_array($app, $own, true));
        foreach ($workspace->githubInstallations()->get() as $installation) {
            $login = strtolower($installation->account_login);
            // One unlimited installation for the account is enough.
            $this->githubAccounts[$login] = ($this->githubAccounts[$login] ?? true) && $installation->repository_ids !== null;
        }
        $this->gitlab = $workspace->integrations()->where('provider', GitLabRepositories::PROVIDER)->exists();
        $machines = $workspace->machines()->get(['id', 'name', 'ip_address']);
        foreach ($snapshot['servers'] as $server) {
            $this->serverNames[$server['id']] = $server['name'];
            $match = $server['ip'] === null ? null : $machines->first(fn (Machine $m) => $m->ip_address === $server['ip']);
            if ($match !== null) {
                $this->joined[$server['id']] = $match;
            }
        }
    }

    /**
     * @return array{rows: list<Row>, counts: array{ready: int, input: int, skip: int}, projects: int, domains: int, databases: int, warnings: list<string>}
     */
    public function build(): array
    {
        $rows = [];
        $services = [];
        foreach ($this->snapshot['projects'] as $project) {
            foreach ($project['environments'] as $environment) {
                foreach ($environment['services'] as $service) {
                    $rows[] = $this->row($project['name'], $environment['name'], $service);
                    $services[] = $service;
                }
            }
        }
        $rows = $this->addresses($rows, $services);
        $count = fn (string $state) => count(array_filter($rows, fn (array $row) => $row['state'] === $state));
        $counts = ['ready' => $count(self::READY), 'input' => $count(self::INPUT), 'skip' => $count(self::SKIP)];
        $warnings = $this->snapshot['warnings'];
        if (collect($rows)->contains(fn (array $row) => in_array($row['kind'], ['application', 'compose'], true) && $row['state'] !== self::SKIP)) {
            // Its databases here are new, but what it reaches outside the machine is the one Dokploy's copy uses.
            $warnings[] = self::t('A moved app runs next to :platform’s copy with the same env, so both copies use anything outside the machine at once: a managed database, a queue, S3, scheduled jobs, mail.', ['platform' => $this->platform]);
        }

        return [
            'rows' => $rows,
            'counts' => $counts,
            'projects' => count($this->snapshot['projects']),
            'domains' => array_sum(array_map(fn (array $row) => count($row['domains']), $rows)),
            'databases' => count(array_filter($rows, fn (array $row) => isset(self::DATABASES[$row['kind']]))),
            'warnings' => $warnings,
        ];
    }

    /**
     * @param  Service  $service
     * @return Row
     */
    private function row(string $project, string $environment, array $service): array
    {
        $kind = $service['kind'];
        $blocked = [];
        $needs = [];
        $notes = [];

        if ($service['server'] !== null && ! isset($this->joined[$service['server']])) {
            $needs[] = $this->t('Runs on the :platform server :name. Join it to ServerOS first.', ['name' => $this->serverNames[$service['server']] ?? $service['server'], 'platform' => $this->platform]);
        }

        if ($kind === 'application' || $kind === 'compose') {
            $git = match ($service['source']) {
                'github' => $this->hasGitHub($service['repo']) ? null : [self::INPUT, $this->t('Connect GitHub for :owner so ServerOS can build it.', ['owner' => strtok((string) $service['repo'], '/') ?: 'this repository'])],
                'gitlab' => $this->gitlab ? null : [self::INPUT, $this->t('Connect GitLab so ServerOS can build it.')],
                'gitea' => [self::SKIP, $this->t('Apps from Gitea can’t be imported yet.')],
                'bitbucket' => [self::SKIP, $this->t('Apps from Bitbucket can’t be imported yet.')],
                // Over https it may well be public; over SSH it needs a key.
                'git' => str_starts_with((string) $service['repo'], 'http')
                    ? ['warn', $this->t('If :repo is private, add a ServerOS deploy key to it.', ['repo' => self::bare($service['repo'])])]
                    : [self::INPUT, $this->t('Add a ServerOS deploy key to :repo.', ['repo' => self::bare($service['repo']) ?? 'its repository'])],
                'drop' => [self::INPUT, $this->t('It was deployed from an uploaded file. Upload its code again.')],
                // Coolify: a Dockerfile written into it, with no repository to build from.
                'inline' => [self::SKIP, $this->t('It builds from a Dockerfile kept in :platform, not a repository. Put the Dockerfile in a repository, then read it again.', ['platform' => $this->platform])],
                default => null,
            };
            $owner = explode('/', (string) $service['repo'])[0];
            if ($service['source'] === 'github' && $git === null && ($this->githubAccounts[strtolower($owner)] ?? false) === true) {
                $notes[] = ['tone' => 'warn', 'text' => $this->t('ServerOS’s GitHub app sees only chosen repositories of :owner. Check :repo is one of them.', ['owner' => $owner, 'repo' => (string) $service['repo']])];
            }
            if ($git !== null && $git[0] === self::SKIP) {
                $blocked[] = $git[1];
            } elseif ($git !== null && $git[0] === self::INPUT) {
                $needs[] = $git[1];
            } elseif ($git !== null) {
                $notes[] = ['tone' => 'warn', 'text' => $git[1]];
            }
            if ($service['registry']) {
                $needs[] = $this->t('Sign in to its image registry again in ServerOS.');
            }
        }
        if ($kind === 'application' && $service['build'] !== null && isset(self::BUILDERS[$service['build']])) {
            $notes[] = ['tone' => 'warn', 'text' => $this->t('Builds with Railpack instead of :builder.', ['builder' => self::BUILDERS[$service['build']]])];
        }
        if ($kind === 'compose' && self::clashes($service['composeFile'])) {
            $notes[] = ['tone' => 'warn', 'text' => $this->t('Its Compose file publishes ports on the machine or names its containers, which :platform’s copy is still using, so it may not start until :platform’s copy stops.', ['platform' => $this->platform])];
        }
        $target = $this->pinned["{$kind}:{$service['id']}"] ?? $this->target($service['name'], $service['appName']);
        if ($kind === 'compose') {
            // Where its data is depends on the folder the daemon runs it from, which is named after the app.
            $data = self::composeData($service['composeFile'], $target);
            array_push($needs, ...self::composeWaits($data, $this->platform));
            if ($data['own']) {
                $notes[] = ['tone' => 'warn', 'text' => $this->t('Its volumes start empty here. Their files stay with :platform’s copy.', ['platform' => $this->platform])];
            }
            foreach ($data['kept'] as $path) {
                $notes[] = ['tone' => 'warn', 'text' => $this->t('Its folder :path starts empty here. :platform’s copy keeps its files.', ['path' => $path, 'platform' => $this->platform])];
            }
        }
        if ($kind === 'compose' && $service['composeType'] === 'stack') {
            $notes[] = ['tone' => 'warn', 'text' => $this->t('A Swarm stack: it runs as Compose, without its deploy: settings.')];
        }
        // A database here runs its engine's official image on Dokploy's tag; an image with more in it (pgvector,
        // PostGIS) or from elsewhere may hold data that image can't load.
        if (isset(DokployMove::DATABASES[$kind]) && $service['image'] !== null && DokployMove::officialTag($service) === null) {
            $needs[] = $this->t('It runs :image, not the official :engine image ServerOS uses, so its data might not load here. Move it yourself, or use the official image in :platform and read it again.', ['image' => $service['image'], 'engine' => self::DATABASES[$kind], 'platform' => $this->platform]);
        }
        if ($kind === 'libsql') {
            $notes[] = ['tone' => 'warn', 'text' => $this->t('Runs from its image, since ServerOS has no LibSQL template.')];
        }
        // ServerOS's ClickHouse publishes its HTTP port; Coolify's address for it is the native one.
        if ($kind === 'clickhouse') {
            $notes[] = ['tone' => 'warn', 'text' => $this->t('It takes HTTP on port 8123 here. Apps that use its native port 9000 need pointing at it once it’s moved.')];
        }
        if ($service['replicas'] > 1) {
            $notes[] = ['tone' => 'warn', 'text' => $this->t('Runs as one container instead of :count replicas.', ['count' => (string) $service['replicas']])];
        }
        // Only a named volume comes along, as a new one of the app's own: what's in Dokploy's stays there. A database's
        // data moves in a later step.
        foreach ($service['mounts'] as $mount) {
            if ($mount['type'] === 'volume' && isset(DokployMove::DATABASES[$kind])) {
                continue;
            }
            $notes[] = ['tone' => 'warn', 'text' => match ($mount['type']) {
                'bind' => $this->t('Its bind mount of :from at :to doesn’t come along, so it starts without those files.', ['from' => (string) $mount['hostPath'], 'to' => $mount['mountPath']]),
                'file' => $this->t('Its file at :path doesn’t come along. Add it again after it moves.', ['path' => $mount['mountPath']]),
                default => $this->t('Its volume at :path starts empty here. Its files stay with :platform’s copy.', ['path' => $mount['mountPath'], 'platform' => $this->platform]),
            }];
        }
        $published = array_map(fn (array $p) => $p['published'], $service['ports']);
        if ($service['externalPort'] !== null) {
            $published[] = $service['externalPort'];
        }
        if ($published !== []) {
            $notes[] = ['tone' => 'warn', 'text' => $this->t('Its open port :ports isn’t opened on ServerOS. Apps in the project still reach it.', ['ports' => implode(', ', $published)])];
        }
        if ($service['redirects'] > 0 || $service['security'] > 0) {
            $notes[] = ['tone' => 'warn', 'text' => $this->t('Set up its redirects and basic auth again after it moves.')];
        }
        if ($service['previews']) {
            $notes[] = ['tone' => 'info', 'text' => $this->t('Preview deployments become this project’s previews.')];
        }

        if ($target !== self::slug($service['name'], $service['appName'])) {
            $notes[] = ['tone' => 'info', 'text' => $this->t('Named :name, since that name is taken.', ['name' => $target])];
        }

        $state = $blocked !== [] ? self::SKIP : ($needs !== [] ? self::INPUT : self::READY);

        return [
            'key' => "{$kind}:{$service['id']}",
            'project' => $project,
            'environment' => $environment,
            'name' => $service['name'],
            'kind' => $kind,
            'type' => self::DATABASES[$kind] ?? ($kind === 'compose' ? 'Compose' : 'App'),
            'from' => $this->from($service),
            'target' => $target,
            'state' => $state,
            'notes' => [
                ...array_map(fn (string $text) => ['tone' => 'bad', 'text' => $text], $blocked),
                ...array_map(fn (string $text) => ['tone' => 'input', 'text' => $text], $needs),
                ...$notes,
            ],
            'domains' => array_values(array_unique(array_map(self::address(...), $service['domains']))),
            'server' => $service['server'] === null ? null : ($this->joined[$service['server']]->name ?? $this->serverNames[$service['server']] ?? null),
        ];
    }

    /**
     * What each service's domains need, once every service has its name. A
     * domain goes to one app on a machine: the one that has all of it. One
     * that only has a path on it goes along all the same, saying how to
     * serve that path here.
     *
     * @param  list<Row>  $rows
     * @param  list<Service>  $services  in the same order
     * @return list<Row>
     */
    private function addresses(array $rows, array $services): array
    {
        $needs = [];
        $notes = [];
        // Whole domains first, wherever they are in the import.
        foreach ($services as $i => $service) {
            foreach (self::hosts($service, whole: true) as $host) {
                if (isset($this->domains[$host])) {
                    $needs[$i][] = $this->t(':domain is already served by :app on this machine.', ['domain' => $host, 'app' => $this->domains[$host]]);
                } elseif (isset($this->claimed[$host])) {
                    $needs[$i][] = $this->t(':domain is also used by :app in this import. A domain goes to one app on a machine.', ['domain' => $host, 'app' => $this->claimed[$host]]);
                } elseif ($rows[$i]['state'] !== self::SKIP) {
                    $this->claimed[$host] = $rows[$i]['target'];
                }
            }
        }

        $taken = [];
        foreach ($services as $i => $service) {
            $whole = self::hosts($service, whole: true);
            $target = $rows[$i]['target'];
            foreach ($service['domains'] as $domain) {
                $host = $domain['host'];
                $address = self::address($domain);
                if ($domain['path'] === '/' || isset($taken[$address][$i])) {
                    continue;
                }
                $says = ['address' => $address, 'domain' => $host, 'path' => $domain['path'], 'platform' => $this->platform];
                if (isset($taken[$address])) {
                    $needs[$i][] = $this->t(':domain is also used by :app in this import. A domain goes to one app on a machine.', ['domain' => $address, 'app' => (string) reset($taken[$address])]);

                    continue;
                }
                if ($rows[$i]['state'] === self::SKIP) {
                    continue;
                }
                $taken[$address][$i] = $target;
                if (in_array($host, $whole, true)) {
                    // One app answers the domain and the path: Dokploy can send them to different ports or containers of it.
                    $main = collect($service['domains'])->first(fn (array $d) => $d['host'] === $host && $d['path'] === '/');
                    if ($main !== null && ($main['port'] !== $domain['port'] || $main['service'] !== $domain['service'])) {
                        $notes[$i][] = $this->t('On :platform, :address goes to another part of this app. Here all of :domain goes to one port of it.', $says);
                    }

                    continue;
                }
                $owner = $this->domains[$host] ?? $this->claimed[$host] ?? null;
                if ($owner === null) {
                    // Nothing has the rest of the domain, so this can.
                    $this->claimed[$host] = $target;
                    $notes[$i][] = $this->t('On :platform it only answers at :address. Here it gets every path on :domain.', $says);
                } elseif ($owner !== $target) {
                    $notes[$i][] = match (true) {
                        ! $this->routesPaths() => $this->t('On :platform it answers at :address. A domain goes to one app here, so give it a domain of its own.', $says),
                        $domain['strip'] === true => $this->t('It answers at :address, with :path taken off. Once both have moved, open :app’s site settings, send :path to :target and choose Take the path off.', [...$says, 'app' => $owner, 'target' => $target]),
                        $domain['strip'] === null => $this->t('It answers at :address. Once both have moved, open :app’s site settings and send :path to :target. If :platform took the path off, choose Take the path off too.', [...$says, 'app' => $owner, 'target' => $target]),
                        default => $this->t('It answers at :address. Once both have moved, open :app’s site settings and send :path to :target.', [...$says, 'app' => $owner, 'target' => $target]),
                    };
                }
                if ($domain['internal'] !== '/') {
                    $notes[$i][] = $this->t(':platform adds :path to what it’s asked at :address. ServerOS doesn’t, so the app has to answer without it.', [...$says, 'path' => $domain['internal']]);
                }
            }
        }

        foreach ($rows as $i => $row) {
            $first = count(array_filter($row['notes'], fn (array $note) => in_array($note['tone'], ['bad', 'input'], true)));
            array_splice($row['notes'], $first, 0, array_map(fn (string $text) => ['tone' => 'input', 'text' => $text], array_values(array_unique($needs[$i] ?? []))));
            $row['notes'] = [...$row['notes'], ...array_map(fn (string $text) => ['tone' => 'warn', 'text' => $text], $notes[$i] ?? [])];
            if ($row['state'] === self::READY && isset($needs[$i])) {
                $row['state'] = self::INPUT;
            }
            $rows[$i] = $row;
        }

        return $rows;
    }

    /** Whether the machine it moves to can send a path on a domain to another app. */
    private function routesPaths(): bool
    {
        return $this->machine === null ? DaemonJobQueue::sitePathsReleased() : DaemonJobQueue::canRoutePaths($this->machine);
    }

    /**
     * @param  Service  $service
     * @return list<string>
     */
    private static function hosts(array $service, bool $whole): array
    {
        return array_values(array_unique(array_column(array_filter($service['domains'], fn (array $d) => ($d['path'] === '/') === $whole), 'host')));
    }

    /** @param  array{host: string, path: string}  $domain */
    private static function address(array $domain): string
    {
        return $domain['host'].($domain['path'] === '/' ? '' : $domain['path']);
    }

    /**
     * Where a service comes from, in a few words: a repository and branch, or
     * an image.
     *
     * @param  Service  $service
     */
    private function from(array $service): ?string
    {
        if (($repo = self::bare($service['repo'])) !== null) {
            return $service['branch'] === null ? $repo : "{$repo} @ {$service['branch']}";
        }
        if ($service['image'] !== null) {
            return $service['image'];
        }

        return match ($service['source']) {
            'raw' => $this->t('Compose file in :platform', ['platform' => $this->platform]),
            'drop' => $this->t('Uploaded code'),
            default => null,
        };
    }

    /**
     * A repository address without the credentials a git URL can carry:
     * a user and token (https://user:token@host/repo.git), or a query or
     * fragment (?token=…).
     */
    private static function bare(?string $repo): ?string
    {
        return $repo === null ? null : (string) preg_replace(['#^([a-z][a-z0-9+.-]*://)[^/@]*@#i', '#[?\#].*$#'], ['$1', ''], $repo);
    }

    private function hasGitHub(?string $repo): bool
    {
        $owner = strtolower((string) strtok((string) $repo, '/'));

        return $owner !== '' && isset($this->githubAccounts[$owner]);
    }

    /**
     * The app name it takes on ServerOS: its Dokploy name, made one ServerOS
     * accepts, with a number on the end when the machine or this import
     * already has it.
     */
    private function target(string $name, string $appName): string
    {
        $base = self::slug($name, $appName);
        $target = $base;
        for ($n = 2; in_array($target, $this->names, true); $n++) {
            $suffix = "-{$n}";
            $target = substr($base, 0, 63 - strlen($suffix)).$suffix;
        }
        $this->names[] = $target;

        return $target;
    }

    /**
     * Whether a Compose file publishes a port on the machine, or names a
     * container: both are the ones Dokploy's running copy has.
     */
    private static function clashes(?string $file): bool
    {
        try {
            $compose = $file === null ? null : Yaml::parse($file);
        } catch (ParseException) {
            return false;
        }
        foreach (is_array($compose) ? (array) ($compose['services'] ?? []) : [] as $definition) {
            if (! is_array($definition)) {
                continue;
            }
            if (isset($definition['container_name'])) {
                return true;
            }
            foreach ((array) ($definition['ports'] ?? []) as $port) {
                // "8080:80", "127.0.0.1:8080:80" or { published: 8080 }; a bare "80" publishes nothing fixed.
                if ((is_array($port) && isset($port['published'])) || (is_scalar($port) && str_contains((string) $port, ':'))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Where a Compose file keeps its data, for a copy run here as $app.
     *
     * - Shared: what Dokploy's running copy has open too. Host paths it
     *   mounts (an absolute one, or one from a variable); volumes it takes
     *   from outside the file, gives a name, or puts on a host path, a share
     *   or another driver; and volumes it takes from other containers.
     * - Wiped: folders inside the one the daemon runs it from, which every
     *   deploy replaces with an empty one.
     * - Outside: folders above the app's own, where other apps keep theirs.
     * - Kept: folders in the app's own one, beside where it runs from, which
     *   last from deploy to deploy and are its alone.
     * - Own: volumes of its own, which a copy here gets new and empty.
     *
     * @return ComposeData
     */
    public static function composeData(?string $file, string $app): array
    {
        $data = ['shared' => [], 'wiped' => [], 'outside' => [], 'kept' => [], 'own' => false];
        try {
            $compose = $file === null ? null : Yaml::parse($file);
        } catch (ParseException) {
            return $data;
        }
        if (! is_array($compose)) {
            return $data;
        }
        foreach (is_array($compose['volumes'] ?? null) ? $compose['volumes'] : [] as $name => $definition) {
            if (is_array($definition) && (! empty($definition['external']) || isset($definition['name']) || ! empty($definition['driver_opts'])
                || (isset($definition['driver']) && $definition['driver'] !== 'local'))) {
                $data['shared'][] = (string) $name;
            }
        }
        // The daemon runs a Compose app from compose/ in the app's folder, and puts a new one there on every deploy.
        $folder = self::APPS.'/'.$app;
        $base = "{$folder}/compose";
        foreach ((array) ($compose['services'] ?? []) as $definition) {
            if (! is_array($definition)) {
                continue;
            }
            foreach ((array) ($definition['volumes_from'] ?? []) as $from) {
                // "service[:mode]" or "container:name[:mode]".
                $data['shared'][] = 'volumes_from: '.preg_replace('#:(ro|rw)$#', '', (string) $from);
            }
            foreach ((array) ($definition['volumes'] ?? []) as $volume) {
                // "source:target[:mode]", or { type, source, target }; a target alone is an anonymous volume.
                [$type, $source] = is_array($volume)
                    ? [(string) ($volume['type'] ?? 'volume'), is_scalar($volume['source'] ?? null) ? (string) $volume['source'] : null]
                    : [null, str_contains((string) $volume, ':') ? explode(':', (string) $volume, 2)[0] : null];
                if ($source === null || $source === '' || $type === 'tmpfs') {
                    continue;
                }
                $type ??= preg_match('#^[/.~$]#', $source) === 1 ? 'bind' : 'volume';
                if ($type !== 'bind') {
                    $data['own'] = $data['own'] || ! in_array($source, $data['shared'], true);

                    continue;
                }
                if (preg_match('#^[/~$]#', $source) === 1) {
                    $data['shared'][] = $source;

                    continue;
                }
                $path = self::resolve($base, $source);
                $data[match (true) {
                    $path === $base || str_starts_with($path, "{$base}/") => 'wiped',
                    $path === $folder || str_starts_with($path, "{$folder}/") => 'kept',
                    default => 'outside',
                }][] = $source;
            }
        }

        return [
            'shared' => array_values(array_unique($data['shared'])),
            'wiped' => array_values(array_unique($data['wiped'])),
            'outside' => array_values(array_unique($data['outside'])),
            'kept' => array_values(array_unique($data['kept'])),
            'own' => $data['own'],
        ];
    }

    /**
     * A relative path from the folder $base, with its "." and ".." worked out.
     */
    private static function resolve(string $base, string $path): string
    {
        $parts = [];
        foreach (explode('/', "{$base}/{$path}") as $segment) {
            if ($segment === '..') {
                array_pop($parts);
            } elseif ($segment !== '' && $segment !== '.') {
                $parts[] = $segment;
            }
        }

        return '/'.implode('/', $parts);
    }

    /**
     * Why a Compose app waits, from where it keeps its data: on what Dokploy's
     * copy has open, in the folder every deploy empties, or among other apps'.
     *
     * @param  ComposeData  $data
     * @param  string  $platform  the platform it was read from, by name
     * @return list<string>
     */
    public static function composeWaits(array $data, string $platform = 'Dokploy'): array
    {
        $waits = [];
        if ($data['shared'] !== []) {
            $waits[] = self::t('Its Compose file uses :what, which :platform’s copy also uses, and two copies on the same files can corrupt them. Give it volumes of its own in :platform, then read it again.', ['what' => implode(', ', $data['shared']), 'platform' => $platform]);
        }
        if ($data['wiped'] !== []) {
            $waits[] = self::t('Its Compose file keeps files in :paths, in the folder ServerOS empties on every deploy. Give it a named volume in :platform, then read it again.', ['paths' => implode(', ', $data['wiped']), 'platform' => $platform]);
        }
        if ($data['outside'] !== []) {
            $waits[] = self::t('Its Compose file mounts :paths, outside its own folder on the machine, where other apps keep their files. Give it a named volume in :platform, then read it again.', ['paths' => implode(', ', $data['outside']), 'platform' => $platform]);
        }

        return $waits;
    }

    private static function slug(string $name, string $fallback): string
    {
        foreach ([$name, $fallback] as $candidate) {
            $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($candidate)), '-');
            if ($slug !== '') {
                if (! preg_match('/^[a-z]/', $slug)) {
                    $slug = "app-{$slug}";
                }

                return rtrim(substr($slug, 0, 63), '-');
            }
        }

        return 'app';
    }

    /** @param  array<string, string>  $replace */
    private static function t(string $text, array $replace = []): string
    {
        return is_string($line = __($text, $replace)) ? $line : $text;
    }
}
