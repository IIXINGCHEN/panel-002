<?php

namespace App\Support\Workflows;

use App\Enums\WorkspacePermission;
use App\Jobs\OpenAgentPullRequest;
use App\Models\Activity;
use App\Models\Backup;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\Monitor;
use App\Models\Project;
use App\Models\ProjectEnvironment;
use App\Models\ProjectNode;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Notifications\WorkflowMessage;
use App\Support\Audit\AuditContext;
use App\Support\Backups\BackupRunner;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\AppVersions;
use App\Support\Deploys\HostControl;
use App\Support\Edition;
use App\Support\Extensions\Extensions;
use App\Support\Fixes\FixRunner;
use App\Support\GitHub\GitHubApp;
use App\Support\Integrations\N8n\N8nStep;
use App\Support\Monitors\HostResolver;
use App\Support\Monitors\MonitorAlerts;
use App\Support\Monitors\MonitorRunner;
use App\Support\Projects\Environments;
use App\Support\Projects\ProjectData;
use Illuminate\Database\RecordsNotFoundException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;
use Throwable;

/** @phpstan-type StepResult array{state: string, app?: string, backup?: int, snapshot?: int|null, before?: string|null, message?: string, port?: string, jobs?: list<string>, until?: int, deadline?: int, releaseBy?: int, timeout?: int, summary?: string, pr?: string|null, model?: string|null, phase?: string|null, expired?: string, response?: mixed, status?: int} */
class WorkflowEngine
{
    public const MAX_STEPS = 50;

    public const JOB_TIMEOUT_MINUTES = 45;

    public const LOG_LIMIT = 400;

    /** Steps an agent's run snapshots the service's data before. */
    public const SNAPSHOT_BEFORE = ['stop', 'command', 'release'];

    public const SNAPSHOT_TIMEOUT_MINUTES = 120;

    public function __construct(
        private readonly DaemonJobQueue $queue,
        private readonly MonitorRunner $monitors,
        private readonly MonitorAlerts $alerts,
        private readonly BackupRunner $backups,
        private readonly HostResolver $resolver,
        private readonly ProjectData $data,
        private readonly Environments $environments,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  bool  $paid  the run is paid for some other way (an agent on a package's machine), so it needs no plan
     * @param  array<string, mixed>|null  $agent  the AI agent that asked for it (AgentRuns); a pending approval holds the run until a person decides
     */
    public function start(Workflow $workflow, string $kind, string $summary, array $data = [], ?User $user = null, bool $limited = true, bool $paid = false, ?array $agent = null): ?WorkflowRun
    {
        $workspace = $workflow->workspace;
        if (! $paid && ! $workspace->hasAutomations()) {
            return null;
        }
        if ($limited && $workflow->runs()->where('started_at', '>=', now()->subHour())->count() >= Workflow::RUNS_PER_HOUR) {
            Log::info('Workflow run skipped: hourly limit', ['workflow' => $workflow->id]);

            return null;
        }

        $trigger = $workflow->triggerNode();
        $waiting = ($agent['approval']['state'] ?? null) === 'pending';
        $run = $workflow->runs()->create([
            'user_id' => $user?->id,
            'impersonation_session_id' => AuditContext::viewAsSession($user),
            'state' => $waiting ? AgentRuns::STATE : 'running',
            'agent' => $agent,
            // Started through a connection that can't run commands, it deploys nothing that controls a machine.
            'host_control' => $workflow->host_control && HostControl::allowed(),
            'trigger' => ['kind' => $kind, 'summary' => mb_substr($summary, 0, 200), 'data' => $data],
            'graph' => $workflow->graph,
            'steps' => [],
            'frontier' => $trigger ? [$trigger['id']] : [],
            'logs' => [],
            'started_at' => now(),
        ]);
        $workflow->forceFill(['last_run_at' => now()])->saveQuietly();

        $who = AgentRuns::meta(AgentRuns::of($run));
        if ($waiting) {
            $this->log($run, null, 'info', ($agent['name'] ?? 'An agent').' asked to run it. It waits for someone to approve it.');
            $run->save();
            Activity::record($workspace, 'workflow.ask', $workflow->name, null, $user, ['run' => $run->id, ...$who]);

            return $run->refresh();
        }

        $this->log($run, null, 'info', "Run #{$run->id} started: {$summary}");
        Activity::record($workspace, 'workflow.run', $workflow->name, null, $user, ['run' => $run->id, 'trigger' => $kind, ...$who]);

        $this->advance($run);

        return $run->refresh();
    }

    public function advance(WorkflowRun $run): void
    {
        DB::transaction(function () use ($run) {
            /** @var WorkflowRun $locked */
            $locked = WorkflowRun::query()->lockForUpdate()->findOrFail($run->id);
            $run->setRawAttributes($locked->getAttributes(), true);
            if ($run->finished()) {
                return;
            }

            $taken = 0;
            while (($id = $this->shift($run)) !== null && $taken < self::MAX_STEPS) {
                $steps = $run->steps;
                if (isset($steps[$id]['state']) && $steps[$id]['state'] !== 'pending') {
                    continue;
                }
                $node = $this->node($run, $id);
                if ($node === null) {
                    continue;
                }
                $taken++;

                $steps[$id] = ['state' => 'running', 'startedAt' => now()->getTimestamp(), ...($steps[$id] ?? [])];
                $steps[$id]['state'] = 'running';
                $run->steps = $steps;

                try {
                    $result = $this->snapshotFirst($run, $node) ?? $this->execute($run, $node);
                } catch (Throwable $e) {
                    report($e);
                    $result = ['state' => 'failed', 'message' => self::failure($e)];
                }
                $this->settle($run, $node, $result);
            }

            if (count($run->steps) >= self::MAX_STEPS && $run->frontier !== []) {
                $this->log($run, null, 'warning', 'Stopped after '.self::MAX_STEPS.' steps.');
                $run->frontier = [];
            }

            $this->finishIfDone($run);
            $run->save();
        });

        $this->afterFinish($run);
    }

    /** What waits on a run: a fix whose step started it. */
    private function afterFinish(WorkflowRun $run): void
    {
        if ($run->finished() && isset($run->agent['fix'])) {
            app(FixRunner::class)->workflowFinished($run);
        }
    }

    public function jobFinished(DaemonJob $job): void
    {
        $run = $job->workflow_run_id ? WorkflowRun::query()->find($job->workflow_run_id) : null;
        if ($run === null || $run->finished() || $job->workflow_node === null) {
            return;
        }

        DB::transaction(function () use ($run, $job) {
            $locked = WorkflowRun::query()->lockForUpdate()->findOrFail($run->id);
            $run->setRawAttributes($locked->getAttributes(), true);
            $step = $run->steps[$job->workflow_node] ?? null;
            $node = $this->node($run, $job->workflow_node);
            if ($step === null || ($step['state'] ?? null) !== 'running' || $node === null) {
                return;
            }

            $jobs = DaemonJob::query()->whereIn('id', $step['jobs'] ?? [])->get();
            if ($jobs->contains(fn (DaemonJob $j) => ! in_array($j->state, ['succeeded', 'failed', 'cancelled', 'timed_out', 'refused'], true))) {
                return;
            }

            if (($step['phase'] ?? null) === 'snapshot') {
                $backup = Backup::query()->find((int) ($step['backup'] ?? 0));
                if ($backup !== null && in_array($backup->state, ['queued', 'running'], true) && ($finished = $jobs->firstWhere('id', $backup->daemon_job_id)) !== null) {
                    BackupRunner::record($finished);
                    $backup->refresh();
                }
                $this->snapshotTaken($run, $node, $backup);
                $run->save();

                return;
            }

            $copyFailed = fn (DaemonJob $j) => in_array($node['kind'], ['copy_data', 'command', 'agent'], true) && (int) ($j->result['exit_code'] ?? 0) !== 0;
            $failed = $jobs->first(fn (DaemonJob $j) => $j->state !== 'succeeded' || $copyFailed($j));
            if ($node['kind'] === 'agent') {
                if (($step['phase'] ?? null) === 'pull_request') {
                    return;
                }
                $this->settle($run, $node, $this->agentFinished($run, $node, $jobs->first(), $failed !== null));
                $run->save();

                return;
            }
            if ($failed && $node['kind'] === 'release' && self::alreadyReleasing($failed)) {
                $this->settle($run, $node, $this->held($run, (int) ($step['releaseBy'] ?? now()->addMinutes(self::JOB_TIMEOUT_MINUTES)->getTimestamp())));
                $run->save();

                return;
            }
            foreach ($jobs as $j) {
                foreach (array_slice($j->log ?? [], -8) as $line) {
                    $this->log($run, $node['id'], 'info', mb_substr((string) $line, 0, 300));
                }
            }
            $result = $failed
                ? ['state' => 'failed', 'message' => $failed->state === 'succeeded' && $copyFailed($failed)
                    ? ($node['kind'] === 'command' ? 'The command' : 'A copy').' stopped (exit code '.(int) $failed->result['exit_code'].'). Its log on the machine’s page says why.'
                    : $this->jobError($failed)]
                : ['state' => 'succeeded', 'message' => $this->jobSuccess($node, $jobs->first())];
            $done = $jobs->first()->result ?? [];
            if (! $failed && $node['kind'] === 'release' && isset($done['release'], $done['previous']) && $done['previous'] !== ($done['commit'] ?? null)) {
                $result['rollbackTo'] = (string) $done['previous'];
            }
            $this->settle($run, $node, $result);
            $run->save();
        });

        $this->advance($run);
    }

    public function tick(): int
    {
        $moved = 0;

        WorkflowRun::query()
            ->where('state', 'running')
            ->where(fn ($q) => $q->whereNull('wake_at')->orWhere('wake_at', '<=', now()))
            ->where('started_at', '<=', now()->subSeconds(5))
            ->limit(200)
            ->get()
            ->each(function (WorkflowRun $run) use (&$moved) {
                $changed = false;
                foreach ($run->steps as $id => $step) {
                    $node = $this->node($run, $id);
                    if ($node === null) {
                        continue;
                    }
                    if (($step['state'] ?? null) === 'waiting' && ($step['until'] ?? 0) <= now()->getTimestamp()) {
                        $this->resume($run, $node);
                        $changed = true;
                    } elseif (($step['state'] ?? null) === 'running' && ($step['startedAt'] ?? 0) < now()->subMinutes($minutes = (int) ($step['timeout'] ?? self::JOB_TIMEOUT_MINUTES))->getTimestamp()) {
                        $this->settle($run, $node, ['state' => 'failed', 'message' => is_string($step['expired'] ?? null) ? $step['expired'] : "The machine didn’t report back within {$minutes} minutes."]);
                        $changed = true;
                    }
                }
                if ($changed) {
                    $run->save();
                    $this->advance($run);
                    $moved++;
                }
            });

        return $moved;
    }

    public function cancel(WorkflowRun $run, User $user): void
    {
        if ($run->finished()) {
            AuditContext::nothingChanged();

            return;
        }
        $steps = $run->steps;
        foreach ($steps as $id => $step) {
            if (in_array($step['state'] ?? null, ['running', 'waiting', 'pending'], true)) {
                $steps[$id]['state'] = 'cancelled';
                $steps[$id]['finishedAt'] = now()->getTimestamp();
            }
        }
        $run->steps = $steps;
        $run->frontier = [];
        $by = AuditContext::viewAsSession($user) === null ? $user->name : AuditContext::SUPPORT;
        $this->log($run, null, 'warning', "Cancelled by {$by}.");
        $run->forceFill(['state' => 'cancelled', 'finished_at' => now(), 'wake_at' => null])->save();
        Activity::record($run->workflow->workspace_id, 'workflow.cancel', $run->workflow->name, null, $user, ['run' => $run->id, ...AgentRuns::meta(AgentRuns::of($run))]);
        $this->afterFinish($run);
    }

    /**
     * @param  array<string, mixed>  $node
     * @return StepResult
     */
    private function execute(WorkflowRun $run, array $node): array
    {
        $rules = (array) ($node['rules'] ?? []);
        $workflow = $run->workflow;

        // A run keeps the access it started with: what it deploys is held to it in the job queue (HostControl).
        return HostControl::within($run->host_control, fn (): array => AuditContext::within(['via' => 'workflow', 'workflow' => $workflow->name, 'run' => $run->id], fn (): array => match ($node['kind']) {
            'trigger' => ['state' => 'succeeded', 'message' => $run->trigger['summary']],
            'redeploy' => $this->redeploy($run, $node, $rules),
            'release' => $this->release($run, $node, $rules),
            'restart', 'start', 'stop' => $this->serviceAction($run, $node, $rules, $node['kind']),
            'command' => $this->command($run, $node, $rules),
            'agent' => $this->agent($run, $node, $rules),
            'backup' => $this->backup($run, $node, $rules),
            'copy_data' => $this->copyData($run, $node, $rules),
            'promote' => $this->promote($run, $node, $rules),
            'check_monitor' => $this->checkMonitor($run, $rules, now()->getTimestamp() + 60 * max(1, min(30, (int) ($rules['timeout'] ?? 5)))),
            'http' => $this->http($run, $rules),
            'n8n' => app(N8nStep::class)->start($run, $node, $rules),
            'alert' => $this->alert($run, $rules),
            'wait' => ['state' => 'waiting', 'until' => now()->getTimestamp() + 60 * max(1, min(1440, (int) ($rules['minutes'] ?? 1))), 'message' => 'Waiting '.max(1, (int) ($rules['minutes'] ?? 1)).' min'],
            'branch' => $this->branch($run, $rules),
            default => ['state' => 'failed', 'message' => "{$workflow->name} has a step this version doesn’t know."],
        }));
    }

    /**
     * An agent's run snapshots a service's data before a step that stops or
     * changes it, when the machine has somewhere to keep backups. The step
     * runs once the snapshot is done, and never if it fails.
     *
     * @param  array<string, mixed>  $node
     * @return StepResult|null null to run the step now
     */
    private function snapshotFirst(WorkflowRun $run, array $node): ?array
    {
        if (! is_array($run->agent) || ! in_array($node['kind'], self::SNAPSHOT_BEFORE, true) || array_key_exists('snapshot', $run->steps[$node['id']] ?? [])) {
            return null;
        }
        $rules = (array) ($node['rules'] ?? []);
        [$machine, $user, $error] = $this->machineAndUser($run, $rules);
        if ($error !== null || $machine === null || $user === null) {
            return null;
        }
        [$key, $service, $error] = $this->service($run, $machine, $rules);
        if ($error !== null || $service === null) {
            return null;
        }

        $steps = $run->steps;
        $steps[$node['id']]['snapshot'] = null;
        $run->steps = $steps;
        $label = $node['title'] !== '' ? $node['title'] : WorkflowText::kindLabel($node['kind']);
        if (! collect($machine->backupableServices())->contains(fn (array $s) => $s['key'] === $key)) {
            return null;
        }
        if (($why = $this->backups->unavailable($machine)) !== null) {
            $this->log($run, $node['id'], 'warning', "{$label}: no snapshot first, as {$machine->name} can’t back up now: {$why}");

            return null;
        }

        $since = now()->subSecond();
        try {
            $this->backups->run($machine, $user, 'workflow', $key);
        } catch (RuntimeException $e) {
            return ['state' => 'failed', 'message' => "Couldn’t take a snapshot of {$service['name']} first, so this step didn’t run: {$e->getMessage()}"];
        }
        $backup = Backup::query()->where('machine_id', $machine->id)->where('service', $key)->where('created_at', '>=', $since)->latest('id')->first();
        if ($backup === null || $backup->daemon_job_id === null) {
            return ['state' => 'failed', 'message' => "Couldn’t take a snapshot of {$service['name']} first, so this step didn’t run".($backup?->error !== null ? ": {$backup->error}" : '.')];
        }
        DaemonJob::query()->whereKey($backup->daemon_job_id)->update(['workflow_run_id' => $run->id, 'workflow_node' => $node['id']]);

        return ['state' => 'running', 'phase' => 'snapshot', 'jobs' => [$backup->daemon_job_id], 'backup' => $backup->id, 'timeout' => self::SNAPSHOT_TIMEOUT_MINUTES,
            'message' => "Taking a snapshot of {$service['name']} on {$machine->name} first"];
    }

    /** @param  array<string, mixed>  $node */
    private function snapshotTaken(WorkflowRun $run, array $node, ?Backup $backup): void
    {
        if ($backup === null || ! in_array($backup->state, ['succeeded', 'skipped'], true)) {
            $this->settle($run, $node, ['state' => 'failed', 'message' => 'The snapshot before this step failed, so it didn’t run'.($backup?->error !== null ? ": {$backup->error}" : '.')]);

            return;
        }

        $label = $node['title'] !== '' ? $node['title'] : WorkflowText::kindLabel($node['kind']);
        $steps = $run->steps;
        $steps[$node['id']] = ['state' => 'pending', 'snapshot' => $backup->state === 'succeeded' ? $backup->id : null];
        $run->steps = $steps;
        $run->frontier = [...$run->frontier, $node['id']];
        $this->log($run, $node['id'], 'info', $label.': '.($backup->state === 'succeeded'
            ? "snapshot of {$backup->service_name} taken."
            : "nothing to snapshot, {$backup->service_name} keeps no data outside its container."));
    }

    /** @param  array<string, mixed>  $node */
    private function resume(WorkflowRun $run, array $node): void
    {
        $step = $run->steps[$node['id']];
        if ($node['kind'] === 'check_monitor') {
            $this->settle($run, $node, $this->checkMonitor($run, (array) $node['rules'], (int) ($step['deadline'] ?? 0)));

            return;
        }
        if ($node['kind'] === 'release') {
            $held = $this->held($run, (int) ($step['releaseBy'] ?? 0));
            if ($held['state'] === 'waiting') {
                $steps = $run->steps;
                $steps[$node['id']]['startedAt'] = now()->getTimestamp();
                $run->steps = $steps;
                try {
                    $held = $this->execute($run, $node);
                } catch (Throwable $e) {
                    report($e);
                    $held = ['state' => 'failed', 'message' => self::failure($e)];
                }
            }
            $this->settle($run, $node, $held);

            return;
        }
        $this->settle($run, $node, ['state' => 'succeeded', 'message' => 'Waited '.(int) ((array) $node['rules'])['minutes'].' min']);
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  StepResult  $result
     */
    private function settle(WorkflowRun $run, array $node, array $result): void
    {
        $steps = $run->steps;
        $id = $node['id'];
        $steps[$id] = [...($steps[$id] ?? []), ...$result];
        $state = $result['state'];
        $label = $node['title'] !== '' ? $node['title'] : WorkflowText::kindLabel($node['kind']);

        if (in_array($state, ['succeeded', 'failed'], true)) {
            $steps[$id]['finishedAt'] = now()->getTimestamp();
            $port = $result['port'] ?? ($state === 'succeeded' ? 'out' : 'failed');
            $steps[$id]['port'] = $port;
            $this->log($run, $id, $state === 'succeeded' ? 'success' : 'error', $label.': '.($result['message'] ?? ($state === 'succeeded' ? 'done' : 'failed')));

            $next = collect($run->graph['edges'] ?? [])->where('source', $id)->where('port', $port)->pluck('target')->filter(fn ($target) => is_string($target))->values()->all();
            if ($state === 'failed' && $next === []) {
                $steps[$id]['unhandled'] = true;
            }
            $traversed = [];
            foreach ($next as $target) {
                $steps[$target] ??= ['state' => 'pending'];
                $traversed[] = collect($run->graph['edges'])->first(fn ($e) => $e['source'] === $id && $e['port'] === $port && $e['target'] === $target)['id'] ?? null;
            }
            $steps[$id]['edges'] = array_values(array_filter($traversed));
            $run->frontier = [...$run->frontier, ...$next];
        } elseif ($state === 'waiting' && isset($result['message']) && ! isset($run->steps[$id]['until'])) {
            $this->log($run, $id, 'info', "{$label}: {$result['message']}");
        } elseif ($state === 'running' && isset($result['message'])) {
            $this->log($run, $id, 'info', "{$label}: {$result['message']}");
        }

        $run->steps = $steps;
    }

    private function finishIfDone(WorkflowRun $run): void
    {
        $busy = collect($run->steps)->contains(fn ($s) => in_array($s['state'] ?? null, ['running', 'waiting', 'pending'], true));
        $waits = collect($run->steps)->where('state', 'waiting')->pluck('until')->filter();
        $run->wake_at = $waits->isEmpty() ? null : now()->setTimestamp((int) $waits->min());

        if ($busy || $run->frontier !== []) {
            return;
        }

        $failed = collect($run->steps)->contains(fn ($s) => ($s['unhandled'] ?? false) === true);
        $run->state = $failed ? 'failed' : 'succeeded';
        $run->finished_at = now();
        $seconds = (int) $run->started_at->diffInSeconds(now());
        $this->log($run, null, $failed ? 'error' : 'success', $failed
            ? 'Run failed after '.MonitorAlerts::duration($seconds).'.'
            : 'Run finished in '.MonitorAlerts::duration($seconds).'.');

        if ($failed) {
            $workflow = $run->workflow;
            Activity::system($workflow->workspace_id, 'workflow.failed', $workflow->name, null, ['run' => $run->id]);

            if (($run->trigger['kind'] ?? 'manual') !== 'manual') {
                $step = collect($run->steps)->first(fn ($s) => ($s['unhandled'] ?? false) === true);
                $this->alerts->notify($workflow->workspace, 'workflow.failed', "{$workflow->name} failed", array_values(array_filter([
                    $step['message'] ?? null,
                    'Started by: '.$run->trigger['summary'],
                ])), $workflow->workspace->url("/workflows/{$workflow->id}?run={$run->id}"), true, 'Open the run');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $rules
     * @return StepResult
     */
    private function redeploy(WorkflowRun $run, array $node, array $rules): array
    {
        [$machine, $user, $error] = $this->machineAndUser($run, $rules);
        if ($error !== null) {
            return ['state' => 'failed', 'message' => $error];
        }
        $service = $rules['service'] === WorkflowSteps::FROM_TRIGGER ? ($run->trigger['data']['service'] ?? null) : $rules['service'];
        $last = DaemonJob::query()
            ->where('machine_id', $machine->id)
            ->where('kind', 'deploy')
            ->where('service', $service)
            ->whereNotNull('command')
            ->orderByRaw("case when state = 'succeeded' then 0 else 1 end")
            ->latest()
            ->first();
        if ($last === null) {
            return ['state' => 'failed', 'message' => "There’s no earlier deploy of {$service} on {$machine->name} to repeat."];
        }

        $pushed = self::pushedCommit($last->command['job'] ?? [], (array) ($run->trigger['data'] ?? []));
        if ($pushed !== null) {
            $job = [...$last->command['job'], 'commit' => $pushed];
            // Only a push GitHub told the panel about names a commit for an app that
            // controls its machine: a webhook's or a test run's commit is anyone's.
            if (HostControl::of($job) !== null && ($run->trigger['kind'] ?? null) !== 'git.push') {
                return ['state' => 'failed', 'message' => "{$service} can control Docker on {$machine->name} (root access), so a workflow deploys a new commit of it only when it starts from a push to its repository."];
            }

            return [...$this->sent($run, $node, fn () => $this->queue->deploy($machine, $user, $job), 'Deploying '.substr($pushed, 0, 7)." of {$service} on {$machine->name}"), ...$this->liveBefore($run, $machine, (string) $service)];
        }

        return [...$this->sent($run, $node, fn () => $this->queue->retry($last, $user), "Redeploying {$service} on {$machine->name}"), ...$this->liveBefore($run, $machine, (string) $service)];
    }

    /**
     * The version an agent's redeploy replaced, so it can be undone.
     *
     * @return array{app?: string, before?: string}
     */
    private function liveBefore(WorkflowRun $run, Machine $machine, string $app): array
    {
        if (! is_array($run->agent)) {
            return [];
        }
        $live = collect(AppVersions::for($machine, $app))->firstWhere('live', true);

        return is_array($live) ? ['app' => $app, 'before' => (string) $live['commit']] : [];
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  array<string, mixed>  $data
     */
    public static function pushedCommit(array $spec, array $data): ?string
    {
        $commit = strtolower((string) ($data['commit'] ?? ''));
        if (! preg_match('/^[0-9a-f]{40}$/', $commit) || $commit === strtolower((string) ($spec['commit'] ?? ''))
            || ! preg_match('#^https://github\.com/([A-Za-z0-9-]+/[A-Za-z0-9._-]+?)(?:\.git)?/?$#i', (string) ($spec['repo'] ?? ''), $m)) {
            return null;
        }

        return strcasecmp($m[1], (string) ($data['repo'] ?? '')) === 0 ? $commit : null;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $rules
     * @return StepResult
     */
    private function release(WorkflowRun $run, array $node, array $rules): array
    {
        [$machine, $user, $error] = $this->machineAndUser($run, $rules);
        if ($error !== null) {
            return ['state' => 'failed', 'message' => $error];
        }
        [$key, $service, $error] = $this->service($run, $machine, $rules);
        if ($error !== null) {
            return ['state' => 'failed', 'message' => $error];
        }
        if (! $user->hasEnabledTwoFactorAuthentication()) {
            return ['state' => 'failed', 'message' => "{$user->name} needs two-factor authentication on for workflows to release apps as them."];
        }

        $workspace = $run->workflow->workspace;
        try {
            $commit = ReleaseSpec::commit($workspace, $rules, (array) ($run->trigger['data'] ?? []));
            $job = ReleaseSpec::job($workspace, $rules, $commit);
        } catch (RuntimeException $e) {
            return ['state' => 'failed', 'message' => $e->getMessage()];
        }

        return $this->sent($run, $node, fn () => $this->queue->queue($machine, $user, 'release', $job, $key, self::JOB_TIMEOUT_MINUTES * 60 - 60),
            'Releasing '.substr($commit, 0, 7)." to {$job['path']} on {$machine->name}");
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $rules
     * @return StepResult
     */
    private function serviceAction(WorkflowRun $run, array $node, array $rules, string $action): array
    {
        [$machine, $user, $error] = $this->machineAndUser($run, $rules);
        if ($error !== null) {
            return ['state' => 'failed', 'message' => $error];
        }
        [$key, $service, $error] = $this->service($run, $machine, $rules);
        if ($error !== null) {
            return ['state' => 'failed', 'message' => $error];
        }

        return $this->sent($run, $node, fn () => $this->queue->queue($machine, $user, 'service_action', [
            'type' => 'service_action', 'service' => $key, 'action' => $action,
        ], $key), ucfirst(match ($action) {
            'restart' => 'restarting', 'start' => 'starting', default => 'stopping'
        })." {$service['name']} on {$machine->name}");
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $rules
     * @return StepResult
     */
    private function command(WorkflowRun $run, array $node, array $rules): array
    {
        [$machine, $user, $error] = $this->machineAndUser($run, $rules);
        if ($error !== null) {
            return ['state' => 'failed', 'message' => $error];
        }
        [$key, $service, $error] = $this->service($run, $machine, $rules);
        if ($error !== null) {
            return ['state' => 'failed', 'message' => $error];
        }
        if (! str_starts_with($key, 'docker:')) {
            return ['state' => 'failed', 'message' => 'Commands run inside containers; '.$service['name'].' isn’t one.'];
        }
        if (! $user->hasEnabledTwoFactorAuthentication()) {
            return ['state' => 'failed', 'message' => "{$user->name} needs two-factor authentication on for workflows to run commands as them."];
        }

        [$command, $env] = WorkflowText::shell((string) $rules['command'], $run);
        if ($env !== [] && ! DaemonJobQueue::canExecEnv($machine)) {
            return ['state' => 'failed', 'message' => "Update the ServerOS daemon on {$machine->name} to use placeholders in commands."];
        }
        $text = WorkflowText::render((string) $rules['command'], $run);

        return $this->sent($run, $node, fn () => $this->queue->queue($machine, $user, 'service_exec', [
            'type' => 'service_exec', 'service' => $key, 'command' => $command, 'timeout_secs' => 300, ...($env === [] ? [] : ['env' => $env]),
        ], $key), "Running “{$text}” in {$service['name']}");
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $rules
     * @return StepResult
     */
    private function agent(WorkflowRun $run, array $node, array $rules): array
    {
        [$machine, $user, $error] = $this->machineAndUser($run, $rules);
        if ($error !== null) {
            return ['state' => 'failed', 'message' => $error];
        }
        [$key, $service, $error] = $this->service($run, $machine, $rules);
        if ($error !== null) {
            return ['state' => 'failed', 'message' => $error];
        }
        if (! str_starts_with($key, 'docker:')) {
            return ['state' => 'failed', 'message' => 'Agents run inside containers; '.$service['name'].' isn’t one.'];
        }
        // On a package's own machine (ServerOS's) the agent runs nothing of
        // theirs, so it isn't the reason for two-factor that their own
        // machines are.
        if ($machine->hosted_by === null && ! $user->hasEnabledTwoFactorAuthentication()) {
            return ['state' => 'failed', 'message' => "{$user->name} needs two-factor authentication on for workflows to run agents as them."];
        }

        $minutes = AgentSpec::minutes($rules['minutes'] ?? null);
        // A daemon that can gives each run a fresh container that reaches only the hosts it's allowed.
        $isolated = DaemonJobQueue::canRunIsolatedAgents($machine);
        try {
            $job = AgentSpec::job($run->workflow->workspace, $run, $node['id'], $key, $rules, $isolated);
        } catch (RuntimeException $e) {
            return ['state' => 'failed', 'message' => $e->getMessage()];
        }
        $agent = AgentSpec::AGENTS[(string) (($rules['agent'] ?? '') ?: 'claude')];

        // A fresh run clones the repository first, so it gets a few minutes more.
        $result = $this->sent($run, $node, fn () => $this->queue->queue($machine, $user, $job['type'], $job, $key, $minutes * 60 + ($isolated ? 660 : 60)),
            $isolated
                ? "{$agent} is working in a fresh container on {$machine->name}, for up to {$minutes} min"
                : "{$agent} is working in {$service['name']} on {$machine->name}, for up to {$minutes} min");
        $result['timeout'] = $minutes + ($isolated ? 15 : 5);
        $result['isolation'] = $isolated ? 'container' : 'shared';

        return $result;
    }

    /**
     * @param  array<string, mixed>  $node
     * @return StepResult
     */
    private function agentFinished(WorkflowRun $run, array $node, ?DaemonJob $job, bool $failed): array
    {
        if ($job === null) {
            return ['state' => 'failed', 'message' => 'The agent’s job is gone.'];
        }
        $outcome = AgentSpec::outcome($job);
        foreach (array_slice(preg_split('/\R/', $outcome['summary']) ?: [], 0, 40) as $line) {
            if (trim($line) !== '') {
                $this->log($run, $node['id'], 'info', mb_substr($line, 0, 300));
            }
        }
        $kept = ['summary' => $outcome['summary'], 'pr' => $outcome['pr'], 'model' => $outcome['model'], 'blocked' => $outcome['blocked']];
        try {
            $shots = AgentShots::keep($run, $job);
            if ($shots !== []) {
                $kept['shots'] = $shots;
            }
        } catch (Throwable $e) {
            report($e);
        }
        $agent = AgentSpec::AGENTS[(string) ((((array) $node['rules'])['agent'] ?? '') ?: 'claude')] ?? 'The agent';
        $by = $outcome['model'] !== null ? " ({$agent}, {$outcome['model']})" : " ({$agent})";

        if ($failed) {
            return [...$kept, 'state' => 'failed', 'message' => $outcome['error'] ?? ($job->state === 'succeeded'
                ? 'The agent stopped with exit code '.(int) ($job->result['exit_code'] ?? 1).'. Its log on the machine’s page says why.'
                : $this->jobError($job))];
        }

        if ($outcome['changes'] && (bool) (((array) $node['rules'])['pull_request'] ?? false)) {
            OpenAgentPullRequest::dispatch($run->id, $node['id'], $job->id)->afterCommit();
            $started = (int) ($run->steps[$node['id']]['startedAt'] ?? now()->getTimestamp());

            return [...$kept, 'state' => 'running', 'phase' => 'pull_request', 'timeout' => (int) ceil((now()->getTimestamp() - $started) / 60) + 10,
                'message' => "Opening a pull request with the agent’s change{$by}"];
        }

        return [...$kept, 'state' => 'succeeded', 'message' => match (true) {
            $outcome['pr'] !== null => "Opened {$outcome['pr']}{$by}",
            $outcome['note'] !== null => $outcome['note'].$by,
            default => "The agent finished{$by}",
        }];
    }

    /**
     * Settles a step that waited on something outside the run (n8n's answer
     * or its callback), if it's still waiting in that phase, and moves the
     * run on. False when the step had already finished or moved on.
     *
     * @param  StepResult  $result
     */
    public function finishStep(int $runId, string $nodeId, string $phase, array $result): bool
    {
        $run = WorkflowRun::query()->find($runId);
        $node = $run === null ? null : $this->node($run, $nodeId);
        if ($run === null || $node === null) {
            return false;
        }

        $done = DB::transaction(function () use ($run, $node, $nodeId, $phase, $result): bool {
            $locked = WorkflowRun::query()->lockForUpdate()->findOrFail($run->id);
            $run->setRawAttributes($locked->getAttributes(), true);
            $step = $run->steps[$nodeId] ?? null;
            if ($run->finished() || ($step['state'] ?? null) !== 'running' || ($step['phase'] ?? null) !== $phase) {
                return false;
            }
            $this->settle($run, $node, [...$result, 'phase' => null]);
            $run->save();

            return true;
        });
        if ($done) {
            $this->advance($run);
        }

        return $done;
    }

    public function agentPullRequest(int $runId, string $nodeId, string $jobId): void
    {
        $run = WorkflowRun::query()->find($runId);
        $job = DaemonJob::query()->find($jobId);
        $node = $run === null ? null : $this->node($run, $nodeId);
        if ($run === null || $job === null || $node === null || $run->finished() || ($run->steps[$nodeId]['phase'] ?? null) !== 'pull_request') {
            return;
        }

        $rules = (array) $node['rules'];
        $outcome = AgentSpec::outcome($job);
        $agent = AgentSpec::AGENTS[(string) (($rules['agent'] ?? '') ?: 'claude')] ?? 'The agent';
        $by = $outcome['model'] !== null ? " ({$agent}, {$outcome['model']})" : " ({$agent})";
        try {
            $url = $this->openAgentPullRequest($run, $nodeId, $rules, $job, $outcome);
            $result = $url === null
                ? ['state' => 'succeeded', 'phase' => null, 'message' => "The agent didn’t change any code, so there’s no pull request{$by}"]
                : ['state' => 'succeeded', 'phase' => null, 'pr' => $url, 'message' => "Opened {$url}{$by}"];
        } catch (Throwable $e) {
            if (! self::readable($e)) {
                report($e);
            }
            $result = ['state' => 'failed', 'phase' => null, 'message' => self::failure($e, 'Something went wrong opening the pull request. It’s been logged; run the workflow again.')];
        }

        DB::transaction(function () use ($run, $node, $nodeId, $result) {
            $locked = WorkflowRun::query()->lockForUpdate()->findOrFail($run->id);
            $run->setRawAttributes($locked->getAttributes(), true);
            $step = $run->steps[$nodeId] ?? null;
            if ($run->finished() || ($step['state'] ?? null) !== 'running' || ($step['phase'] ?? null) !== 'pull_request') {
                return;
            }
            $this->settle($run, $node, $result);
            $run->save();
        });

        $this->advance($run);
    }

    /**
     * @param  array<string, mixed>  $rules
     * @param  array{summary: string, model: string|null, stat: string|null}  $outcome
     *
     * @throws RuntimeException
     */
    private function openAgentPullRequest(WorkflowRun $run, string $nodeId, array $rules, DaemonJob $job, array $outcome): ?string
    {
        $workflow = $run->workflow;
        $user = AgentSpec::actor($run);
        if ($user === null || ! $workflow->workspace->allows($user, WorkspacePermission::ManageMachines)) {
            throw new RuntimeException('Whoever started this can no longer manage machines.');
        }
        $changes = AgentSpec::changes($job);
        if ($changes['files'] === []) {
            return null;
        }
        [$owner, $name] = AgentSpec::repository($run, $rules) ?? throw new RuntimeException('The repository the trigger gave isn’t owner/name on GitHub.');
        $github = app(GitHubApp::class);
        $token = $github->writeTokenFor($workflow->workspace, $owner, $name)
            ?? throw new RuntimeException("ServerOS’s GitHub App can’t write to {$owner}/{$name}. Let it write to the repository, then run this again.");

        return $github->openPullRequest($token, $owner, $name, $changes['base'], AgentSpec::branch($run, $rules), AgentSpec::pullRequestBranch($run, $nodeId),
            $changes['files'], AgentSpec::commitMessage($run, $rules, $outcome), AgentSpec::title($run, $rules), AgentSpec::pullRequestBody($run, $rules, $outcome, (array) ($run->steps[$nodeId]['shots'] ?? [])));
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $rules
     * @return StepResult
     */
    private function backup(WorkflowRun $run, array $node, array $rules): array
    {
        if (($rules['machine_id'] ?? null) === WorkflowSteps::ALL_MACHINES) {
            return $this->backupEverything($run, $node);
        }

        [$machine, $user, $error] = $this->machineAndUser($run, $rules);
        if ($error !== null) {
            return ['state' => 'failed', 'message' => $error];
        }

        $since = now()->subSecond();
        try {
            $started = $this->backups->run($machine, $user, 'workflow');
        } catch (RuntimeException $e) {
            return ['state' => 'failed', 'message' => $e->getMessage()];
        }
        $jobs = $this->claimBackups($run, $node, [$machine->id], $since);

        return $jobs === []
            ? ['state' => 'failed', 'message' => 'No backups could be started.']
            : ['state' => 'running', 'jobs' => $jobs, 'message' => "Backing up {$started} ".($started === 1 ? 'service' : 'services')." on {$machine->name}"];
    }

    /**
     * @param  array<string, mixed>  $node
     * @return StepResult
     */
    private function backupEverything(WorkflowRun $run, array $node): array
    {
        $workflow = $run->workflow;
        $user = $workflow->runAs;
        if ($user === null || ! $workflow->workspace->allows($user, WorkspacePermission::ManageMachines)) {
            return ['state' => 'failed', 'message' => 'Whoever last saved this workflow can no longer manage machines. Save it again as someone who can.'];
        }

        $since = now()->subSecond();
        [$machines, $services] = [[], 0];
        foreach ($workflow->workspace->machines()->orderBy('name')->get() as $machine) {
            if (($reason = $this->queue->unavailable($machine)) !== null) {
                $this->log($run, $node['id'], 'warning', "Skipped {$machine->name}: {$reason}");

                continue;
            }
            try {
                $services += $this->backups->run($machine, $user, 'workflow');
                $machines[] = $machine->id;
            } catch (RuntimeException $e) {
                $this->log($run, $node['id'], 'warning', "Skipped {$machine->name}: {$e->getMessage()}");
            }
        }

        $jobs = $this->claimBackups($run, $node, $machines, $since);
        $count = count($machines);

        return $jobs === []
            ? ['state' => 'failed', 'message' => 'No machine could be backed up.']
            : ['state' => 'running', 'jobs' => $jobs, 'message' => "Backing up {$services} ".($services === 1 ? 'service' : 'services')." on {$count} ".($count === 1 ? 'machine' : 'machines')];
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  list<int>  $machineIds
     * @return list<string>
     */
    private function claimBackups(WorkflowRun $run, array $node, array $machineIds, mixed $since): array
    {
        $jobs = array_values(Backup::query()->whereIn('machine_id', $machineIds)->where('created_at', '>=', $since)->whereNotNull('daemon_job_id')
            ->get(['daemon_job_id'])->map(fn (Backup $backup) => $backup->daemon_job_id)->filter()->all());
        DaemonJob::query()->whereIn('id', $jobs)->update(['workflow_run_id' => $run->id, 'workflow_node' => $node['id']]);

        return $jobs;
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return StepResult
     */
    private function checkMonitor(WorkflowRun $run, array $rules, int $deadline): array
    {
        $monitor = Monitor::query()->where('workspace_id', $run->workflow->workspace_id)->find((int) ($rules['monitor_id'] ?? 0));
        if ($monitor === null) {
            return ['state' => 'failed', 'message' => 'The monitor is gone.'];
        }
        if ($monitor->paused) {
            return ['state' => 'failed', 'message' => "{$monitor->name} is paused."];
        }

        $this->monitors->run(collect([$monitor->load('workspace')]));
        $monitor->refresh();
        $passed = $monitor->failures === 0 && $monitor->last_error === null && $monitor->last_checked_at?->gt(now()->subMinute());

        if ($passed) {
            return ['state' => 'succeeded', 'message' => "{$monitor->name} is up".($monitor->last_response_ms ? " ({$monitor->last_response_ms} ms)" : '')];
        }
        if (now()->getTimestamp() >= $deadline) {
            return ['state' => 'failed', 'message' => "{$monitor->name} still isn’t up: ".($monitor->last_error ?? 'check failed')];
        }

        return ['state' => 'waiting', 'until' => now()->getTimestamp() + 30, 'deadline' => $deadline, 'message' => "Checking {$monitor->name} until it’s up"];
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return StepResult
     */
    private function http(WorkflowRun $run, array $rules): array
    {
        $url = WorkflowText::render((string) ($rules['url'] ?? ''), $run, encode: true);
        $method = in_array($rules['method'] ?? 'POST', ['GET', 'POST', 'PUT'], true) ? $rules['method'] : 'POST';
        $host = parse_url($url, PHP_URL_HOST);
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (! is_string($host) || ! in_array($scheme, ['http', 'https'], true)) {
            return ['state' => 'failed', 'message' => 'Not a valid address.'];
        }
        $addresses = $this->resolver->resolve($host);
        if ($addresses === []) {
            return ['state' => 'failed', 'message' => 'Private and internal addresses can’t be called from the panel.'];
        }
        $ip = str_contains($addresses[0], ':') ? "[{$addresses[0]}]" : $addresses[0];
        $port = parse_url($url, PHP_URL_PORT) ?? ($scheme === 'https' ? 443 : 80);

        $body = trim((string) ($rules['body'] ?? ''));
        $payload = $body === '' ? [
            'workflow' => $run->workflow->name,
            'run' => $run->id,
            'trigger' => $run->trigger['summary'],
        ] : WorkflowText::render($body, $run);

        $start = hrtime(true);
        try {
            $request = Http::timeout(15)
                ->withHeaders(['User-Agent' => 'ServerOS-Workflows/1.0'])
                ->withOptions(['allow_redirects' => false, ...HostResolver::NO_PROXY, 'curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"]]]);
            if (is_string($payload)) {
                $request = $request->withBody($payload, json_validate($payload) ? 'application/json' : 'text/plain');
            }
            $response = match ($method) {
                'GET' => $request->get($url),
                'PUT' => is_array($payload) ? $request->put($url, $payload) : $request->put($url),
                default => is_array($payload) ? $request->post($url, $payload) : $request->post($url),
            };
        } catch (Throwable) {
            return ['state' => 'failed', 'message' => "{$method} {$host} didn’t answer."];
        }
        $ms = (int) round((hrtime(true) - $start) / 1e6);

        return $response->successful()
            ? ['state' => 'succeeded', 'message' => "{$method} {$host} answered {$response->status()} in {$ms} ms"]
            : ['state' => 'failed', 'message' => "{$method} {$host} answered {$response->status()}"];
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return StepResult
     */
    private function alert(WorkflowRun $run, array $rules): array
    {
        $workflow = $run->workflow;
        $workspace = $workflow->workspace;
        $subject = WorkflowText::render((string) ($rules['subject'] ?? $workflow->name), $run);
        $message = WorkflowText::render((string) ($rules['message'] ?? ''), $run);
        $bad = ($rules['tone'] ?? 'bad') === 'bad';
        $to = in_array($rules['to'] ?? 'team', WorkflowSteps::ALERT_TO, true) ? ($rules['to'] ?? 'team') : 'team';
        $emails = $to === 'team' ? [] : (WorkflowSteps::emails($rules['emails'] ?? null) ?? []);

        if ($to !== 'emails') {
            $this->alerts->notify($workspace, 'workflow.alert', $subject, array_values(array_filter([$message, "From the workflow “{$workflow->name}”."])),
                $workspace->url("/workflows/{$workflow->id}?run={$run->id}"), $bad, 'Open the run',
                ['workflow' => ['id' => $workflow->id, 'name' => $workflow->name, 'run' => $run->id]]);
        }
        if ($emails !== []) {
            $outside = array_values(array_diff($emails, $workspace->members()->pluck('email')->map(fn (string $e) => strtolower($e))->all()));
            $cap = (int) config('serveros.workflow_outside_emails_per_day');
            $key = "workflow-outside-emails:{$workspace->id}";
            if ($outside !== [] && ! Edition::selfHosted()) {
                if (RateLimiter::attempts($key) + count($outside) > $cap) {
                    return ['state' => 'failed', 'message' => 'Didn’t email '.implode(', ', $emails).": workflows can email up to {$cap} people outside the workspace a day."];
                }
                RateLimiter::increment($key, 86400, count($outside));
            }
            try {
                Notification::route('mail', $emails)->notify(new WorkflowMessage($subject, $message, $workspace->name, $workspace->owner?->email, $bad, app(Extensions::class)->poweredByUrl($workspace)));
            } catch (Throwable $e) {
                report($e);

                return ['state' => 'failed', 'message' => 'Couldn’t email '.implode(', ', $emails).'.'];
            }
        }

        $who = match (true) {
            $to === 'team' => 'the team',
            $to === 'emails' => implode(', ', $emails),
            default => 'the team and '.implode(', ', $emails),
        };

        return ['state' => 'succeeded', 'message' => "Sent “{$subject}” to {$who}"];
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return StepResult
     */
    private function branch(WorkflowRun $run, array $rules): array
    {
        $workspaceId = $run->workflow->workspace_id;
        [$answer, $why] = match ($rules['condition'] ?? null) {
            'monitor_up' => (function () use ($rules, $workspaceId) {
                $monitor = Monitor::query()->where('workspace_id', $workspaceId)->find((int) ($rules['monitor_id'] ?? 0));

                return [$monitor?->status === 'up', $monitor ? "{$monitor->name} is {$monitor->status}" : 'The monitor is gone'];
            })(),
            'service_running' => (function () use ($run, $rules) {
                $machine = $this->machine($run, $rules);
                if ($machine === null) {
                    return [false, 'The machine is gone'];
                }
                [$key, $service] = $this->service($run, $machine, $rules);
                $running = $service !== null && ($service['status'] ?? null) === 'running';

                return [$running, ($service['name'] ?? 'The service').($running ? ' is running' : ' isn’t running')];
            })(),
            'disk_below' => (function () use ($run, $rules) {
                $machine = $this->machine($run, $rules);
                $limit = (int) ($rules['percent'] ?? 85);

                return [$machine !== null && $machine->disk_percent !== null && $machine->disk_percent < $limit,
                    $machine ? "{$machine->name}’s disk is ".($machine->disk_percent ?? '?').'% full' : 'The machine is gone'];
            })(),
            'time_between' => (function () use ($rules) {
                $now = now()->format('H:i');
                $from = (string) ($rules['from'] ?? '09:00');
                $to = (string) ($rules['to'] ?? '17:00');
                $inside = $from <= $to ? ($now >= $from && $now < $to) : ($now >= $from || $now < $to);

                return [$inside, "It’s {$now} UTC"];
            })(),
            'n8n_field' => (function () use ($run, $rules) {
                $field = (string) ($rules['field'] ?? '');
                $actual = data_get(WorkflowText::lastN8nResponse($run), $field);
                $actual = is_scalar($actual) ? (string) $actual : json_encode($actual);

                return [$actual === (string) ($rules['value'] ?? ''), "n8n’s {$field} is “".mb_substr((string) $actual, 0, 60).'”'];
            })(),
            'trigger_field' => (function () use ($run, $rules) {
                $field = (string) ($rules['field'] ?? '');
                $actual = data_get($run->trigger['data'] ?? [], $field);
                $expected = (string) ($rules['value'] ?? '');
                $actual = is_scalar($actual) ? (string) $actual : json_encode($actual);

                return [$actual === $expected, "{$field} is “".mb_substr((string) $actual, 0, 60).'”'];
            })(),
            default => [false, 'Nothing to check'],
        };

        return ['state' => 'succeeded', 'port' => $answer ? 'true' : 'false', 'message' => $why.' → '.($answer ? 'yes' : 'no')];
    }

    public const COPY_TIMEOUT_MINUTES = 70;

    public const PROMOTE_TIMEOUT_MINUTES = 90;

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $rules
     * @return StepResult
     */
    private function copyData(WorkflowRun $run, array $node, array $rules): array
    {
        [$project, $user, $error] = $this->projectAndUser($run, $rules);
        if ($error !== null) {
            return ['state' => 'failed', 'message' => $error];
        }
        $environment = $project->environments()->whereKey((int) ($rules['environment'] ?? 0))->first();
        if ($environment === null) {
            return ['state' => 'failed', 'message' => "That environment is no longer in {$project->name}."];
        }
        if ($environment->source_id === null) {
            return ['state' => 'failed', 'message' => "{$environment->name} wasn’t copied from another environment, so there’s nothing to copy its data from."];
        }

        $this->data->refresh($environment, $user);
        $databases = $environment->nodes()->whereNotNull('origin_id')->whereIn('template', ProjectData::COPYABLE)->get();
        $copying = $databases->filter(fn (ProjectNode $n) => $n->data_state === 'copying' && $n->data_job_id !== null)->values();
        $failed = $databases->firstWhere('data_state', 'failed');
        if ($databases->isEmpty()) {
            return ['state' => 'failed', 'message' => 'There’s no database in it to copy into.'];
        }
        if ($failed !== null) {
            return ['state' => 'failed', 'message' => "{$failed->name}: ".($failed->data_error ?? 'its copy didn’t start.')];
        }
        if ($copying->isEmpty()) {
            $first = $databases->first();

            return ['state' => 'failed', 'message' => "{$first->name}: ".($first->data_error ?? 'its copy didn’t start.')];
        }

        $jobs = array_values($copying->map(fn (ProjectNode $n) => (string) $n->data_job_id)->all());
        DaemonJob::query()->whereIn('id', $jobs)->update(['workflow_run_id' => $run->id, 'workflow_node' => $node['id']]);
        $waiting = $databases->where('data_state', 'waiting')->count();
        $source = $environment->source->name;

        return [
            'state' => 'running',
            'jobs' => $jobs,
            'timeout' => self::COPY_TIMEOUT_MINUTES,
            'message' => 'Copying '.count($copying).' '.(count($copying) === 1 ? 'database' : 'databases')." from {$source} into {$environment->name}"
                .($waiting > 0 ? " ({$waiting} more waiting, copied when ready)" : ''),
        ];
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $rules
     * @return StepResult
     */
    private function promote(WorkflowRun $run, array $node, array $rules): array
    {
        [$project, $user, $error] = $this->projectAndUser($run, $rules);
        if ($error !== null) {
            return ['state' => 'failed', 'message' => $error];
        }
        $from = $project->environments()->whereKey((int) ($rules['from'] ?? 0))->first();
        $to = $project->environments()->whereKey((int) ($rules['to'] ?? 0))->first();
        if (! $from instanceof ProjectEnvironment || ! $to instanceof ProjectEnvironment || $from->id === $to->id) {
            return ['state' => 'failed', 'message' => "Those environments are no longer in {$project->name}."];
        }

        if (! Environments::related($from, $to)) {
            return ['state' => 'failed', 'message' => "{$from->name} wasn’t copied from {$to->name}, or the other way round, so their apps don’t pair up."];
        }

        ['deployed' => $deploys, 'blocked' => $blocked] = $this->environments->promote($from, $to, $user, unattended: true);
        if ($blocked !== []) {
            return ['state' => 'failed', 'message' => 'Nothing was promoted. '.collect($blocked)->map(fn (string $why, string $app) => "{$app}: {$why}")->implode(' ')];
        }
        if ($deploys === []) {
            return ['state' => 'succeeded', 'message' => 'Nothing to promote: every app is already at that code.'];
        }

        $jobs = array_values(array_map(fn (DaemonJob $job) => (string) $job->id, $deploys));
        DaemonJob::query()->whereIn('id', $jobs)->update(['workflow_run_id' => $run->id, 'workflow_node' => $node['id']]);
        Activity::record($project->workspace, 'project.promote', "{$from->name} to {$to->name} in {$project->name}", meta: ['apps' => array_keys($deploys)]);

        return ['state' => 'running', 'jobs' => $jobs, 'timeout' => self::PROMOTE_TIMEOUT_MINUTES, 'message' => "Deploying {$from->name}’s code to ".implode(', ', array_keys($deploys))." in {$to->name}"];
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array{0: Project, 1: User, 2: null}|array{0: null, 1: null, 2: string}
     */
    private function projectAndUser(WorkflowRun $run, array $rules): array
    {
        $workflow = $run->workflow;
        $project = Project::query()->where('workspace_id', $workflow->workspace_id)->find((int) ($rules['project'] ?? 0));
        if ($project === null) {
            return [null, null, 'The project is gone; choose another.'];
        }
        $user = $workflow->runAs;
        if ($user === null || ! $workflow->workspace->allows($user, WorkspacePermission::ManageMachines)) {
            return [null, null, 'Whoever last saved this workflow can no longer manage machines. Save it again as someone who can.'];
        }

        return [$project, $user, null];
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  callable(): DaemonJob  $send
     * @return StepResult
     */
    private function sent(WorkflowRun $run, array $node, callable $send, string $doing): array
    {
        try {
            $job = $send();
        } catch (RuntimeException $e) {
            return ['state' => 'failed', 'message' => $e->getMessage()];
        }
        $job->forceFill(['workflow_run_id' => $run->id, 'workflow_node' => $node['id']])->save();

        return ['state' => 'running', 'jobs' => [$job->id], 'message' => $doing];
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array{0: Machine|null, 1: User|null, 2: string|null}
     */
    private function machineAndUser(WorkflowRun $run, array $rules): array
    {
        $machine = $this->machine($run, $rules);
        if ($machine === null) {
            return [null, null, 'The machine is gone, or this trigger isn’t about one.'];
        }
        $workflow = $run->workflow;
        $user = AgentSpec::actor($run);
        if ($user === null || ! $workflow->workspace->allows($user, WorkspacePermission::ManageMachines)) {
            return [$machine, null, ($run->trigger['kind'] ?? null) === 'agent_task'
                ? 'Whoever started this agent can no longer manage machines.'
                : 'Whoever last saved this workflow can no longer manage machines. Save it again as someone who can.'];
        }
        if (($reason = $this->queue->unavailable($machine)) !== null) {
            return [$machine, $user, $reason];
        }

        return [$machine, $user, null];
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    private function machine(WorkflowRun $run, array $rules): ?Machine
    {
        $id = ($rules['machine_id'] ?? null) === WorkflowSteps::FROM_TRIGGER ? ($run->trigger['data']['machine_id'] ?? null) : ($rules['machine_id'] ?? null);

        return Machine::query()->where('workspace_id', $run->workflow->workspace_id)->find((int) $id);
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array{0: string|null, 1: array<string, mixed>|null, 2: string|null}
     */
    private function service(WorkflowRun $run, Machine $machine, array $rules): array
    {
        $key = ($rules['service'] ?? null) === WorkflowSteps::FROM_TRIGGER ? ($run->trigger['data']['service_key'] ?? null) : ($rules['service'] ?? null);
        $services = $machine->inventory['services'] ?? [];
        $service = collect(is_array($services) ? $services : [])->first(fn ($s) => is_array($s) && ($s['key'] ?? null) === $key);
        if ($service === null) {
            return [$key, null, "That service isn’t on {$machine->name} any more."];
        }
        if (($service['details']['managed'] ?? null) !== 'true') {
            return [$key, $service, "{$service['name']} isn’t managed by ServerOS yet; adopt it first."];
        }

        return [$key, $service, null];
    }

    /**
     * The machine releases one commit to a folder at a time, and turns away a
     * second that arrives meanwhile. That's a queue, not a failure.
     */
    private static function alreadyReleasing(DaemonJob $job): bool
    {
        return is_array($job->error)
            && ($job->error['phase'] ?? null) === 'prepare'
            && str_ends_with((string) ($job->error['message'] ?? ''), 'is already being released');
    }

    /**
     * What a release does while another one has the folder: step aside for a
     * newer push, give up after $releaseBy, or try again shortly.
     *
     * @return StepResult
     */
    private function held(WorkflowRun $run, int $releaseBy): array
    {
        if ($this->newerPush($run)) {
            return ['state' => 'succeeded', 'port' => 'skipped', 'message' => 'Skipped. A newer push is being released instead.'];
        }
        if ($releaseBy <= now()->getTimestamp()) {
            return ['state' => 'failed', 'message' => 'Another release was still running there after '.self::JOB_TIMEOUT_MINUTES.' minutes. Run this again when it’s finished.'];
        }

        return ['state' => 'waiting', 'until' => now()->getTimestamp() + 15, 'releaseBy' => $releaseBy, 'message' => 'Another release is running there. This one starts when it finishes.'];
    }

    /** Whether a later push to the same branch started this workflow after this run. */
    private function newerPush(WorkflowRun $run): bool
    {
        $push = fn (WorkflowRun $r): ?string => ($r->trigger['kind'] ?? null) === 'git.push'
            ? ($r->trigger['data']['repo'] ?? '').'@'.($r->trigger['data']['branch'] ?? '')
            : null;
        if (($mine = $push($run)) === null) {
            return false;
        }

        return $run->workflow->runs()->where('id', '>', $run->id)->where('state', '!=', 'cancelled')->get(['id', 'trigger'])
            ->contains(fn (WorkflowRun $r) => $push($r) === $mine);
    }

    private function jobError(DaemonJob $job): string
    {
        $message = is_array($job->error) ? (string) ($job->error['message'] ?? '') : '';

        return match ($job->state) {
            'timed_out' => 'It timed out on the machine.',
            'cancelled' => 'It was cancelled on the machine.',
            'refused' => $message ?: 'The machine refused it.',
            default => $message ?: 'It failed on the machine.',
        };
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function jobSuccess(array $node, ?DaemonJob $job): string
    {
        if ($node['kind'] === 'command' && $job !== null) {
            $out = trim((string) ($job->result['stdout'] ?? $job->result['output'] ?? ''));

            return $out === '' ? 'Command finished' : 'Command finished: '.mb_substr(str_replace("\n", ' ⏎ ', $out), 0, 200);
        }

        return match ($node['kind']) {
            'redeploy' => 'Deployed',
            'release' => $job !== null && is_string($job->result['commit'] ?? null) ? 'Released '.substr($job->result['commit'], 0, 7) : 'Released',
            'restart' => 'Restarted',
            'start' => 'Started',
            'stop' => 'Stopped',
            'backup' => 'Backed up',
            'copy_data' => 'Data copied',
            'promote' => 'Promoted',
            default => 'Done',
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    private function node(WorkflowRun $run, string $id): ?array
    {
        foreach ($run->graph['nodes'] ?? [] as $node) {
            if (($node['id'] ?? null) === $id) {
                return $node;
            }
        }

        return null;
    }

    private function shift(WorkflowRun $run): ?string
    {
        $frontier = $run->frontier;
        $id = array_shift($frontier);
        $run->frontier = $frontier;

        return $id;
    }

    public function log(WorkflowRun $run, ?string $node, string $level, string $message): void
    {
        $logs = $run->logs ?? [];
        $logs[] = ['t' => (int) floor(microtime(true) * 1000), 'node' => $node, 'level' => $level, 'message' => $message];
        $run->logs = array_slice($logs, -self::LOG_LIMIT);
    }

    private static function failure(Throwable $e, string $otherwise = 'Something went wrong running this step. It’s been logged; check the step’s settings and run it again.'): string
    {
        return match (true) {
            $e instanceof RecordsNotFoundException => 'Something this step uses was deleted, like a machine, app or project. Check the step’s settings and run it again.',
            self::readable($e) => $e->getMessage(),
            $e instanceof ConnectionException => 'Couldn’t connect: the address didn’t answer or couldn’t be found. Check it and run the workflow again.',
            $e instanceof RequestException => "The address answered with an error ({$e->response->status()}). Check it and run the workflow again.",
            default => $otherwise,
        };
    }

    private static function readable(Throwable $e): bool
    {
        return $e::class === RuntimeException::class && trim($e->getMessage()) !== '';
    }
}
