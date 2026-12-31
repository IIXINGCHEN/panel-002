<?php

namespace App\Http\Controllers;

use App\Http\Resources\MachineResource;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\LogEntry;
use App\Models\Machine;
use App\Models\ProjectLink;
use App\Models\ProjectNode;
use App\Models\ServiceSample;
use App\Models\TrafficRollup;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\Audit\NotAudited;
use App\Support\ConsoleLock;
use App\Support\DaemonJobQueue;
use App\Support\Databases\DatabaseConsole;
use App\Support\Deploys\AppDatabase;
use App\Support\Deploys\AppDeploys;
use App\Support\Deploys\AppDomainChange;
use App\Support\Deploys\AppNodes;
use App\Support\Deploys\AppPage;
use App\Support\Deploys\AppReleases;
use App\Support\Deploys\AppVersions;
use App\Support\Deploys\CommitMessages;
use App\Support\Deploys\ContainerNames;
use App\Support\Deploys\DeployOnPush;
use App\Support\Deploys\DeployRequest;
use App\Support\Deploys\ImageDeploy;
use App\Support\Deploys\ServiceLabels;
use App\Support\Deploys\SiteSwitches;
use App\Support\Files\FileJobs;
use App\Support\Health\BackupWatcher;
use App\Support\Integrations\Cloudflare\CloudflareDns;
use App\Support\Integrations\DockerHub\DockerHubApps;
use App\Support\Integrations\OpenBao\SecretReferences;
use App\Support\Integrations\OpenBao\SecretRotation;
use App\Support\Integrations\Sentry\SentryReleases;
use App\Support\Logs\LogStore;
use App\Support\Machines\MachinePolicies;
use App\Support\Machines\ServiceClones;
use App\Support\Projects\AppSettings;
use App\Support\Projects\Placement;
use App\Support\Projects\ProjectFacts;
use App\Support\Traffic\ExistingSites;
use App\Support\Traffic\SiteTraffic;
use App\Support\Traffic\TrafficSwitch;
use App\Support\Updates\PanelPorts;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use PDOException;
use RuntimeException;
use Throwable;

class MachineServiceController extends Controller
{
    private const RANGES = ['15m' => 900, '1h' => 3600, '6h' => 21600, '24h' => 86400];

    private const MAX_POINTS = 120;

    public const LOG_LINES = [100, 300, 1000];

    public function show(Request $request, Workspace $workspace, Machine $machine, string $service, ConsoleLock $console): Response|RedirectResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);

        $found = $this->find($machine, $service);

        if (str_starts_with($service, 'docker:') && $found['app'] !== null) {
            return redirect($workspace->url("/machines/{$machine->id}/services/app:{$found['app']}").($request->getQueryString() ? '?'.$request->getQueryString() : ''));
        }

        $name = self::appName($found);
        $deploy = AppVersionController::lastDeploy($machine, $found['name'] ?? null);
        $web = $deploy === null && $name !== null && ($found['details']['compose_project'] ?? null) === "serveros-{$name}"
            ? self::composeWebService($machine, $name, $service)
            : null;
        if ($web !== null && $web['key'] !== $found['key']) {
            $found = $this->find($machine, $web['key']);
        }
        $service = $found['key'];

        $range = array_key_exists((string) $request->query('range'), self::RANGES)
            ? (string) $request->query('range')
            : '1h';
        $seesConsole = Gate::allows('manageMachines', $workspace);
        $live = $deploy ?? $web['deploy'] ?? null;
        $domainDeploy = $deploy ?? (empty($live?->command['job']['domains']) ? null : $live);
        $spec = $domainDeploy?->command['job'] ?? [];
        $domain = $domainDeploy === null ? null : [
            'service' => (string) $domainDeploy->service,
            'port' => is_int($spec['port'] ?? null) ? $spec['port'] : null,
            'https' => ($spec['https'] ?? true) !== false,
            'domains' => $spec['domains'] ?? [],
        ];
        $linked = self::linkedDatabase($workspace, $machine, $found, $deploy);
        $sites = is_string($found['app'] ?? null)
            ? [TrafficRollup::siteOf($found['app'])]
            : array_map(fn (array $site) => (string) $site['site'], ExistingSites::forService($machine, $found)['sites']);

        return Inertia::render('workspace/ServiceShow', [
            'workspace' => $workspace->toPageProps(),
            'machine' => (new MachineResource($machine))->resolve(),
            'service' => $found,
            'brand' => $deploy === null ? null : app(ProjectFacts::class)->kindOf($deploy),
            'stack' => self::stack($workspace, $machine, $found, $linked),
            'linked' => $linked,
            'usage' => fn () => self::usage($machine, $sites),
            'logs' => fn () => self::logSummary($workspace, $machine, $found),
            'messages' => Inertia::defer(fn () => $deploy === null ? (object) [] : (object) self::messages($workspace, $machine, (string) $deploy->service)),
            'stats' => $machine->serviceStatsNow()[$service] ?? null,
            'removable' => self::removable($machine, $found),
            'clone' => str_starts_with($service, 'docker:') ? [
                'unavailable' => ServiceClones::unavailable($machine, $found),
                'name' => ServiceClones::suggestedName($machine, (string) ($found['app'] ?? $found['name'] ?? 'service')),
                'port' => ServiceClones::freePort($machine),
            ] : null,
            'notBackedUp' => BackupWatcher::isOff($machine) && in_array($service, array_column($machine->backupableServices(), 'key'), true)
                && ! array_key_exists("backup-{$machine->id}-off", $workspace->dismissed_issues ?? []),
            'database' => ($engine = DatabaseConsole::engine($found)) !== null && $found['managed'] ? ['engine' => $engine] : null,
            'inspect' => str_starts_with($service, 'docker:') && (DaemonJobQueue::canInspect($machine) || DaemonJobQueue::inspectReleased())
                ? ['available' => DaemonJobQueue::canInspect($machine)]
                : null,
            'links' => collect(is_array($found['ports'] ?? null) ? $found['ports'] : [])
                ->map(fn ($port) => $machine->localAddress((int) $port))
                ->filter()
                ->values(),
            'range' => $range,
            'history' => fn () => $this->history($machine, $service, self::RANGES[$range]),
            'jobs' => fn () => DaemonJob::query()
                ->where('machine_id', $machine->id)
                ->where('service', $service)
                ->whereIn('kind', ['service_action', 'service_logs', 'service_inspect', 'service_exec', 'service_remove', 'service_repair', 'service_clone', 'adopt'])
                ->latest()
                ->limit(30)
                ->get()
                ->map(function (DaemonJob $job) use ($seesConsole) {
                    $hidden = $job->kind === 'service_exec' && ! $seesConsole;

                    return [
                        'id' => $job->id,
                        'kind' => $job->kind,
                        'action' => $job->command['job']['action'] ?? null,
                        'command' => $hidden ? null : ($job->command['job']['command'] ?? null),
                        'state' => $job->state,
                        'log' => $hidden ? [] : ($job->log ?? []),
                        'result' => $hidden ? null : $job->result,
                        'error' => $hidden && is_array($job->error) ? Arr::except($job->error, ['output_tail']) : $job->error,
                        'createdAt' => $job->created_at?->toIso8601String(),
                    ];
                }),
            'composeDomain' => $deploy === null ? $domain : null,
            'address' => $live === null ? null : self::address($machine, $live, $deploy === null, $request->user()),
            'app' => $deploy === null ? null : [
                ...$domain,
                'commit' => $deploy->command['job']['commit'] ?? null,
                'fromUpload' => str_contains((string) ($deploy->command['job']['repo'] ?? ''), '/api/deploy-sources/'),
                'repo' => str_contains((string) ($deploy->command['job']['repo'] ?? ''), '/api/deploy-sources/') ? null : ($deploy->command['job']['repo'] ?? null),
                'mentions' => AppVersionController::mentions($deploy),
                'canMove' => AppDomainChange::possible((array) $deploy->command['job'], $workspace->id),
                'deployedAt' => $deploy->created_at?->toIso8601String(),
                'snapshotBefore' => $machine->snapshotsBeforeDeploy($deploy->service),
                'deployOnPush' => DeployOnPush::supports($workspace, is_string($deploy->command['job']['repo'] ?? null) ? $deploy->command['job']['repo'] : null) ? DeployOnPush::setting($machine, (string) $deploy->service) : null,
                'database' => AppVersionController::databaseProps($machine, $deploy),
                'site' => SiteSwitches::props($machine, (string) $deploy->service, (array) ($deploy->command['job']['domains'] ?? [])),
                'traffic' => SiteTraffic::state($machine, (string) $deploy->service, (array) ($deploy->command['job']['domains'] ?? [])),
                'limits' => AppVersionController::limitsProps($machine, $deploy),
                'secrets' => self::secretsProps($workspace, $machine, (string) $deploy->service),
                'versions' => array_map(fn (array $v) => [
                    'id' => $v['job']->id,
                    'commit' => $v['commit'],
                    'live' => $v['live'],
                    'deployedAt' => $v['job']->created_at?->toIso8601String(),
                    'by' => $v['job']->startedByName(),
                    'push' => $v['job']->trigger === DeployOnPush::TRIGGER,
                    'repo' => self::repoName((string) ($v['job']->command['job']['repo'] ?? '')) ?? (ImageDeploy::of((array) $v['job']->command['job'])['reference'] ?? null)?->display(),
                    'data' => $v['restore'] !== [],
                    'dataAt' => $v['dataAt'],
                ], AppVersions::for($machine, $deploy->service)),
                'variables' => app(AppSettings::class)->readApp($machine, (string) $deploy->service)['names'],
            ],
            'deploy' => $name === null ? null : AppPage::props($machine, $name),
            'deployHistory' => Inertia::defer(fn () => $name === null ? [] : AppDeploys::history($machine, $name, 20)->map(fn (DaemonJob $job) => AppDeploys::row($job))->values()->all()),
            'cloudflare' => $domain === null || ! app(CloudflareDns::class)->connected($workspace->id) ? null : Inertia::defer(fn () => app(CloudflareDns::class)->appProps($machine, $domain['service'], (array) $domain['domains'])),
            'dockerHub' => $deploy === null || ImageDeploy::of((array) $deploy->command['job']) === null ? null : Inertia::defer(fn () => app(DockerHubApps::class)->props($machine, (string) $deploy->service, $seesConsole)),
            'sentry' => $deploy === null ? null : Inertia::defer(fn () => SentryReleases::props($machine, (string) $deploy->service, array_map(fn (array $v) => $v['commit'], AppVersions::for($machine, (string) $deploy->service)))),
            'siteTraffic' => self::siteTraffic($machine, $found),
            'commandsEnabled' => (bool) config('daemon.commands_enabled'),
            'files' => fn () => [
                'places' => FileJobs::placesFor($machine, $found),
                'maxWrite' => FileJobs::MAX_WRITE_BYTES,
                'maxRead' => FileJobs::MAX_READ_BYTES,
            ],
            'consoleLock' => fn () => [
                'twoFactorEnabled' => ! $console->requiresSetup($request->user()),
                'authenticator' => $request->user()->hasEnabledTwoFactorAuthentication(),
                'passkey' => $console->passkeyWorks($request->user()),
                'unlockedUntil' => $console->unlockedUntil()?->toIso8601String(),
                'minutes' => ConsoleLock::MINUTES,
            ],
        ]);
    }

    /**
     * Where something ServerOS deployed answers, or how to give it an
     * address. Null for what isn't opened in a browser, like a database.
     *
     * @return array{service: string, url: string|null, domains: list<string>, canMove: bool, free: string|null, sharesPorts: bool, port: int, tunnel: string|null, stack: bool}|null
     */
    private static function address(Machine $machine, DaemonJob $deploy, bool $stack, User $user): ?array
    {
        if (! AppDeploys::isWeb($deploy)) {
            return null;
        }
        $spec = (array) $deploy->command['job'];
        $service = (string) $deploy->service;
        $base = DeployRequest::freeAddressBase($machine);
        $sharesPorts = PanelPorts::canShare($machine, $user);
        $url = AppDeploys::url($deploy) ?? $machine->localAddress((int) $spec['port']);

        return [
            'service' => $service,
            'url' => $url,
            'domains' => array_values(array_filter((array) ($spec['domains'] ?? []), 'is_string')),
            'canMove' => AppDomainChange::possible($spec, $machine->workspace_id),
            'free' => $base === null || ! ($sharesPorts || DeployRequest::canServeDomain($machine)) ? null : "{$service}.{$base}",
            'sharesPorts' => $sharesPorts,
            'port' => (int) $spec['port'],
            'tunnel' => $url === null ? DeployRequest::tunnel($machine, (int) $spec['port']) : null,
            'stack' => $stack,
        ];
    }

    /**
     * The proxy sends requests to the host port that one Compose container publishes.
     * A worker can come first in the inventory.
     *
     * @return array{key: string, deploy: DaemonJob}|null
     */
    private static function composeWebService(Machine $machine, string $name, string $service): ?array
    {
        $deploy = AppDeploys::currentCandidates($machine, $name)->where('state', 'succeeded')->first();
        $spec = $deploy?->command['job'] ?? [];
        $port = $spec['port'] ?? null;
        if ($deploy === null || blank($spec['compose_file'] ?? null) || ! is_int($port) || $port < 1) {
            return null;
        }

        foreach (Placement::containers($machine, $name) as $container) {
            $key = (string) ($container['key'] ?? '');
            if (($container['details']['compose_project'] ?? null) === "serveros-{$name}"
                && str_starts_with($key, 'docker:')
                && ($service === "app:{$name}" || $service === $key)
                && in_array($port, (array) ($container['ports'] ?? []), true)) {
                return ['key' => $key, 'deploy' => $deploy];
            }
        }

        return null;
    }

    /**
     * The app's Secrets card, from the release that's live: after a rollback,
     * its settings, not the last deploy's. Null without an OpenBao connected,
     * and then the release isn't looked up at all.
     *
     * @return array{newer: list<string>, gone: list<string>, account: string|null}|null
     */
    private static function secretsProps(Workspace $workspace, Machine $machine, string $app): ?array
    {
        if (! SecretReferences::usedBy($workspace)) {
            return null;
        }
        $release = AppNodes::liveRelease($machine, $app);

        return $release === null ? null : SecretRotation::forApp($machine, $app, (array) ($release['spec']['env'] ?? []), $release['id']);
    }

    /**
     * The Traffic tab of any service a site is tied to: a web server's own
     * sites (nginx, Apache, Caddy, Traefik, on the machine or in a
     * container), or the sites that pass requests on to an app. An app
     * nothing passes requests to gets the tab too, to say so. Null for a
     * service with no tab (databases and the like, and apps ServerOS
     * deployed, which have their own).
     *
     * @param  array<string, mixed>  $found
     * @return array{server: string|null, role: string, collecting: bool, blocked: string|null, update: string|null, canAddFile: bool, ports: list<int>, sites: list<array<string, mixed>>}|null
     */
    private static function siteTraffic(Machine $machine, array $found): ?array
    {
        if (is_string($found['app'] ?? null)) {
            return null;
        }
        $server = ExistingSites::serverOf($found);
        ['serves' => $serves, 'sites' => $sites] = ExistingSites::forService($machine, $found);
        $appLike = in_array($found['kind'] ?? null, ['app', 'container', 'runtime', 'web_server', 'proxy'], true)
            && ((array) ($found['ports'] ?? []) !== [] || is_string($found['working_dir'] ?? null));
        if (! $serves && $sites === [] && ! $appLike && $server === null) {
            return null;
        }
        $numbers = SiteTraffic::lastDay($machine);
        $zero = ['requests' => 0, 'errors' => 0, 'clientErrors' => 0, 'visitors' => 0];
        $rows = array_map(fn (array $site) => [
            ...ExistingSites::state($machine, $site),
            'label' => ExistingSites::label($site),
            'where' => ExistingSites::where($site),
            'lastDay' => $numbers[$site['site']] ?? $zero,
        ], $sites);
        // Busiest first, as the machine's traffic table has them; no log last.
        usort($rows, fn (array $a, array $b) => [$a['existing']['unlogged'] !== null, $b['lastDay']['requests'], $a['label']] <=> [$b['existing']['unlogged'] !== null, $a['lastDay']['requests'], $b['label']]);
        $current = DaemonJobQueue::canCountAnySite($machine);
        // Host nginx and Apache came first; everything else needs the newer daemon.
        $hostClassic = $serves && in_array($server, ['nginx', 'apache'], true) && ExistingSites::containerOf($found) === null;
        $needs = $hostClassic ? (string) config('daemon.existing_sites_traffic_since') : (string) config('daemon.any_site_traffic_since');
        $older = ! ($hostClassic ? ExistingSites::available($machine) : $current);
        $update = $older && $rows === [] && TrafficSwitch::blocked($machine) === null
            ? __('Update the ServerOS daemon on :name to :version or later to count this service’s traffic.', ['name' => $machine->name, 'version' => 'v'.$needs])
            : null;

        return [
            'server' => $serves && $server !== null ? ExistingSites::SERVERS[$server] : null,
            'role' => $serves ? 'server' : 'app',
            'collecting' => TrafficSwitch::on($machine),
            'blocked' => TrafficSwitch::blocked($machine),
            'update' => is_string($update) ? $update : null,
            'canAddFile' => $current && ! $serves,
            'ports' => array_values(array_filter((array) ($found['ports'] ?? []), 'is_int')),
            'sites' => $rows,
        ];
    }

    #[Audited]
    public function action(Request $request, Workspace $workspace, Machine $machine, string $service, DaemonJobQueue $queue, ConsoleLock $console): JsonResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);
        $found = $this->find($machine, $service);
        $service = $found['key'];

        $data = $request->validate([
            'action' => ['required', Rule::in(['start', 'stop', 'restart', 'reload', 'logs', 'inspect', 'exec', 'adopt', 'remove', 'repair'])],
            'lines' => ['nullable', 'integer', 'between:10,5000'],
            'command' => ['required_if:action,exec', 'nullable', 'string', 'max:2000'],
            'confirm' => ['required_if:action,remove', 'nullable', 'string'],
            'delete_data' => ['nullable', 'boolean'],
            'delete_adopted_volumes' => ['nullable', 'boolean'],
        ]);
        $deleteData = (bool) ($data['delete_data'] ?? false);
        $adopted = ($found['origin'] ?? null) !== 'created';

        if ($data['action'] === 'remove' && $data['confirm'] !== $found['name']) {
            return response()->json(['errors' => ['confirm' => ['Type the service name to confirm.']]], 422);
        }
        if ($data['action'] === 'inspect') {
            if (! str_starts_with($service, 'docker:')) {
                return response()->json(['error' => 'Only containers have a config to show.'], 409);
            }
            if (! DaemonJobQueue::canInspect($machine)) {
                return response()->json(['error' => 'This machine’s daemon is too old to show container config. Update it with “sudo serverosd update” on the server.'], 409);
            }
        } elseif ($data['action'] === 'remove' && ! $found['managed']) {
        } elseif ($data['action'] !== 'adopt' && ! $found['managed']) {
            return response()->json(['error' => 'Adopt this service first so ServerOS can control it.'], 409);
        }
        if (in_array($data['action'], ['exec', 'repair'], true) && ! $found['container']) {
            return response()->json(['error' => 'That only works for container services.'], 409);
        }
        // An app that never ran has nothing on the machine to remove: the panel forgets it.
        if ($data['action'] === 'remove' && $found['missing']) {
            $app = (string) $found['name'];
            try {
                $forgotten = AppDeploys::forget($machine, $app);
            } catch (LockTimeoutException) {
                return response()->json(['error' => 'A push deploy of it is being started. Try again in a moment.'], 409);
            }
            if (! $forgotten) {
                return response()->json(['error' => 'It’s deploying now. Cancel the deploy, or wait for it to finish, then remove it.'], 409);
            }
            Activity::record($workspace, 'service.remove', $app, $machine, meta: ['never_ran' => true]);

            return response()->json(['removed' => true]);
        }
        if ($data['action'] === 'remove' && ! self::removable($machine, $found)) {
            return response()->json(['error' => str_starts_with($service, 'systemd:')
                ? 'This machine’s daemon is too old to remove a systemd service. Update it with “sudo serverosd update” on the server.'
                : 'ServerOS can only remove containers and systemd services.'], 409);
        }
        if ($data['action'] === 'remove' && ! $found['container']) {
            $deleteData = false;
        }
        if ($data['action'] === 'remove' && $adopted && $deleteData && ! ($data['delete_adopted_volumes'] ?? false)) {
            return response()->json(['errors' => ['delete_adopted_volumes' => ['Tick the second box to delete the data of a service you adopted.']]], 422);
        }
        if ($data['action'] === 'exec' && $console->requiresSetup($request->user())) {
            return response()->json(['error' => 'Turn on two-factor authentication to use the console.', 'code' => 'two_factor_required'], 403);
        }
        if ($data['action'] === 'exec' && ! $console->isUnlocked($request->user())) {
            return response()->json(['error' => 'Unlock the console with a two-factor code first.', 'code' => 'console_locked'], 423);
        }
        if (($reason = $queue->unavailable($machine, $data['action'] === 'exec' ? 'service_exec' : null)) !== null) {
            return response()->json(['error' => $reason], 409);
        }

        [$kind, $job] = match ($data['action']) {
            'logs' => ['service_logs', ['type' => 'service_logs', 'service' => $service, 'lines' => (int) ($data['lines'] ?? 300)]],
            'inspect' => ['service_inspect', ['type' => 'service_inspect', 'service' => $service]],
            'exec' => ['service_exec', ['type' => 'service_exec', 'service' => $service, 'command' => $data['command'], 'timeout_secs' => 60]],
            'adopt' => ['adopt', ['type' => 'adopt', 'service' => $service, 'dry_run' => false]],
            'repair' => ['service_repair', ['type' => 'service_repair', 'service' => $service]],
            'remove' => ['service_remove', ['type' => 'service_remove', 'service' => $service, 'delete_data' => $deleteData, 'delete_adopted_volumes' => $adopted && $deleteData]],
            default => ['service_action', ['type' => 'service_action', 'service' => $service, 'action' => $data['action']]],
        };

        // A copy of another machine's app changes only with that app.
        if (($reason = AppNodes::copyRefusal($machine, $kind, $job, $service)) !== null) {
            return response()->json(['error' => $reason], 409);
        }

        try {
            if ($data['action'] === 'remove' && $found['app'] !== null) {
                foreach (Placement::containers($machine, $found['app']) as $older) {
                    if ($older['key'] !== $service && ($older['details']['managed'] ?? null) === 'true') {
                        $queue->queue($machine, $request->user(), 'service_remove', ['type' => 'service_remove', 'service' => $older['key'], 'delete_data' => false, 'delete_adopted_volumes' => false], $older['key']);
                    }
                }
            }
            $record = $data['action'] === 'remove' && ! $found['managed']
                ? $queue->queue($machine, $request->user(), 'adopt', ['type' => 'adopt', 'service' => $service, 'dry_run' => false], $service,
                    then: ['kind' => $kind, 'job' => $job, 'service' => $service])
                : $queue->queue($machine, $request->user(), $kind, $job, $service);
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 503);
        }
        // Removing or stopping an app stops its copies on other machines too,
        // once that's on its way.
        try {
            app(AppNodes::class)->serviceAction($machine, $found, $data['action'], $request->user());
        } catch (Throwable $e) {
            report($e);
        }

        return response()->json(['jobId' => $record->id, 'state' => 'queued'], 202);
    }

    #[Audited]
    public function database(Request $request, Workspace $workspace, Machine $machine, string $service, DaemonJobQueue $queue, ConsoleLock $console): JsonResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);
        $found = $this->find($machine, $service);
        $engine = DatabaseConsole::engine($found);

        $data = $request->validate([
            'action' => ['required', Rule::in(DatabaseConsole::ACTIONS)],
            // Not a connection string (`host=… user=…`, `postgres://…`): psql
            // would send the container's password wherever it pointed.
            'database' => ['nullable', 'string', 'max:128', 'not_regex:/[\x00-\x1f]/', 'not_regex:/=|^\s*postgres(ql)?:/i'],
            // psql runs a query starting with \ as its own command (\! runs a shell).
            'query' => ['required_if:action,query', 'nullable', 'string', 'max:'.DatabaseConsole::MAX_QUERY, 'not_regex:/^\s*\\\\/'],
            'write' => ['nullable', 'boolean'],
        ], [
            'database.not_regex' => 'Give the database’s name only.',
            'query.not_regex' => 'Backslash commands like \\d aren’t run here. Use SQL instead.',
        ]);

        if ($engine === null) {
            return response()->json(['error' => 'ServerOS can only open PostgreSQL, MySQL and MariaDB databases.'], 409);
        }
        $onHost = DatabaseConsole::onHost($found);
        if ($onHost && ! DaemonJobQueue::canQueryHostDatabases($machine)) {
            return response()->json(['error' => "Update the ServerOS daemon on {$machine->name} to open databases installed on the machine itself. Containers work on any version."], 409);
        }
        if (! $found['managed']) {
            return response()->json(['error' => 'Adopt this service first so ServerOS can control it.'], 409);
        }
        if ($console->requiresSetup($request->user())) {
            return response()->json(['error' => 'Turn on two-factor authentication to open databases.', 'code' => 'two_factor_required'], 403);
        }
        if (! $console->isUnlocked($request->user())) {
            return response()->json(['error' => 'Unlock with a two-factor code first.', 'code' => 'console_locked'], 423);
        }
        if (($reason = $queue->unavailable($machine, 'service_exec')) !== null) {
            return response()->json(['error' => $reason], 409);
        }

        $write = (bool) ($data['write'] ?? false);
        $nonce = bin2hex(random_bytes(16));
        // Its own kind keeps it off the machine's job list. A container gets
        // a command through service_exec; a database the machine runs itself
        // gets the daemon's own database_query, which only takes the query.
        $job = $onHost
            ? DatabaseConsole::hostJob($engine, (string) $found['key'], $data['action'], $data['database'] ?? null, $data['query'] ?? null, $write, $nonce)
            : [
                'type' => 'service_exec',
                'service' => (string) $found['key'],
                'command' => DatabaseConsole::command($engine, $data['action'], $data['database'] ?? null, $data['query'] ?? null, $write, $nonce),
                'timeout_secs' => DatabaseConsole::TIMEOUT,
            ];
        $meta = $data['action'] === 'query'
            ? array_filter(['command' => mb_substr((string) $data['query'], 0, 500), 'database' => $data['database'] ?? null, 'write' => $write], fn ($v) => $v !== null)
            : [];

        try {
            $record = $queue->queue($machine, $request->user(), 'database_query', $job, (string) $found['key'], DatabaseConsole::TIMEOUT + 30, meta: $meta);
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 503);
        }

        return response()->json(['jobId' => $record->id, 'state' => 'queued'], 202);
    }

    public function databaseResult(Request $request, Workspace $workspace, Machine $machine, string $service, string $job): JsonResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);

        $record = DaemonJob::query()
            ->where('machine_id', $machine->id)
            ->where('user_id', $request->user()->id)
            ->where('kind', 'database_query')
            ->whereKey($job)
            ->firstOrFail();

        $state = $record->isStale() ? 'timed_out' : $record->state;
        $result = $record->finished_at !== null && $state === 'succeeded' ? DatabaseConsole::result($record) : null;
        if ($record->finished_at !== null) {
            // Rows are the customer's data: handed over once, not kept in the job.
            $record->forceFill(['log' => []])->saveQuietly();
        }
        $error = $record->error === null ? null : (string) ($record->error['message'] ?? 'The machine couldn’t run that.');
        if ($state === 'succeeded' && $result === null) {
            $error = 'The database’s answer couldn’t be read.';
        }

        return response()->json(['state' => $state, 'result' => $result, 'error' => $error === null ? null : ['message' => $error]]);
    }

    #[Audited]
    public function rename(Request $request, Workspace $workspace, Machine $machine, string $service): RedirectResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);
        $found = $this->find($machine, $service);

        $label = $request->validate(['label' => ['nullable', 'string', 'max:60']])['label'] ?? null;
        $before = ServiceLabels::display($machine, $found);
        ServiceLabels::set($machine, $found, $label);
        $after = ServiceLabels::display($machine->fresh(), $found);

        if ($before !== $after) {
            Activity::record($workspace, 'service.rename', $after, $machine, meta: ['from' => $before]);
        } else {
            AuditContext::nothingChanged();
        }

        return back();
    }

    #[Audited]
    public function hide(Request $request, Workspace $workspace, Machine $machine): RedirectResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);
        $data = $request->validate([
            'services' => ['required', 'array', 'min:1', 'max:500'],
            'services.*' => ['required', 'string', 'max:300'],
            'hidden' => ['required', 'boolean'],
        ]);

        $found = array_map(fn (string $key) => $this->find($machine, $key), array_values(array_unique($data['services'])));
        $changed = array_values(array_filter($found, fn (array $service) => ServiceLabels::isHidden($machine, $service) !== (bool) $data['hidden']));
        if ($changed === []) {
            AuditContext::nothingChanged();

            return back();
        }

        ServiceLabels::setHidden($machine, $changed, (bool) $data['hidden']);
        $subject = count($changed) === 1 ? ServiceLabels::display($machine, $changed[0]) : count($changed).' services';
        Activity::record($workspace, $data['hidden'] ? 'service.hide' : 'service.unhide', $subject, $machine);

        return back();
    }

    #[Audited]
    public function muteLogs(Request $request, Workspace $workspace, Machine $machine, string $service): RedirectResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);
        $data = $request->validate(['muted' => ['required', 'boolean']]);
        $found = $this->find($machine, $service);

        if (ServiceLabels::logsMuted($machine, $found) === (bool) $data['muted']) {
            AuditContext::nothingChanged();

            return back();
        }

        ServiceLabels::setLogsMuted($machine, $found, (bool) $data['muted']);
        Activity::record($workspace, $data['muted'] ? 'service.logs_mute' : 'service.logs_unmute', ServiceLabels::display($machine, $found), $machine);

        return back();
    }

    #[Audited]
    public function clone(Request $request, Workspace $workspace, Machine $machine, string $service, DaemonJobQueue $queue): JsonResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);
        $found = $this->find($machine, $service);

        if (($reason = ServiceClones::unavailable($machine, $found)) !== null) {
            return response()->json(['error' => $reason], 409);
        }
        $data = Validator::make(ServiceClones::normalise($request->all()), ServiceClones::rules($machine))->validate();

        try {
            $record = $queue->queue($machine, $request->user(), 'service_clone', ServiceClones::job($machine, $service, $data), $service, 3600);
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 503);
        }

        return response()->json(['jobId' => $record->id, 'state' => 'queued'], 202);
    }

    #[NotAudited('Cosmetic')]
    public function updateIcon(Request $request, Workspace $workspace, Machine $machine, string $service): RedirectResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);
        $found = $this->find($machine, $service);
        $request->validate(['icon' => ['required', 'image', 'mimes:png,jpg,jpeg,webp,gif', 'max:2048', 'dimensions:max_width=4000,max_height=4000']]);

        ServiceLabels::setIcon($machine, $found, $request->file('icon'));

        return back();
    }

    #[NotAudited('Cosmetic')]
    public function destroyIcon(Workspace $workspace, Machine $machine, string $service): RedirectResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);

        ServiceLabels::setIcon($machine, $this->find($machine, $service), null);

        return back();
    }

    public function logLines(Request $request, Workspace $workspace, Machine $machine, string $service): JsonResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);
        $found = $this->find($machine, $service);
        $data = $request->validate([
            'lines' => ['nullable', 'integer', Rule::in(self::LOG_LINES)],
            'range' => ['nullable', Rule::in(array_keys(LogController::RANGES))],
            'q' => ['nullable', 'string', 'max:200'],
            'after' => ['nullable', 'integer', 'min:0'],
        ]);
        $limit = (int) ($data['lines'] ?? 300);
        $text = trim((string) ($data['q'] ?? ''));

        try {
            $lines = LogStore::entries($workspace)
                ->where('machine_id', $machine->id)
                ->whereIn('service', self::logNames($machine, $found))
                ->when($data['range'] ?? null, fn (Builder $q, string $range) => $q->where('logged_at', '>=', now()->subMinutes(LogController::RANGES[$range])->getTimestampMs()))
                ->when($text !== '', fn (Builder $q) => $q->whereLike('message', '%'.addcslashes($text, '%_\\').'%'))
                ->when(isset($data['after']), fn (Builder $q) => $q->where('id', '>', (int) $data['after']))
                ->orderByDesc('id')
                ->limit($limit + 1)
                ->get();
        } catch (QueryException|PDOException) {
            return response()->json(['message' => 'Can’t reach your log database right now. Try again in a minute.'], 503);
        }

        return response()->json([
            'lines' => $lines->take($limit)->reverse()->values()->map(fn (LogEntry $line) => [
                'id' => $line->id,
                'at' => $line->logged_at,
                'level' => $line->level,
                'stream' => $line->stream,
                'message' => $line->message,
            ]),
            'more' => $lines->count() > $limit,
            'today' => self::logsToday($workspace, $machine, $found),
        ]);
    }

    /**
     * The names a service's lines are kept under. An app's container is
     * named after the commit it runs, so its earlier releases count too.
     *
     * @param  array<string, mixed>  $found
     * @return list<string>
     */
    private static function logNames(Machine $machine, array $found): array
    {
        $names = [ltrim((string) ($found['name'] ?? ''), '/')];
        $app = $found['app'] ?? null;
        if (is_string($app)) {
            foreach (Placement::containers($machine, $app) as $container) {
                $names[] = ltrim((string) ($container['name'] ?? ''), '/');
            }
            $deploys = DaemonJob::query()
                ->where('machine_id', $machine->id)
                ->where('kind', 'deploy')
                ->where('service', $app)
                ->where('state', 'succeeded')
                ->latest()
                ->limit(20)
                ->get();
            foreach ($deploys as $deploy) {
                $commit = (string) ($deploy->command['job']['commit'] ?? '');
                if (preg_match('/^[0-9a-f]{12}/', $commit) === 1) {
                    $names[] = "serveros-{$app}-".substr($commit, 0, 12);
                    $names[] = "serveros-{$app}-".substr($commit, 0, 12).'-b';
                }
            }
        }

        return array_values(array_unique(array_filter($names, fn (string $name) => $name !== '')));
    }

    /**
     * @param  array<string, mixed>  $found
     * @return array{today: int|null, stored: bool, shipping: bool, retentionDays: int, names: list<string>}
     */
    private static function logSummary(Workspace $workspace, Machine $machine, array $found): array
    {
        $names = self::logNames($machine, $found);
        try {
            $stored = LogStore::entries($workspace)->where('machine_id', $machine->id)->whereIn('service', $names)->exists();
        } catch (QueryException|PDOException) {
            $stored = true;
        }

        return [
            'today' => self::logsToday($workspace, $machine, $found),
            'stored' => $stored,
            'shipping' => MachinePolicies::for($machine)->logs && ! ($found['logsMuted'] ?? false),
            'retentionDays' => $workspace->logRetentionDays(),
            'names' => $names,
        ];
    }

    /** @param  array<string, mixed>  $found */
    private static function logsToday(Workspace $workspace, Machine $machine, array $found): ?int
    {
        try {
            return (int) LogStore::counts($workspace)
                ->where('machine_id', $machine->id)
                ->whereIn('service', self::logNames($machine, $found))
                ->where('minute', '>=', CarbonImmutable::now('UTC')->startOfDay()->getTimestampMs())
                ->sum('n');
        } catch (QueryException|PDOException) {
            return null;
        }
    }

    /**
     * Requests a minute and response times over the last hour, from the
     * proxy's counts for the service's sites. Null when none are counted.
     *
     * @param  list<string>  $sites
     * @return array{requests: int, p50: float|null, p95: float|null}|null
     */
    private static function usage(Machine $machine, array $sites): ?array
    {
        if ($sites === []) {
            return null;
        }
        $row = TrafficRollup::query()
            ->where('machine_id', $machine->id)
            ->whereIn('site', $sites)
            ->where('seconds', TrafficRollup::MINUTE)
            ->where('bucket', '>=', intdiv(now()->getTimestamp(), 60) * 60 - 3600)
            ->selectRaw('count(*) as buckets, sum(requests) as requests')
            ->selectRaw('sum(case when p50_ms is null then 0 else p50_ms * requests end) as p50_sum, sum(case when p50_ms is null then 0 else requests end) as p50_weight')
            ->selectRaw('sum(case when p95_ms is null then 0 else p95_ms * requests end) as p95_sum, sum(case when p95_ms is null then 0 else requests end) as p95_weight')
            ->toBase()
            ->first();
        if ($row === null || (int) $row->buckets === 0) {
            return null;
        }
        $weighted = fn (mixed $sum, mixed $weight) => (float) $weight > 0 ? round((float) $sum / (float) $weight, 1) : null;

        return [
            'requests' => (int) round((int) $row->requests / 60),
            'p50' => $weighted($row->p50_sum, $row->p50_weight),
            'p95' => $weighted($row->p95_sum, $row->p95_weight),
        ];
    }

    /**
     * The database the app is connected to: through its project, on any
     * machine, or the one on this machine its settings point at.
     *
     * @param  array<string, mixed>  $found
     * @return array{name: string, status: string|null, machine: string, sameMachine: bool, logo: string|null, url: string|null}|null
     */
    private static function linkedDatabase(Workspace $workspace, Machine $machine, array $found, ?DaemonJob $deploy): ?array
    {
        if ($deploy === null) {
            return null;
        }
        $node = ProjectNode::query()->where('machine_id', $machine->id)->where('name', $deploy->service)->where('kind', 'app')->first();
        $link = $node === null ? null : ProjectLink::query()
            ->where('app_node_id', $node->id)
            ->where('state', 'applied')
            ->with('resource.machine')
            ->get()
            ->first(fn (ProjectLink $link) => $link->resource->kind === 'database');
        if ($link !== null) {
            $resource = $link->resource;
            $container = Placement::containers($resource->machine, $resource->name)[0] ?? null;

            return [
                'name' => Placement::label($resource->machine, $resource->name) ?? $resource->name,
                'status' => is_array($container) ? (string) ($container['status'] ?? '') : null,
                'machine' => $resource->machine->name,
                'sameMachine' => $resource->machine_id === $machine->id,
                'logo' => $resource->template ?? (is_array($container) ? ($container['details']['image'] ?? null) : null),
                'url' => is_array($container) ? $workspace->url("/machines/{$resource->machine_id}/services/".AppReleases::routeKey($resource->machine, $container)) : null,
            ];
        }

        $current = AppDatabase::for($machine, (string) $deploy->service, (array) ($deploy->command['job']['env'] ?? []));
        if ($current === null) {
            return null;
        }

        return [
            'name' => ServiceLabels::display($machine, $current),
            'status' => (string) ($current['status'] ?? ''),
            'machine' => $machine->name,
            'sameMachine' => true,
            'logo' => (string) (($current['details']['image'] ?? null) ?? $current['name'] ?? ''),
            'url' => $workspace->url("/machines/{$machine->id}/services/".AppReleases::routeKey($machine, $current)),
        ];
    }

    /**
     * The rest of the service's stack on this machine: its project's other
     * parts, or the other services of its Compose project.
     *
     * @param  array<string, mixed>  $found
     * @param  array{name: string}|null  $linked
     * @return array{kind: string, name: string, url: string|null, members: list<array{name: string, status: string|null, logo: string|null, url: string}>}|null
     */
    private static function stack(Workspace $workspace, Machine $machine, array $found, ?array $linked): ?array
    {
        $compose = $found['details']['compose_project'] ?? null;
        $name = $found['app'] ?? (is_string($compose) && str_starts_with($compose, 'serveros-') ? substr($compose, 9) : null);
        $node = is_string($name)
            ? ProjectNode::query()->with('project')->where('machine_id', $machine->id)->where('name', $name)->first()
            : null;

        if ($node !== null) {
            $members = [];
            $others = ProjectNode::query()
                ->where('project_id', $node->project_id)
                ->where('machine_id', $machine->id)
                ->whereKeyNot($node->id)
                ->when($node->environment_id !== null, fn (Builder $q) => $q->where('environment_id', $node->environment_id))
                ->orderBy('name')
                ->get();
            foreach ($others as $other) {
                $container = Placement::containers($machine, $other->name)[0] ?? null;
                $name = Placement::label($machine, $other->name) ?? $other->name;
                if ($container === null || $name === ($linked['name'] ?? null)) {
                    continue;
                }
                $members[] = self::member($workspace, $machine, $container, $name, $other->template);
            }

            return ['kind' => 'project', 'name' => $node->project->name, 'url' => $workspace->url('/projects/'.$node->project->uid), 'members' => $members];
        }

        if (! is_string($compose) || $compose === '') {
            return null;
        }
        $members = [];
        foreach ((array) ($machine->inventory['services'] ?? []) as $service) {
            if (is_array($service) && ($service['details']['compose_project'] ?? null) === $compose && ($service['key'] ?? null) !== $found['key']) {
                $members[] = self::member($workspace, $machine, $service, ServiceLabels::display($machine, $service), null);
            }
        }

        return ['kind' => 'compose', 'name' => $name ?? $compose, 'url' => null, 'members' => $members];
    }

    /**
     * @param  array<string, mixed>  $service
     * @return array{name: string, status: string|null, logo: string|null, url: string}
     */
    private static function member(Workspace $workspace, Machine $machine, array $service, string $name, ?string $template): array
    {
        return [
            'name' => ServiceLabels::for($machine, $service) ?? $name,
            'status' => is_string($service['status'] ?? null) ? $service['status'] : null,
            'logo' => $template ?? (is_string($service['details']['image'] ?? null) ? $service['details']['image'] : (string) ($service['name'] ?? '')),
            'url' => $workspace->url("/machines/{$machine->id}/services/".AppReleases::routeKey($machine, $service)),
        ];
    }

    /** @return array<string, string> */
    private static function messages(Workspace $workspace, Machine $machine, string $app): array
    {
        $byRepo = [];
        foreach (AppVersions::for($machine, $app) as $version) {
            $byRepo[(string) ($version['job']->command['job']['repo'] ?? '')][] = $version['commit'];
        }
        $messages = [];
        foreach ($byRepo as $repo => $commits) {
            foreach (CommitMessages::for($workspace, (string) $repo, $commits) as $commit => $message) {
                $messages[(string) $commit] = $message;
            }
        }

        return $messages;
    }

    private static function repoName(string $repo): ?string
    {
        if ($repo === '' || str_contains($repo, '/api/deploy-sources/')) {
            return null;
        }
        $path = trim((string) (parse_url($repo, PHP_URL_PATH) ?? preg_replace('/^[^:]+:/', '', $repo)), '/');

        return preg_replace('/\.git$/', '', $path) ?: $repo;
    }

    /** @return array<string, mixed> */
    private function find(Machine $machine, string $key): array
    {
        $service = null;
        if (str_starts_with($key, 'app:')) {
            $app = substr($key, 4);
            // An app's live release, a container of its Compose stack, or its page with none yet.
            $service = AppReleases::find($machine, $app) ?? (Placement::containers($machine, $app)[0] ?? null) ?? self::notRunning($machine, $app);
        } else {
            foreach ($machine->inventory['services'] ?? [] as $candidate) {
                if (is_array($candidate) && ($candidate['key'] ?? null) === $key) {
                    $service = $candidate;

                    break;
                }
            }
        }
        abort_if($service === null, 404);
        $release = AppReleases::parse($service['name'] ?? null);

        return [
            ...$service,
            'app' => $release !== null && isset(AppReleases::live($machine)[$release['app']]) ? $release['app'] : null,
            'missing' => (bool) ($service['missing'] ?? false),
            'label' => ServiceLabels::for($machine, $service),
            'found' => ContainerNames::found($service),
            'icon' => ServiceLabels::iconUrl($machine, $service),
            'managed' => ($service['details']['managed'] ?? null) === 'true',
            'hidden' => ServiceLabels::isHidden($machine, $service),
            'logsMuted' => ServiceLabels::logsMuted($machine, $service),
            'container' => str_starts_with((string) $service['key'], 'docker:'),
        ];
    }

    /**
     * The app a service belongs to, by its release's name: also an app whose
     * latest deploy failed (it isn't live), and one with no container yet.
     *
     * @param  array<string, mixed>  $found
     */
    private static function appName(array $found): ?string
    {
        if (($found['missing'] ?? false) === true) {
            return (string) $found['name'];
        }
        if (is_string($found['app'] ?? null)) {
            return $found['app'];
        }
        // A container of an app run from its repository's Compose file.
        $project = (string) ($found['details']['compose_project'] ?? '');
        if (str_starts_with($project, 'serveros-')) {
            return substr($project, strlen('serveros-'));
        }
        $release = AppReleases::parse(is_string($found['name'] ?? null) ? $found['name'] : null);

        return $release['app'] ?? null;
    }

    /**
     * An app ServerOS deployed that has no container on the machine: its
     * first deploy failed, or it's deploying for the first time. Its page
     * still opens, so its settings can be fixed and it can be deployed again.
     *
     * @return array<string, mixed>|null
     */
    private static function notRunning(Machine $machine, string $app): ?array
    {
        if (AppDeploys::current($machine, $app) === null || Placement::containers($machine, $app) !== []) {
            return null;
        }

        return [
            'key' => "app:{$app}",
            'name' => $app,
            'kind' => 'app',
            'manager' => 'docker',
            'status' => 'not_deployed',
            'ports' => [],
            'details' => ['managed' => 'true'],
            'missing' => true,
        ];
    }

    /** @return list<array{ts: int, cpu: float|null, mem: int|null, rx: float|null, tx: float|null}> */
    private function history(Machine $machine, string $service, int $window): array
    {
        $since = now()->getTimestamp() - $window;
        $bucket = max(15, (int) ceil($window / self::MAX_POINTS));

        $rows = ServiceSample::query()
            ->where('machine_id', $machine->id)
            ->where('service', $service)
            ->where('ts', '>=', $since)
            ->orderBy('ts')
            ->get(['ts', 'cpu', 'mem_used', 'net_rx', 'net_tx']);

        $points = [];
        $previous = null;
        foreach ($rows->groupBy(fn (ServiceSample $s) => intdiv($s->ts, $bucket)) as $group) {
            $last = $group->last();
            $rx = $tx = null;
            if ($previous !== null && $last->ts > $previous->ts && $last->net_rx !== null && $previous->net_rx !== null) {
                $seconds = $last->ts - $previous->ts;
                $rx = max(0, $last->net_rx - $previous->net_rx) / $seconds;
                $tx = max(0, ($last->net_tx ?? 0) - ($previous->net_tx ?? 0)) / $seconds;
            }
            $previous = $last;

            $points[] = [
                'ts' => (int) $last->ts,
                'cpu' => $group->avg('cpu') === null ? null : round((float) $group->avg('cpu'), 2),
                'mem' => $group->avg('mem_used') === null ? null : (int) $group->avg('mem_used'),
                'rx' => $rx === null ? null : round($rx, 1),
                'tx' => $tx === null ? null : round($tx, 1),
            ];
        }

        return $points;
    }

    /** @param  array<string, mixed>  $found */
    private static function removable(Machine $machine, array $found): bool
    {
        $key = (string) ($found['key'] ?? '');

        return ($found['container'] ?? false) === true
            || ($found['missing'] ?? false) === true
            || (str_starts_with($key, 'systemd:') && DaemonJobQueue::canRemoveSystemd($machine));
    }
}
