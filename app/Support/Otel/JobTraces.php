<?php

namespace App\Support\Otel;

use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\OtelDestination;
use App\Models\WorkflowRun;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

/**
 * Deploys, roll backs, backups and workflow runs as traces: one for each,
 * with a span for every step, so a slow build shows next to the slow request
 * it caused. Never the job's log, command or settings: those can hold
 * secrets.
 *
 * @phpstan-import-type SpanInput from Otlp
 */
final class JobTraces
{
    private const array KINDS = [
        'deploy' => 'deploy', 'release' => 'deploy', 'rollback' => 'rollback',
        'backup_to' => 'backup', 'restore' => 'restore', 'image_update' => 'image update',
    ];

    private const int MOST = 200;

    /**
     * What finished in ($after, $until], and how far that got: after a long
     * outage at the other end there's more than one send takes.
     *
     * @param  Collection<int, Machine>  $machines
     * @return array{spans: list<array<string, mixed>>, count: int, until: CarbonImmutable}
     */
    public static function between(OtelDestination $destination, Collection $machines, CarbonImmutable $after, CarbonImmutable $until): array
    {
        $spans = [];
        $count = 0;
        $reached = $until;
        $jobs = DaemonJob::query()->select(['id', 'machine_id', 'kind', 'service', 'state', 'command', 'error', 'phases', 'trigger', 'created_at', 'finished_at'])
            ->whereIn('machine_id', $machines->modelKeys())->whereIn('kind', array_keys(self::KINDS))
            ->where('created_at', '>', $after->subDay())->where('finished_at', '>', $after)->where('finished_at', '<=', $until)
            ->whereIn('state', ['succeeded', 'failed', 'timed_out', 'cancelled'])
            ->orderBy('finished_at')->limit(self::MOST)->get();
        if ($jobs->count() === self::MOST) {
            $reached = self::upTo($jobs->last()?->finished_at, $after, $reached);
        }
        foreach ($jobs as $job) {
            $machine = $machines->firstWhere('id', $job->machine_id);
            if ($machine instanceof Machine) {
                array_push($spans, ...self::job($job, $machine));
                $count++;
            }
        }

        if ($destination->coversEverything()) {
            $runs = WorkflowRun::query()->with('workflow')->whereHas('workflow', fn ($q) => $q->where('workspace_id', $destination->workspace_id))
                ->where('started_at', '>', $after->subDay())->where('finished_at', '>', $after)->where('finished_at', '<=', $until)
                ->orderBy('finished_at')->limit(self::MOST)->get();
            if ($runs->count() === self::MOST) {
                $reached = self::upTo($runs->last()?->finished_at, $after, $reached);
            }
            foreach ($runs as $run) {
                array_push($spans, ...self::run($run));
                $count++;
            }
        }

        return ['spans' => $spans, 'count' => $count, 'until' => $reached];
    }

    // A second back, since others may have finished in the same one. Sent twice, a trace has the same ids and is the same trace.
    private static function upTo(?CarbonInterface $last, CarbonImmutable $after, CarbonImmutable $until): CarbonImmutable
    {
        $last = $last === null ? $until : CarbonImmutable::instance($last);
        $back = $last->subSecond();

        return ($back->gt($after) ? $back : $last)->min($until);
    }

    /**
     * @param  list<array<string, mixed>>  $spans
     * @return array<string, mixed>
     */
    public static function payload(Workspace $workspace, array $spans): array
    {
        return ['resourceSpans' => [[
            'resource' => ['attributes' => Otlp::attributes(self::resource($workspace))],
            'scopeSpans' => [['scope' => ['name' => 'serveros.jobs', 'version' => '1'], 'spans' => $spans]],
        ]]];
    }

    /** @return array<string, string> */
    public static function resource(Workspace $workspace): array
    {
        return [
            'service.name' => 'serveros',
            'service.namespace' => $workspace->slug,
            'service.instance.id' => (string) parse_url((string) config('app.url'), PHP_URL_HOST),
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function job(DaemonJob $job, Machine $machine): array
    {
        $trace = str_replace('-', '', $job->id);
        $root = Otlp::id($job->id);
        $start = (int) $job->created_at?->valueOf();
        $end = max($start, (int) $job->finished_at?->valueOf());
        $spec = (array) ($job->command['job'] ?? []);
        $commit = is_string($spec['commit'] ?? null) ? $spec['commit'] : null;
        $what = self::KINDS[$job->kind] ?? $job->kind;
        $failed = in_array($job->state, ['failed', 'timed_out'], true);
        $shared = array_filter([
            'host.name' => $machine->name,
            'serveros.machine.id' => (string) $machine->id,
            'serveros.app' => $job->service,
        ], fn ($value) => $value !== null);

        $spans = [Otlp::span([
            'trace' => $trace, 'id' => $root, 'name' => trim($what.' '.$job->service), 'start' => $start, 'end' => $end,
            'attributes' => [
                ...$shared,
                'deployment.id' => $what === 'deploy' || $what === 'rollback' ? $job->id : null,
                'deployment.status' => $what === 'deploy' || $what === 'rollback' ? $job->state : null,
                'deployment.environment.name' => $machine->environment->value,
                'vcs.ref.head.revision' => $commit,
                'vcs.repository.url.full' => self::repository($spec['repo'] ?? null),
                'serveros.job.id' => $job->id,
                'serveros.job.state' => $job->state,
                'serveros.job.trigger' => $job->trigger,
            ],
            'failed' => $failed,
            'error' => $failed ? self::reason($job) : null,
        ])];

        // Work after the last step (saving its result) belongs to that step.
        $steps = $job->phases ?? [];
        foreach ($steps as $i => [$phase, $at]) {
            $last = ! isset($steps[$i + 1]);
            $from = max($start, min($end, (int) $at));
            $spans[] = Otlp::span([
                'trace' => $trace, 'id' => Otlp::id($job->id.':'.$i), 'parent' => $root, 'name' => (string) $phase,
                'start' => $from, 'end' => $last ? $end : max($from, min($end, (int) $steps[$i + 1][1])),
                'attributes' => $shared,
                'failed' => $failed && $last,
            ]);
        }

        return $spans;
    }

    /** @return list<array<string, mixed>> */
    public static function run(WorkflowRun $run): array
    {
        $trace = Otlp::id('workflow-run:'.$run->id, 32);
        $root = Otlp::id('workflow-run:'.$run->id);
        $start = (int) $run->started_at->valueOf();
        $end = max($start, (int) $run->finished_at?->valueOf());
        $spans = [Otlp::span([
            'trace' => $trace, 'id' => $root, 'name' => 'workflow '.$run->workflow->name, 'start' => $start, 'end' => $end,
            'attributes' => ['serveros.workflow.id' => (string) $run->workflow_id, 'serveros.workflow.run.id' => (string) $run->id, 'serveros.workflow.trigger' => (string) ($run->trigger['kind'] ?? '')],
            'failed' => $run->state === 'failed',
        ])];
        $names = collect($run->graph['nodes'] ?? [])->keyBy('id');
        foreach ($run->steps as $id => $step) {
            $from = self::when($step['startedAt'] ?? null);
            $to = self::when($step['finishedAt'] ?? null);
            if ($from === null || $to === null) {
                continue;
            }
            $node = $names->get($id);
            $spans[] = Otlp::span([
                'trace' => $trace, 'id' => Otlp::id('workflow-run:'.$run->id.':'.$id), 'parent' => $root,
                'name' => (string) (filled($node['title'] ?? null) ? $node['title'] : ($node['kind'] ?? $id)), 'start' => max($start, $from), 'end' => min($end, max($from, $to)),
                'attributes' => ['serveros.workflow.step' => (string) $id, 'serveros.workflow.step.type' => (string) ($node['kind'] ?? '')],
                'failed' => ($step['state'] ?? null) === 'failed',
            ]);
        }

        return $spans;
    }

    private static function reason(DaemonJob $job): string
    {
        $phase = is_string($job->error['phase'] ?? null) ? $job->error['phase'] : null;

        return $job->state === 'timed_out' ? 'Ran out of time' : ($phase === null ? 'Failed' : "Failed at {$phase}");
    }

    /** The repository without a sign-in someone put in its address. */
    private static function repository(mixed $repo): ?string
    {
        return is_string($repo) && $repo !== '' ? (string) preg_replace('#^(https?://)[^/@]*@#i', '$1', $repo) : null;
    }

    private static function when(mixed $value): ?int
    {
        return match (true) {
            is_int($value) => $value < 10_000_000_000 ? $value * 1000 : $value,
            is_string($value) && $value !== '' => (int) CarbonImmutable::parse($value)->valueOf(),
            default => null,
        };
    }
}
