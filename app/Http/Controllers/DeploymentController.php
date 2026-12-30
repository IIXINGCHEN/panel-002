<?php

namespace App\Http\Controllers;

use App\Http\Resources\MachineResource;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\Deploys\AppDeploys;
use App\Support\Deploys\AppReleases;
use App\Support\Deploys\DeployFailure;
use App\Support\Deploys\ServiceLabels;
use App\Support\Projects\Placement;
use App\Support\ServiceTemplates\ServiceTemplateCatalog;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Every deploy and rollback across the workspace's machines, newest first.
 * Each app's own page keeps its full history; this is the recent ones in
 * one place.
 */
class DeploymentController extends Controller
{
    public const int LIMIT = 100;

    public function index(Workspace $workspace, ServiceTemplateCatalog $templates): Response
    {
        // ServerOS's agent machines live on the Agents side, as on Services.
        $machines = $workspace->countedMachines()->orderBy('name')->get();

        return Inertia::render('workspace/Deployments', [
            'workspace' => $workspace->toPageProps(),
            'deploys' => fn () => $this->deploys($machines),
            'limit' => self::LIMIT,
            'machines' => fn () => $machines->map(fn (Machine $machine) => [
                'id' => $machine->id,
                'name' => $machine->name,
                'connection' => MachineResource::connection($machine),
            ])->values(),
            'templates' => fn () => $templates->toPageProps(),
            'deployEnabled' => (bool) config('daemon.commands_enabled') && filled(config('daemon.gateway_internal_url')),
        ]);
    }

    /** Marks failed deploys as done, so they leave Needs fixing, or puts them back there. They stay in the list as failed. */
    #[Audited]
    public function dismiss(Request $request, Workspace $workspace): RedirectResponse
    {
        Gate::authorize('manageMachines', $workspace);

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.self::LIMIT],
            'ids.*' => ['uuid'],
            'done' => ['required', 'boolean'],
        ]);
        $done = (bool) $data['done'];

        $jobs = DaemonJob::query()
            ->whereIn('id', $data['ids'])
            ->whereIn('machine_id', $workspace->machines()->select('id'))
            ->whereIn('kind', DaemonJob::LONG_KINDS)
            ->whereNotNull('service')
            ->whereNull('dismissed_at', not: ! $done)
            ->with('machine')
            ->get()
            ->filter(fn (DaemonJob $job) => in_array($job->state, AppDeploys::FAILED, true) || $job->isStale());
        $first = $jobs->first();
        if ($first === null) {
            AuditContext::nothingChanged();

            return back();
        }

        // Not through the model: when the machine last reported on a deploy mustn't move.
        DaemonJob::query()->toBase()->whereIn('id', $jobs->modelKeys())->update(['dismissed_at' => $done ? now() : null]);

        $one = $jobs->count() === 1;
        Activity::record(
            $workspace,
            $done ? 'deploy.dismiss' : 'deploy.undismiss',
            $one ? $first->machine->service_labels['app:'.$first->service] ?? (string) $first->service : $jobs->count().' deploys',
            $one ? $first->machine : null,
        );

        return back();
    }

    /**
     * @param  Collection<int, Machine>  $machines
     * @return list<array<string, mixed>>
     */
    private function deploys(Collection $machines): array
    {
        $byId = $machines->keyBy('id');
        $jobs = DaemonJob::query()
            ->whereIn('machine_id', $machines->modelKeys())
            ->whereIn('kind', DaemonJob::LONG_KINDS)
            ->whereNotNull('service')
            ->with('user:id,name')
            ->latest()
            ->limit(self::LIMIT)
            ->get()
            // What a failed deploy's explanation reads.
            ->each(fn (DaemonJob $job) => $job->setRelation('machine', $byId[$job->machine_id]));
        AppReleases::preload($machines->only($jobs->pluck('machine_id')->unique()->all()));

        $apps = [];
        foreach ($jobs->groupBy(fn (DaemonJob $job) => $job->machine_id.' '.$job->service) as $key => $ofApp) {
            $apps[$key] = $this->app($ofApp->firstOrFail()->machine, $ofApp);
        }

        return array_values($jobs->map(function (DaemonJob $job) use ($apps): array {
            $app = $apps[$job->machine_id.' '.$job->service];
            $row = AppDeploys::row($job);

            return [
                ...$row,
                'keyLine' => $row['explanation'] === null && in_array($job->state, AppDeploys::FAILED, true) ? self::keyLine($job) : null,
                'machine' => ['id' => $job->machine->id, 'name' => $job->machine->name],
                'service' => (string) $job->service,
                'name' => $job->machine->service_labels['app:'.$job->service] ?? (string) $job->service,
                'icon' => $app['icon'],
                'logo' => $app['logo'],
                'serviceKey' => $app['serviceKey'],
                'fromGit' => $app['fromGit'],
                'live' => $app['liveJob'] === $job->id,
                'removed' => AppDeploys::removed($job->machine, $job),
                'dismissed' => $job->dismissed_at !== null,
                ...self::repository($job),
            ];
        })->all());
    }

    /**
     * What a deploy's row needs to know of its app: its logo, the page it
     * has (if any) and which of these deploys is the one running.
     *
     * @param  \Illuminate\Support\Collection<int, DaemonJob>  $jobs  the app's own, newest first
     * @return array{icon: string|null, logo: string|null, serviceKey: string|null, fromGit: bool, liveJob: string|null}
     */
    private function app(Machine $machine, \Illuminate\Support\Collection $jobs): array
    {
        $app = (string) $jobs->firstOrFail()->service;
        $kept = $jobs->reject(fn (DaemonJob $job) => AppDeploys::removed($machine, $job));
        $spec = $kept->map(fn (DaemonJob $job) => $job->kind === 'deploy' ? ($job->command['job'] ?? null) : null)
            ->first(fn (mixed $spec) => AppDeploys::isApp($spec));
        $container = AppReleases::find($machine, $app) ?? Placement::containers($machine, $app)[0] ?? null;

        // An offline machine's last scan can't say what it's running now.
        $running = $container !== null
            && ($container['status'] ?? null) === 'running'
            && in_array(MachineResource::connection($machine), ['online', 'degraded'], true);

        return [
            'icon' => $container === null ? null : ServiceLabels::iconUrl($machine, $container),
            'logo' => is_string($container['details']['image'] ?? null) ? $container['details']['image'] : null,
            'serviceKey' => $spec !== null ? "app:{$app}" : ($container === null ? null : AppReleases::routeKey($machine, $container)),
            'fromGit' => $spec !== null && filled($spec['repo'] ?? null) && ! str_contains((string) $spec['repo'], '/api/deploy-sources/'),
            'liveJob' => $running ? $kept->firstWhere('state', 'succeeded')?->id : null,
        ];
    }

    /** The line of a failed deploy's log that says most about why, for one nothing else explains. */
    private static function keyLine(DaemonJob $job): ?string
    {
        // "could not start git" says it already; "docker build exited 1" doesn't.
        if (preg_match('/ exited \d+$/', (string) ($job->error['message'] ?? '')) !== 1) {
            return null;
        }
        $tail = is_array($job->error['output_tail'] ?? null) ? $job->error['output_tail'] : [];

        return DeployFailure::keyLine(array_filter(
            [...($job->log ?? []), ...$tail],
            // Clearing up after a failed deploy looks for a container that was never made.
            fn (mixed $line) => is_string($line) && ! str_contains($line, 'No such container'),
        ));
    }

    /** @return array{repo: string|null, branch: string|null, commitUrl: string|null} */
    private static function repository(DaemonJob $job): array
    {
        $spec = (array) ($job->command['job'] ?? []);
        $repo = is_string($spec['repo'] ?? null) ? $spec['repo'] : '';
        if ($repo === '' || str_contains($repo, '/api/deploy-sources/')) {
            return ['repo' => null, 'branch' => null, 'commitUrl' => null];
        }
        // host/owner/name, from an HTTPS or an SSH address, and never the login in it.
        $matched = preg_match('#^(?:https?://|ssh://)?(?:[^@/]+@)?([^/:]+)(?::\d+/|[:/])(.+?)(?:\.git)?/?$#', $repo, $match) === 1;
        $commit = is_string($spec['commit'] ?? null) ? $spec['commit'] : '';

        return [
            'repo' => $matched ? $match[2] : null,
            'branch' => is_string($spec['branch'] ?? null) ? $spec['branch'] : null,
            'commitUrl' => $matched && in_array($match[1], ['github.com', 'gitlab.com'], true) && preg_match('/^[0-9a-f]{40}$/', $commit) === 1
                ? 'https://'.$match[1].'/'.$match[2].($match[1] === 'gitlab.com' ? '/-' : '').'/commit/'.$commit
                : null,
        ];
    }
}
