<?php

namespace App\Support\Imports\Dokploy;

use App\Mcp\ToolError;
use App\Mcp\Tools\Deploy\RefResolver;
use App\Models\Activity;
use App\Models\ContainerRegistry;
use App\Models\DaemonJob;
use App\Models\Import;
use App\Models\ImportItem;
use App\Models\Machine;
use App\Models\Project;
use App\Models\ProjectEnvironment;
use App\Models\User;
use App\Support\DaemonFacts;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\AppDeploys;
use App\Support\Deploys\DeployRequest;
use App\Support\Deploys\EnvFile;
use App\Support\Deploys\HostControl;
use App\Support\Images\ImageReference;
use App\Support\Imports\Imports;
use App\Support\Imports\Platform;
use App\Support\Projects\Placement;
use App\Support\Projects\ProjectActions;
use App\Support\Projects\ProjectNetwork;
use App\Support\ServiceTemplates\ServiceTemplateCatalog;
use App\Support\ServiceTemplates\TemplateDeployment;
use App\Support\Tags\Tags;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Moves an import's ready services onto its machine, next to Dokploy: it
 * makes the projects, environments and tags, then deploys each service as a
 * ServerOS app with its env, but no domain, so Dokploy keeps serving until
 * the domains switch. Databases are made empty with Dokploy's credentials,
 * and apps are pointed at them; their data moves in a later step.
 *
 * Each step is an ImportItem, so a second run skips what's done and tries
 * again what failed. A service that can't move fails on its own, and the
 * rest go on.
 *
 * @phpstan-import-type Snapshot from DokploySnapshot
 * @phpstan-import-type Service from DokploySnapshot
 * @phpstan-import-type Row from DokployPreview
 */
final class DokployMove
{
    /**
     * The databases an import moves, as ServerOS's templates, the node kind
     * they make, and the image the template runs (on Docker Hub, unless it
     * says which registries hand it out).
     */
    public const DATABASES = [
        'postgres' => ['template' => 'postgres', 'kind' => 'database', 'image' => 'library/postgres'],
        'mysql' => ['template' => 'mysql', 'kind' => 'database', 'image' => 'library/mysql'],
        'mariadb' => ['template' => 'mariadb', 'kind' => 'database', 'image' => 'library/mariadb'],
        'mongo' => ['template' => 'mongodb', 'kind' => 'database', 'image' => 'library/mongo'],
        'redis' => ['template' => 'redis', 'kind' => 'cache', 'image' => 'library/redis'],
        'valkey' => ['template' => 'valkey', 'kind' => 'cache', 'image' => 'valkey/valkey'],
        'keydb' => ['template' => 'keydb', 'kind' => 'cache', 'image' => 'eqalpha/keydb'],
        // Dragonfly's own registry hands out the image GitHub's does, which the template runs.
        'dragonfly' => ['template' => 'dragonfly', 'kind' => 'cache', 'image' => 'dragonflydb/dragonfly', 'registries' => ['ghcr.io', 'docker.dragonflydb.io']],
        'clickhouse' => ['template' => 'clickhouse', 'kind' => 'database', 'image' => 'clickhouse/clickhouse-server'],
    ];

    /** Builders that become Railpack here; Dockerfile stays itself. */
    private const RAILPACK = ['nixpacks', 'heroku_buildpacks', 'paketo_buildpacks', 'static', 'railpack'];

    /** @var array<string, array{host: string, port: int, default: int}> a database's Dokploy appName => where apps reach it here, moved or moving in this run */
    private array $moved = [];

    /** The name of the platform the import was read from, in what it says. */
    private string $platform = 'Dokploy';

    /** @var array<string, int> a database moving in this run, by key => the port it takes */
    private array $planned = [];

    /** @var list<int> ports Dokploy's services publish on the machine, which its running copies still hold */
    private array $dokployPorts = [];

    /** @var list<int> ports a database here doesn't take: Dokploy's, and whatever else the machine says listens */
    private array $busyPorts = [];

    public function __construct(
        private readonly ProjectActions $projects,
        private readonly ProjectNetwork $network,
        private readonly DaemonJobQueue $queue,
        private readonly ServiceTemplateCatalog $catalog,
        private readonly RefResolver $refs,
    ) {}

    /**
     * Moves every service the preview calls ready and that isn't moving or
     * moved already, until $until (a microtime) if it's given: then it stops
     * between services and says there's more, for the next run to go on.
     * Compose apps move only when $compose says whoever asked may run what a
     * Compose file can (the page, or an MCP key allowed to run commands).
     *
     * @return array{started: int, more: bool}
     */
    public function run(Import $import, User $user, ?float $until = null, bool $compose = false): array
    {
        $machine = $import->machine;
        $snapshot = $import->snapshot;
        if ($machine === null || $snapshot === null || $import->status !== Import::READY) {
            throw new RuntimeException('That import isn’t ready to move.');
        }
        self::assertOwnMachine($import, $machine);
        // Before anything is made: a machine that can't take work would leave projects with every service failed.
        if (($reason = $this->queue->unavailable($machine)) !== null) {
            throw new RuntimeException($reason);
        }

        $this->platform = Platform::name($import->platform);
        $rows = collect((new DokployPreview($snapshot, $import->workspace, $machine, Imports::own($import), Imports::pinned($import), $this->platform))->build()['rows'])->keyBy('key');
        $items = $import->items()->with('job')->get()->keyBy('key');
        $this->ports($snapshot, $machine);
        // Where every database is, or will be, before any app's settings are made: an app can use a database in a
        // project read after its own.
        $this->plan($snapshot, $machine, $rows, $items);
        $started = 0;
        $more = false;
        $touched = [];

        $services = [];
        foreach ($snapshot['projects'] as $source) {
            $project = $this->project($import, $user, $source, $items);
            $touched[$project->id] = $project;
            foreach ($source['environments'] as $environment) {
                $this->environment($import, $project, $environment, $items);
                foreach ($environment['services'] as $service) {
                    $services[] = [$source, $project, $environment, $service];
                }
            }
        }
        // Every project's databases first, so an app never goes out before the database it's pointed at.
        usort($services, fn (array $a, array $b) => (int) ! isset(self::DATABASES[$a[3]['kind']]) <=> (int) ! isset(self::DATABASES[$b[3]['kind']]));

        foreach ($services as [$source, $project, $environment, $service]) {
            $key = "{$service['kind']}:{$service['id']}";
            $row = $rows[$key] ?? null;
            $item = $items[$key] ?? null;
            if ($row === null || $row['state'] !== DokployPreview::READY || in_array($item?->state, [ImportItem::DEPLOYING, ImportItem::DONE], true)) {
                continue;
            }
            if ($service['kind'] === 'compose' && ! $compose) {
                $items[$key] = ImportItem::query()->updateOrCreate(['import_id' => $import->id, 'key' => $key], [
                    'project_id' => $project->id,
                    'service' => $row['target'],
                    'state' => ImportItem::FAILED,
                    'error' => __('Moving a Compose app takes a connection allowed to run commands. Move it from the import page.'),
                ]);

                continue;
            }
            if ($until !== null && microtime(true) >= $until) {
                $more = true;
                break;
            }
            $before = $item?->job?->command['job']['port'] ?? null;
            $target = $this->environment($import, $project, $environment, $items);
            $item = ImportItem::query()->updateOrCreate(['import_id' => $import->id, 'key' => $key], [
                'project_id' => $project->id,
                'environment_id' => $target->id,
                'service' => $row['target'],
                'state' => ImportItem::DEPLOYING,
                'error' => null,
                'daemon_job_id' => null,
            ]);
            try {
                $this->deploy($import, $user, $machine, $project, $target, $source, $environment, $service, $item, $this->planned[$key] ?? null);
                $started++;
                if (isset(self::DATABASES[$service['kind']])) {
                    $this->movedAfter($snapshot, $items, $service, is_int($before) ? $before : null);
                }
            } catch (ValidationException $e) {
                $item->forceFill(['state' => ImportItem::FAILED, 'error' => collect($e->errors())->flatten()->first() ?? $e->getMessage()])->save();
            } catch (RuntimeException|ToolError $e) {
                $item->forceFill(['state' => ImportItem::FAILED, 'error' => $e->getMessage()])->save();
            }
            if ($item->state === ImportItem::FAILED && isset(self::DATABASES[$service['kind']])) {
                // Nothing went out, so the apps after it keep Dokploy's name for it, and say so once it moves.
                unset($this->moved[$service['appName']]);
            }
        }

        foreach ($touched as $project) {
            $this->network->sync($project, $user);
        }
        $import->forceFill(['moved_at' => now()])->save();

        return ['started' => $started, 'more' => $more];
    }

    /**
     * The machine is still the workspace's: one moved to another workspace
     * since it was chosen isn't deployed onto.
     *
     * @throws RuntimeException
     */
    public static function assertOwnMachine(Import $import, Machine $machine): void
    {
        if ($machine->workspace_id !== $import->workspace_id) {
            throw new RuntimeException(__(':machine isn’t in this workspace any more. Choose another machine to move it to.', ['machine' => $machine->name]));
        }
    }

    /**
     * The ServerOS project for a Dokploy project: made the first time, with
     * its tags, and found again by its item after that.
     *
     * @param  array<string, mixed>  $source
     * @param  Collection<string, ImportItem>  $items
     */
    private function project(Import $import, User $user, array $source, Collection $items): Project
    {
        $key = 'project:'.$source['id'];
        $existing = $items->get($key)?->project;
        if ($existing instanceof Project) {
            return $existing;
        }

        $name = mb_substr((string) $source['name'], 0, 80);
        $taken = $import->workspace->projects()->pluck('name')->map(fn (string $n) => mb_strtolower($n))->all();
        for ($n = 2, $try = $name; in_array(mb_strtolower($try), $taken, true); $n++) {
            $try = "{$name} {$n}";
        }
        try {
            $project = $this->projects->create($import->workspace, $user, $try);
        } catch (ValidationException $e) {
            throw new RuntimeException(__('ServerOS couldn’t make the project :name: :why', ['name' => $try, 'why' => collect($e->errors())->flatten()->first() ?? $e->getMessage()]));
        }
        // Kept straight away, so a run after one that stopped here finds it, rather than making "Name 2".
        $items[$key] = ImportItem::query()->updateOrCreate(['import_id' => $import->id, 'key' => $key], ['project_id' => $project->id, 'state' => ImportItem::DONE]);
        if ($source['tags'] !== []) {
            try {
                DB::transaction(function () use ($import, $project, $source) {
                    $tags = Tags::resolve($import->workspace, array_column($source['tags'], 'name'), create: true);
                    Tags::change($import->workspace, 'project', [$project->id], add: $tags);
                });
            } catch (ValidationException) {
                // A tag ServerOS won't take (a name too long, say) leaves the project untagged, not unmoved.
            }
        }

        return $project;
    }

    /**
     * The project's environment for a Dokploy one: production is the one the
     * project starts with, and the others are made next to it.
     *
     * @param  array<string, mixed>  $source
     * @param  Collection<string, ImportItem>  $items
     */
    private function environment(Import $import, Project $project, array $source, Collection $items): ProjectEnvironment
    {
        $key = 'environment:'.$source['id'];
        $id = $items->get($key)?->environment_id;
        if ($id !== null && ($found = $project->environments()->find($id)) instanceof ProjectEnvironment) {
            return $found;
        }

        $production = $project->production();
        // As long as an environment's name can be (project_environments.name).
        $name = mb_substr((string) $source['name'], 0, 40);
        $environment = match (true) {
            strcasecmp($name, 'production') === 0 => $production,
            default => $project->environments()->whereRaw('lower(name) = ?', [mb_strtolower($name)])->first()
                ?? $project->environments()->create(['name' => $name, 'position' => $project->environments()->max('position') + 1, 'source_id' => $production->id]),
        };
        $items[$key] = ImportItem::query()->updateOrCreate(['import_id' => $import->id, 'key' => $key], ['project_id' => $project->id, 'environment_id' => $environment->id, 'state' => ImportItem::DONE]);

        return $environment;
    }

    /**
     * Queues one service's deploy and puts it on its project.
     *
     * @param  array<string, mixed>  $source  the Dokploy project
     * @param  array<string, mixed>  $environment  the Dokploy environment
     * @param  Service  $service
     * @param  int|null  $port  the port a database had before, when it's tried again
     */
    private function deploy(Import $import, User $user, Machine $machine, Project $target, ProjectEnvironment $place, array $source, array $environment, array $service, ImportItem $item, ?int $port = null): void
    {
        $name = (string) $item->service;
        $env = $this->env($source, $environment, $service);
        DeployRequest::assertDocker($machine, $user);

        $database = self::DATABASES[$service['kind']] ?? null;
        $template = $database === null ? null : ($this->catalog->find($database['template']) ?? throw new RuntimeException("ServerOS has no {$database['template']} template."));
        // On its project before its deploy goes out: if that can't be saved, nothing is deploying without it.
        $created = $target->nodes()->create(['machine_id' => $machine->id, 'environment_id' => $place->id, 'name' => $name,
            'kind' => $database['kind'] ?? 'app', 'template' => $template?->slug]);
        $item->forceFill(['project_node_id' => $created->id])->save();
        try {
            if ($template !== null) {
                // Its own port from a deploy that failed and was taken off is still its to use.
                $port ??= Placement::freePort($machine, $template->port, $this->busyPorts);
                // On Dokploy's version of it, so its data loads; the preview waits on an image that isn't the official one.
                $deployment = new TemplateDeployment($template, $machine, ['service' => $name, 'port' => $port, 'env' => self::credentials($service), 'tag' => self::officialTag($service)]);
                $job = $this->queue->deploy($machine, $user, $deployment->job(), trigger: Imports::trigger($import));
                $this->remember($machine, $service, $port, $template->port);
            } elseif ($service['kind'] === 'compose') {
                $job = $this->queue->deploy($machine, $user, $this->composeJob($name, $service, $env), trigger: Imports::trigger($import));
            } else {
                [$job, $branch] = $this->appJob($import, $user, $machine, $name, $service, $env);
                if ($branch !== null) {
                    AppDeploys::rememberBranch($machine, $name, $branch);
                }
            }
        } catch (\Throwable $e) {
            // Nothing went out, so it comes off its project again.
            $created->delete();
            $item->forceFill(['project_node_id' => null])->save();

            throw $e;
        }
        $item->forceFill(['daemon_job_id' => $job->id])->save();
        Activity::record($import->workspace, 'import.service', $service['name'], $machine, $user, ['as' => $name, 'project' => $target->name, 'platform' => $import->platform]);
    }

    /**
     * An app from an image or a repository, through the templates the deploy
     * dialog uses, with the build Dokploy had (Railpack for what it built
     * with Nixpacks or buildpacks).
     *
     * @param  Service  $service
     * @param  array<string, string>  $env
     * @return array{0: DaemonJob, 1: string|null}
     */
    private function appJob(Import $import, User $user, Machine $machine, string $name, array $service, array $env): array
    {
        $port = $service['domains'][0]['port'] ?? $service['port'] ?? ($service['ports'][0]['target'] ?? null);
        $repo = match ($service['source']) {
            'github' => $service['repo'] === null ? null : "https://github.com/{$service['repo']}.git",
            'git' => $service['repo'],
            default => null,
        };
        $image = in_array($service['source'], ['docker', null], true) || $service['kind'] === 'libsql' ? $service['image'] : null;

        if ($image !== null) {
            $template = $this->catalog->find('docker-image') ?? throw new RuntimeException('ServerOS has no docker-image template.');
            $build = ['image' => $image, 'volumes' => self::volumes($service)];
        } elseif ($repo !== null && str_starts_with($repo, 'https://')) {
            $dockerfile = $service['build'] === 'dockerfile' || ($service['build'] !== null && ! in_array($service['build'], self::RAILPACK, true));
            $template = $this->catalog->find($dockerfile ? 'custom-dockerfile' : 'auto-build') ?? throw new RuntimeException('ServerOS has no template to build it.');
            $build = array_filter([
                'dockerfile' => $dockerfile && $service['dockerfile'] !== null && $service['dockerfile'] !== 'Dockerfile' ? $service['dockerfile'] : null,
                'volumes' => self::volumes($service),
            ], fn ($v) => $v !== null && $v !== []);
        } else {
            throw new RuntimeException(match ($service['source']) {
                'gitlab' => __('Apps from GitLab move in a later step.'),
                'drop' => __('Upload its code again to move it.'),
                default => __('Only https git addresses can be moved for now.'),
            });
        }
        DeployRequest::assertTemplateSupported($machine, $template);

        $data = array_filter([
            'service' => $name,
            'port' => is_int($port) ? $port : null,
            'repo' => $template->isApp() ? $repo : null,
            'base_dir' => $template->isApp() && $service['path'] !== null && trim($service['path'], '/') !== '' ? trim($service['path'], '/') : null,
            'extra_env' => self::dotenv($env),
            'build' => $build,
        ], fn ($v) => $v !== null && $v !== '' && $v !== []);

        $branch = null;
        if ($template->isApp()) {
            DeployRequest::assertPublicRepo((string) $repo);
            $resolved = $this->refs->resolve((string) $repo, $service['branch'], $import->workspace);
            $data['commit'] = $resolved['commit'];
            $branch = $resolved['ref'];
        }
        $data = Validator::make($data, DeployRequest::templateRules($template), DeployRequest::templateMessages())->validate();
        $deployment = new TemplateDeployment($template, $machine, $data);
        $deployment->check();

        return [$this->queue->deploy($machine, $user, $deployment->job(), trigger: Imports::trigger($import)), $branch];
    }

    /**
     * A Compose app from the file Dokploy kept, without what Dokploy added
     * to it: its Traefik labels, its network, and a stack's deploy settings.
     *
     * @param  Service  $service
     * @param  array<string, string>  $env
     * @return array<string, mixed>
     */
    private function composeJob(string $name, array $service, array $env): array
    {
        if ($service['composeFile'] === null) {
            throw new RuntimeException(__('Its Compose file is in a repository. Deploy that repository’s Compose file from ServerOS for now.'));
        }
        try {
            $compose = Yaml::parse($service['composeFile']);
        } catch (ParseException) {
            throw new RuntimeException(__('ServerOS couldn’t read its Compose file.'));
        }
        if (! is_array($compose) || ! is_array($compose['services'] ?? null)) {
            throw new RuntimeException(__('ServerOS couldn’t read its Compose file.'));
        }
        // Its preview waits on these too: two copies on one data directory corrupt it, and a folder emptied on every
        // deploy, or another app's, loses or mixes its files.
        if (($waits = DokployPreview::composeWaits(DokployPreview::composeData($service['composeFile'], $name), $this->platform)) !== []) {
            throw new RuntimeException($waits[0]);
        }
        $original = $compose;
        foreach ($compose['services'] as $key => $definition) {
            if (! is_array($definition)) {
                continue;
            }
            unset($definition['deploy']);
            if (is_array($definition['labels'] ?? null)) {
                $labels = array_filter($definition['labels'], fn ($value, $label) => ! str_starts_with(is_int($label) ? (string) $value : (string) $label, 'traefik.'), ARRAY_FILTER_USE_BOTH);
                $definition['labels'] = array_is_list($definition['labels']) ? array_values($labels) : $labels;
                if ($definition['labels'] === []) {
                    unset($definition['labels']);
                }
            }
            if (is_array($definition['networks'] ?? null)) {
                $networks = array_is_list($definition['networks'])
                    ? array_values(array_filter($definition['networks'], fn ($n) => $n !== 'dokploy-network'))
                    : array_diff_key($definition['networks'], ['dokploy-network' => true]);
                $definition['networks'] = $networks;
                if ($networks === []) {
                    unset($definition['networks']);
                }
            }
            $compose['services'][$key] = $definition;
        }
        if (is_array($compose['networks'] ?? null)) {
            unset($compose['networks']['dokploy-network']);
            if ($compose['networks'] === []) {
                unset($compose['networks']);
            }
        }
        // Written again only when something came out: a round trip can change dates and empty lists.
        $file = $compose === $original ? $service['composeFile'] : Yaml::dump($compose, 8, 2);
        // Refused for everyone, not only connections without "Run commands": a file read from Dokploy is checked by a person first.
        if (HostControl::inFiles([$file])) {
            throw new RuntimeException(__('Its Compose file can control the machine (the Docker socket or privileged), so deploy it yourself after checking it.'));
        }

        return [
            'type' => 'deploy',
            'service' => $name,
            'repo' => '',
            'commit' => sha1("dokploy-compose\n".$file),
            'files' => ['compose.yaml' => $file],
            'compose_file' => 'compose.yaml',
            'dockerfile' => null,
            'env' => $env,
            'health' => null,
            'domains' => [],
            'port' => null,
        ];
    }

    /**
     * A service's env as Dokploy gives it to the service: its own, with
     * `${{project.X}}` and `${{environment.X}}` filled in, and every database
     * moving or moved pointed at where it is here.
     *
     * @param  array<string, mixed>  $project
     * @param  array<string, mixed>  $environment
     * @param  Service  $service
     * @return array<string, string>
     */
    private function env(array $project, array $environment, array $service): array
    {
        $raw = self::resolved($project, $environment, $service);
        $env = [];
        foreach ($raw as $key => $value) {
            foreach ($this->moved as $from => $to) {
                $value = self::pointAt($value, $from, $to);
            }
            $env[$key] = $value;
        }
        // A host on its own (DB_HOST=shop-db) with its port beside it (DB_PORT=5432): the port goes with it.
        foreach ($raw as $key => $value) {
            $to = $this->moved[$value] ?? null;
            if ($to === null || ! preg_match('/^(.*)HOST$/i', $key, $m)) {
                continue;
            }
            foreach ([$m[1].'PORT', $m[1].'port'] as $portKey) {
                if (($raw[$portKey] ?? null) === (string) $to['default']) {
                    $env[$portKey] = (string) $to['port'];
                }
            }
        }

        return $env;
    }

    /**
     * A service's own env, with `${{project.X}}` and `${{environment.X}}`
     * filled in from its project's and environment's.
     *
     * @param  array<string, mixed>  $project
     * @param  array<string, mixed>  $environment
     * @param  Service  $service
     * @return array<string, string>
     */
    private static function resolved(array $project, array $environment, array $service): array
    {
        $shared = ['project' => EnvFile::parse((string) $project['env'])['variables'], 'environment' => EnvFile::parse((string) $environment['env'])['variables']];
        $raw = [];
        foreach (EnvFile::parse($service['env'])['variables'] as $key => $value) {
            $raw[$key] = (string) preg_replace_callback('/\$\{\{\s*(project|environment)\.([A-Za-z_][A-Za-z0-9_]*)\s*\}\}/', fn (array $m) => (string) ($shared[$m[1]][$m[2]] ?? ''), (string) $value);
        }

        return $raw;
    }

    /**
     * A value with a database's Dokploy hostname pointed at where it is here:
     * the host alone, or host and port, wherever it's a host. Not a URL's
     * scheme (postgres://) or its user (postgres:secret@), which can share
     * the name of an app called "postgres".
     *
     * @param  array{host: string, port: int, default: int}  $to
     */
    private static function pointAt(string $value, string $from, array $to): string
    {
        $value = (string) preg_replace('/(?<![A-Za-z0-9_.-])'.preg_quote($from, '/').':'.$to['default'].'(?![0-9])(?![^@\s\/?#]*@)/', $to['host'].':'.$to['port'], $value);

        return (string) preg_replace(self::host($from), $to['host'], $value);
    }

    /**
     * The ports a database here stays off: those Dokploy's services publish
     * (a Postgres on 5432, say), which its running copies hold, and whatever
     * the machine last said is listening.
     *
     * @param  Snapshot  $snapshot
     */
    private function ports(array $snapshot, Machine $machine): void
    {
        $dokploy = [];
        foreach ($snapshot['projects'] as $project) {
            foreach ($project['environments'] as $environment) {
                foreach ($environment['services'] as $service) {
                    array_push($dokploy, ...array_column($service['ports'], 'published'));
                    if ($service['externalPort'] !== null) {
                        $dokploy[] = $service['externalPort'];
                    }
                }
            }
        }
        $listening = [];
        foreach ($machine->inventory['listeners'] ?? [] as $listener) {
            if (is_array($listener) && is_numeric($listener['port'] ?? null)) {
                $listening[] = (int) $listener['port'];
            }
        }
        $this->dokployPorts = array_values(array_unique($dokploy));
        $this->busyPorts = array_values(array_unique([...$dokploy, ...$listening]));
    }

    /** Whether a deploy failed because its port was taken. */
    private static function portFailed(DaemonJob $job): bool
    {
        if (! in_array($job->state, ['failed', 'timed_out', 'refused'], true)) {
            return false;
        }
        $error = is_array($job->error) ? $job->error : [];
        $text = implode("\n", array_filter([$error['message'] ?? null, ...(array) ($error['output_tail'] ?? []), ...(array) ($job->log ?? [])], 'is_string'));

        return preg_match('/port is already allocated|address already in use|EADDRINUSE|failed to bind host port/i', $text) === 1;
    }

    /**
     * Where each database apps can be pointed at is, before any app moves:
     * one moving or moved already, where it went, and one this run moves,
     * the port it will take.
     *
     * @param  Snapshot  $snapshot
     * @param  Collection<array-key, Row>  $rows
     * @param  Collection<string, ImportItem>  $items
     */
    private function plan(array $snapshot, Machine $machine, Collection $rows, Collection $items): void
    {
        $this->moved = [];
        $this->planned = [];
        foreach ($snapshot['projects'] as $project) {
            foreach ($project['environments'] as $environment) {
                foreach ($environment['services'] as $service) {
                    $key = "{$service['kind']}:{$service['id']}";
                    $row = $rows[$key] ?? null;
                    $item = $items[$key] ?? null;
                    $template = isset(self::DATABASES[$service['kind']]) ? $this->catalog->find(self::DATABASES[$service['kind']]['template']) : null;
                    if ($row === null || $template === null) {
                        continue;
                    }
                    if ($item?->state !== ImportItem::FAILED && $item?->service !== null) {
                        $port = Placement::latestDeploy($machine, $item->service)?->command['job']['port'] ?? null;
                        $this->remember($machine, $service, is_int($port) ? $port : $template->port, $template->port);

                        continue;
                    }
                    if ($row['state'] !== DokployPreview::READY) {
                        continue;
                    }
                    // Tried again, it keeps the port the apps moved with it were given, unless that port was the trouble.
                    $kept = $item?->job?->command['job']['port'] ?? null;
                    $kept = is_int($kept) && $item?->job !== null && ! self::portFailed($item->job) && ! in_array($kept, $this->dokployPorts, true) ? $kept : null;
                    $port = $kept ?? Placement::freePort($machine, $template->port, [...$this->busyPorts, ...array_values($this->planned)]);
                    $this->planned[$key] = $port;
                    $this->remember($machine, $service, $port, $template->port);
                }
            }
        }
    }

    /**
     * A database that moved after apps that use it: an app moved before it
     * still has Dokploy's name for it, and one moved with it on another port
     * still has that port, so each says what to change.
     *
     * @param  Snapshot  $snapshot
     * @param  Collection<string, ImportItem>  $items
     * @param  Service  $database
     * @param  int|null  $from  the port it had when it last went out
     */
    private function movedAfter(array $snapshot, Collection $items, array $database, ?int $from): void
    {
        $to = $this->moved[$database['appName']] ?? null;
        if ($to === null) {
            return;
        }
        $name = (string) ($items["{$database['kind']}:{$database['id']}"]->service ?? $database['name']);
        foreach ($snapshot['projects'] as $project) {
            foreach ($project['environments'] as $environment) {
                foreach ($environment['services'] as $service) {
                    $item = $items["{$service['kind']}:{$service['id']}"] ?? null;
                    if (isset(self::DATABASES[$service['kind']]) || ! in_array($item?->state, [ImportItem::DEPLOYING, ImportItem::DONE], true)
                        || ! self::uses($project, $environment, $service, $database['appName'])) {
                        continue;
                    }
                    $sent = $item->job?->command['job']['env'] ?? null;
                    if (! is_array($sent) || self::names(implode("\n", array_map('strval', $sent)), $database['appName'])) {
                        $error = __(':database moved after this app, so its env still names :platform’s :old. Point it at :address and deploy the app again.', [
                            'database' => $name, 'old' => $database['appName'], 'address' => "{$to['host']}:{$to['port']}", 'platform' => $this->platform,
                        ]);
                    } elseif ($from !== null && $from !== $to['port']) {
                        $error = __(':database is on port :port now, after this app moved with :old in its env. Change it there and deploy the app again.', [
                            'database' => $name, 'port' => (string) $to['port'], 'old' => (string) $from,
                        ]);
                    } else {
                        continue;
                    }
                    $item->forceFill(['error' => $error])->save();
                }
            }
        }
    }

    /**
     * Whether a service uses a database, by the rule that points it there:
     * its env names the database's Dokploy hostname as a host, whichever
     * project either is in. Moving points every such app at the database's
     * ServerOS copy.
     *
     * @param  array<string, mixed>  $project  the service's Dokploy project
     * @param  array<string, mixed>  $environment  the service's Dokploy environment
     * @param  Service  $service
     */
    public static function uses(array $project, array $environment, array $service, string $appName): bool
    {
        return self::names(implode("\n", self::resolved($project, $environment, $service)), $appName);
    }

    /** Whether $text names a database's Dokploy hostname as a host. */
    private static function names(string $text, string $host): bool
    {
        return preg_match(self::host($host), $text) === 1;
    }

    /** A Dokploy hostname where it's a host: not inside a longer name, a URL's scheme (postgres://), or its user (postgres:secret@). */
    private static function host(string $name): string
    {
        return '/(?<![A-Za-z0-9_.-])'.preg_quote($name, '/').'(?![A-Za-z0-9_.-])(?!:\/\/)(?![^@\s\/?#]*@)/';
    }

    /**
     * The tag of a database's Dokploy image when it's its engine's official
     * image (postgres:16, mysql:8.0, docker.io/library/mariadb:10.11), which
     * ServerOS's template runs; null when it's another image, or Dokploy
     * didn't say.
     *
     * @param  Service  $service
     */
    public static function officialTag(array $service): ?string
    {
        $database = self::DATABASES[$service['kind']] ?? null;
        $image = $service['image'] === null ? null : ImageReference::parse($service['image']);

        return $database !== null && $image !== null && $image->repository === $database['image']
            && in_array($image->registry, $database['registries'] ?? [ContainerRegistry::DOCKER_HUB], true) ? $image->tag : null;
    }

    /**
     * Notes where a database is, for the apps pointed at it.
     *
     * @param  Service  $service
     */
    private function remember(Machine $machine, array $service, int $port, int $default): void
    {
        $this->moved[$service['appName']] = ['host' => DaemonFacts::dockerBridge($machine->facts ?? []), 'port' => $port, 'default' => $default];
    }

    /**
     * Dokploy's database credentials as the template's fields, so apps and
     * the data that moves later still match them.
     *
     * @param  Service  $service
     * @return array<string, string>
     */
    private static function credentials(array $service): array
    {
        $d = $service['database'];

        return array_filter(match ($service['kind']) {
            'postgres' => ['POSTGRES_USER' => $d['user'] ?? null, 'POSTGRES_PASSWORD' => $d['password'] ?? null, 'POSTGRES_DB' => $d['name'] ?? null],
            'mysql' => ['MYSQL_DATABASE' => $d['name'] ?? null, 'MYSQL_USER' => $d['user'] ?? null, 'MYSQL_PASSWORD' => $d['password'] ?? null, 'MYSQL_ROOT_PASSWORD' => $d['rootPassword'] ?? null],
            'mariadb' => ['MARIADB_DATABASE' => $d['name'] ?? null, 'MARIADB_USER' => $d['user'] ?? null, 'MARIADB_PASSWORD' => $d['password'] ?? null, 'MARIADB_ROOT_PASSWORD' => $d['rootPassword'] ?? null],
            'mongo' => ['MONGO_USER' => $d['user'] ?? null, 'MONGO_PASSWORD' => $d['password'] ?? null],
            'redis' => ['REDIS_PASSWORD' => $d['password'] ?? null],
            'valkey' => ['VALKEY_PASSWORD' => $d['password'] ?? null],
            'keydb' => ['KEYDB_PASSWORD' => $d['password'] ?? null],
            'dragonfly' => ['DRAGONFLY_PASSWORD' => $d['password'] ?? null],
            'clickhouse' => ['CLICKHOUSE_DB' => $d['name'] ?? null, 'CLICKHOUSE_USER' => $d['user'] ?? null, 'CLICKHOUSE_PASSWORD' => $d['password'] ?? null],
            default => [],
        }, fn ($v) => is_string($v) && $v !== '');
    }

    /**
     * Dokploy's named volumes, as the app's own. Bind and file mounts wait
     * for the daemon to support them.
     *
     * @param  Service  $service
     * @return list<array{name: string, path: string}>
     */
    private static function volumes(array $service): array
    {
        $volumes = [];
        foreach ($service['mounts'] as $mount) {
            if ($mount['type'] === 'volume') {
                $volumes[] = ['name' => self::volumeName($mount['mountPath']), 'path' => $mount['mountPath']];
            }
        }

        return $volumes;
    }

    /**
     * A volume's name, from its whole path in the container (/app/cache is
     * app-cache, beside /var/cache's var-cache): two mounts of one service
     * never share a path, so they never share a name, and moving it again
     * lands on the same volume whatever else changed in Dokploy. A path its
     * name wouldn't read back to (capitals, dashes, too long) gets a few
     * characters of its hash too.
     */
    private static function volumeName(string $path): string
    {
        $path = trim($path, '/');
        $name = str_replace('/', '-', $path);
        if (strlen($name) <= 63 && preg_match('#^[a-z0-9][a-z0-9_.]*(/[a-z0-9_.]+)*$#', $path) === 1) {
            return $name;
        }
        $slug = trim(substr(trim((string) preg_replace('/[^a-z0-9_.]+/', '-', strtolower($path)), '-._'), 0, 56), '-._');

        return ($slug === '' ? '' : $slug.'-').substr(sha1($path), 0, 6);
    }

    /** @param  array<string, string>  $env */
    private static function dotenv(array $env): ?string
    {
        if ($env === []) {
            return null;
        }

        return implode("\n", array_map(fn (string $key, string $value) => EnvFile::line($key, $value), array_keys($env), $env));
    }
}
