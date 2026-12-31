<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\DeploySource;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\AppDatabase;
use App\Support\Deploys\AppDeploys;
use App\Support\Deploys\AppDomainChange;
use App\Support\Deploys\AppLimits;
use App\Support\Deploys\AppVersions;
use App\Support\Deploys\DeployOnPush;
use App\Support\Deploys\DeployRequest;
use App\Support\Deploys\EnvFile;
use App\Support\Deploys\ServiceLabels;
use App\Support\Integrations\GitLab\GitLabHooks;
use App\Support\Integrations\GitLab\GitLabRepositories;
use App\Support\Integrations\IntegrationFailed;
use App\Support\Projects\AppSettings;
use App\Support\Updates\PanelPorts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class AppVersionController extends Controller
{
    public static function lastDeploy(Machine $machine, ?string $container): ?DaemonJob
    {
        if (! preg_match('/^\/?serveros-(.+)-[0-9a-f]{12}(?:-b)?$/', (string) $container, $match)) {
            return null;
        }

        return self::lastDeployOf($machine, $match[1]);
    }

    public static function lastDeployOf(Machine $machine, string $service): ?DaemonJob
    {
        return DaemonJob::query()
            ->where('machine_id', $machine->id)
            ->where('kind', 'deploy')
            ->where('service', $service)
            ->where('state', 'succeeded')
            ->latest()
            ->get()
            ->first(fn (DaemonJob $job) => AppDeploys::isApp($job->command['job'] ?? null));
    }

    #[Audited]
    public function store(Request $request, Workspace $workspace, Machine $machine, string $service, DaemonJobQueue $queue): JsonResponse
    {
        Gate::authorize('manageMachines', $workspace);
        abort_unless($machine->workspace_id === $workspace->id, 404);

        $token = $request->validate(['source' => ['required', 'string', 'size:48']])['source'];
        $source = DeploySource::query()->where('workspace_id', $workspace->id)->where('token', $token)->first();
        if ($source === null || ! $source->usable()) {
            throw ValidationException::withMessages(['source' => 'That upload has expired. Upload it again.']);
        }

        $last = AppDeploys::spec($machine, $service);
        abort_if($last === null || AppDeploys::isImage($last), 404, 'This service wasn’t deployed from code.');

        if (($reason = $queue->unavailable($machine, 'deploy')) !== null) {
            return response()->json(['error' => $reason], 409);
        }

        $job = [...$last, 'repo' => $source->repoUrl(), 'commit' => $source->commit];

        try {
            $record = $queue->deploy($machine, $request->user(), $job);
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 503);
        }

        // Uploaded code has no repository to push to, so deploying each push stops.
        $stopped = DeployOnPush::setting($machine, $service)['on'];
        if ($stopped) {
            $settings = $machine->app_settings ?? [];
            $settings[$service]['deploy_on_push'] = false;
            $machine->forceFill(['app_settings' => $settings])->save();
            Activity::record($workspace, 'app.settings', $service, $machine, meta: ['deploy_on_push' => false, 'reason' => 'upload']);
        }

        return response()->json(['jobId' => $record->id, 'state' => 'queued', 'pushDeploysStopped' => $stopped], 202);
    }

    #[Audited]
    public function rollback(Request $request, Workspace $workspace, Machine $machine, string $service, AppVersions $versions): JsonResponse
    {
        Gate::authorize('manageMachines', $workspace);
        abort_unless($machine->workspace_id === $workspace->id, 404);

        $data = $request->validate([
            'commit' => ['required', 'string', 'max:64'],
            'with_data' => ['sometimes', 'boolean'],
            'confirm' => ['required', 'string', 'max:255'],
        ]);
        if ($data['confirm'] !== $service) {
            return response()->json(['errors' => ['confirm' => ['Type the app’s name to confirm.']]], 422);
        }

        try {
            $job = $versions->rollback($machine, $request->user(), $service, $data['commit'], (bool) ($data['with_data'] ?? false));
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 409);
        }

        return response()->json(['jobId' => $job->id, 'state' => 'queued'], 202);
    }

    public function variables(Workspace $workspace, Machine $machine, string $service, AppSettings $settings): JsonResponse
    {
        Gate::authorize('manageMachines', $workspace);
        abort_unless($machine->workspace_id === $workspace->id, 404);
        abort_unless(AppDeploys::isApp(AppSettings::lastDeploy($machine, $service)?->command['job'] ?? null), 404, 'This service wasn’t deployed from code.');

        return response()->json($settings->readApp($machine, $service));
    }

    #[Audited]
    public function updateVariables(Request $request, Workspace $workspace, Machine $machine, string $service, AppSettings $settings): JsonResponse
    {
        Gate::authorize('manageMachines', $workspace);
        abort_unless($machine->workspace_id === $workspace->id, 404);
        abort_unless(AppDeploys::isApp(AppSettings::lastDeploy($machine, $service)?->command['job'] ?? null), 404, 'This service wasn’t deployed from code.');
        $data = $request->validate([
            'set' => ['array', 'max:'.EnvFile::MAX_VARIABLES],
            'set.*' => ['nullable', 'string', 'max:'.EnvFile::MAX_VALUE_BYTES],
            'remove' => ['array', 'max:'.EnvFile::MAX_VARIABLES],
            'remove.*' => ['string', 'max:128'],
        ]);

        $set = array_map(fn ($value) => (string) $value, (array) ($data['set'] ?? []));
        $changed = $settings->writeApp($machine, $service, $set, array_values(array_map('strval', (array) ($data['remove'] ?? []))), $request->user());
        if ($changed === []) {
            AuditContext::nothingChanged();
        } else {
            Activity::record($workspace, 'app.variables', $service, $machine, meta: ['names' => $changed]);
        }

        return response()->json(['changed' => $changed, 'jobId' => $changed === [] ? null : AppSettings::lastDeploy($machine, $service)?->id]);
    }

    #[Audited]
    public function settings(Request $request, Workspace $workspace, Machine $machine, string $service, GitLabHooks $hooks): JsonResponse
    {
        Gate::authorize('manageMachines', $workspace);
        abort_unless($machine->workspace_id === $workspace->id, 404);
        $spec = AppDeploys::spec($machine, $service);
        abort_if($spec === null, 404, 'This service wasn’t deployed from code.');

        $databases = array_map(fn (array $s) => ServiceLabels::identity($s), AppDatabase::candidates($machine));
        $data = $request->validate([
            'snapshot_before' => ['sometimes', 'boolean'],
            'database' => ['sometimes', 'string', Rule::in(['auto', 'none', ...$databases])],
            'deploy_on_push' => ['sometimes', 'boolean'],
            'push_branch' => ['sometimes', 'string', 'max:200', 'regex:'.DeployOnPush::BRANCH_PATTERN],
            'push_only_newest' => ['sometimes', 'boolean'],
        ], ['database.in' => 'That database isn’t on this machine.', 'push_branch.regex' => 'That isn’t a branch name.']);

        $repo = is_string($spec['repo'] ?? null) ? $spec['repo'] : null;
        $gitlab = DeployOnPush::repoName($repo) === null ? app(GitLabRepositories::class)->find($workspace, $repo) : null;
        if (($data['deploy_on_push'] ?? false) && $gitlab !== null) {
            try {
                $hooks->ensure($gitlab[0], $gitlab[1]);
            } catch (IntegrationFailed $e) {
                return response()->json(['errors' => ['deploy_on_push' => [$e->getMessage()]]], 422);
            }
        } elseif (($data['deploy_on_push'] ?? false) && ($problem = DeployOnPush::cannotWatch($workspace, $repo)) !== null) {
            return response()->json(['message' => $problem, 'errors' => ['deploy_on_push' => [$problem]]], 422);
        }

        $settings = $machine->app_settings ?? [];
        $before = $settings[$service] ?? [];
        $settings[$service] = [...$before, ...array_intersect_key($data, array_flip(['snapshot_before', 'database', 'deploy_on_push', 'push_branch', 'push_only_newest']))];
        if ($data['deploy_on_push'] ?? false) {
            $settings[$service]['push_user_id'] = $request->user()->id;
        }
        $machine->forceFill(['app_settings' => $settings])->save();

        if ($gitlab !== null && array_key_exists('deploy_on_push', $data) && ! $data['deploy_on_push']) {
            $hooks->sync($workspace);
        }

        $changed = array_diff_key(array_filter($settings[$service], fn ($value, $key) => ($before[$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH), ['push_user_id' => true]);
        if ($changed !== []) {
            Activity::record($workspace, 'app.settings', $service, $machine, meta: $changed);
        } else {
            AuditContext::nothingChanged();
        }

        return response()->json(['snapshotBefore' => $machine->snapshotsBeforeDeploy($service), 'database' => AppDatabase::setting($machine, $service), 'deployOnPush' => DeployOnPush::setting($machine, $service)]);
    }

    #[Audited]
    public function limits(Request $request, Workspace $workspace, Machine $machine, string $service, DaemonJobQueue $queue, AppLimits $limits): JsonResponse
    {
        Gate::authorize('manageMachines', $workspace);
        abort_unless($machine->workspace_id === $workspace->id, 404);
        abort_if(self::lastDeployOf($machine, $service) === null, 404, 'This service wasn’t deployed from code.');

        $changed = $limits->change($machine, $service, ['cpus' => $request->input('cpus'), 'memory_mb' => $request->input('memory_mb')], $request->user(), $queue);
        if ($changed['job'] === null) {
            AuditContext::nothingChanged();
        } else {
            Activity::record($workspace, 'app.limits', $service, $machine, meta: array_filter($changed['limits'], fn ($value) => $value !== null));
        }

        return response()->json(['limits' => AppLimits::setting($machine, $service), 'jobId' => $changed['job']?->id]);
    }

    /** @return array{setting: array{cpus: float|null, memoryMb: int|null}|null, applied: array{cpus: float|null, memoryMb: int|null}|null, unavailable: string|null, max: array{cpus: int|null, memoryMb: int|null}} */
    public static function limitsProps(Machine $machine, DaemonJob $deploy): array
    {
        return [
            'setting' => AppLimits::setting($machine, (string) $deploy->service),
            'applied' => AppLimits::applied($deploy),
            'unavailable' => AppLimits::unavailable($machine, $deploy),
            'max' => AppLimits::machineMax($machine),
        ];
    }

    /** @return array{setting: string, current: array{name: string, display: string}|null, options: list<array{value: string, label: string}>} */
    public static function databaseProps(Machine $machine, DaemonJob $deploy): array
    {
        $current = AppDatabase::for($machine, (string) $deploy->service, (array) ($deploy->command['job']['env'] ?? []));

        return [
            'setting' => AppDatabase::setting($machine, (string) $deploy->service),
            'current' => $current === null ? null : ['name' => ltrim((string) $current['name'], '/'), 'display' => ServiceLabels::display($machine, $current)],
            'options' => array_map(fn (array $s) => ['value' => ServiceLabels::identity($s), 'label' => ServiceLabels::display($machine, $s)], AppDatabase::candidates($machine)),
        ];
    }

    #[Audited]
    public function domain(Request $request, Workspace $workspace, Machine $machine, string $service, DaemonJobQueue $queue, AppDomainChange $change): JsonResponse
    {
        Gate::authorize('manageMachines', $workspace);
        abort_unless($machine->workspace_id === $workspace->id, 404);

        $request->merge(['domain' => DeployRequest::bareDomain($request->input('domain'))]);
        $data = $request->validate([
            'domain' => ['required', 'string', 'max:253', 'regex:'.DeployRequest::DOMAIN_PATTERN],
            'wildcard' => ['sometimes', 'boolean'],
            'others' => ['sometimes', 'array', 'max:'.AppDomainChange::MAX_OTHER_DOMAINS],
            'others.*' => ['string', 'max:300'],
            'move_settings' => ['sometimes', 'boolean'],
        ], ['domain.regex' => 'Enter a domain like app.example.com.']);

        $last = AppDomainChange::liveDeployOf($machine, $service);
        abort_if($last === null, 404, 'This service wasn’t deployed from code or an image.');
        // Before the change is built: an upload is committed again in it.
        if (($reason = $queue->unavailable($machine, 'deploy')) !== null) {
            return response()->json(['error' => $reason], 409);
        }

        $changed = $change->job(
            $machine,
            $last,
            $data['domain'],
            $request->has('wildcard') ? $request->boolean('wildcard') : null,
            array_key_exists('others', $data) ? array_values($data['others']) : null,
            $request->boolean('move_settings'),
        );

        $sharing = $request->boolean('share_ports') && PanelPorts::canShare($machine, $request->user());
        try {
            $job = DeployRequest::withProxy($changed['job'], DeployRequest::proxy($machine, $data['domain'], null, $sharing));
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['domain' => collect($e->errors())->flatten()->first()]);
        }

        try {
            $record = $sharing && PanelPorts::needed($machine, $job)
                ? PanelPorts::deploy($queue, $machine, $request->user(), $job)
                : $queue->deploy($machine, $request->user(), $job);
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 503);
        }

        return response()->json(['jobId' => $record->id, 'state' => 'queued'], 202);
    }

    /** @return list<string> */
    public static function mentions(DaemonJob $deploy): array
    {
        // Only the main domain moves with "Also update settings".
        $main = DeployRequest::plainDomains($deploy->command['job']['domains'] ?? [])[0] ?? null;
        if ($main === null) {
            return [];
        }
        $pattern = DeployRequest::hostPattern($main);
        $mentions = fn (array $values) => array_keys(array_filter($values, fn ($value) => is_string($value) && preg_match($pattern, $value) === 1));

        $names = $mentions($deploy->command['job']['env'] ?? []);
        foreach ($mentions($deploy->command['job']['files'] ?? []) as $file) {
            foreach (preg_split('/\R/', (string) $deploy->command['job']['files'][$file]) ?: [] as $line) {
                if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)=/', $line, $m) && preg_match($pattern, $line) === 1) {
                    $names[] = $m[1];
                }
            }
        }

        return array_values(array_unique($names));
    }
}
