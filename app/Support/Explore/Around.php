<?php

namespace App\Support\Explore;

use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\LogEntry;
use App\Models\OtelTrace;
use App\Support\Activity\ActivityLine;
use App\Support\Logs\LogStore;
use Closure;
use Throwable;

/**
 * What else went on around the time a chart moved: deploys and changes just
 * before it, the other readings of the same app and machines, new errors in
 * the logs, and traces to look at. None of it proves anything by itself, so
 * it's only ever said to be what happened then.
 *
 * @phpstan-type Beside array{kind: string, title: string, name: string, text: string, unit: string, now: float|null, usual: float|null, up: bool, moved: bool}
 */
final class Around
{
    /** How long before it moved something can have happened and still be told about. */
    private const int BEFORE = 45 * 60;

    private const int EVENTS = 5;

    /** Error lines read to see what they say, and how much of the stretch they're read from. */
    private const int LINES = 400;

    private const int LINES_FROM = 3600;

    /** What on its own can change how apps and machines behave. */
    private const array CHANGES = ['service.', 'machine.', 'app.', 'console.', 'file.', 'backup.', 'import.', 'updates.', 'monitor.down', 'project.environment', 'project.promote', 'serverless.live', 'serverless.rollback', 'domain.', 'cloud.', 'workflow.run', 'agent.merge'];

    /** Jobs say these better, and the rest changes nothing that's running. */
    private const array QUIET = ['service.deploy', 'service.deploy_done', 'service.deploy_failed', 'service.rollback', 'service.hide', 'service.unhide', 'service.rename', 'service.logs_delete', 'service.logs_mute', 'service.logs_unmute',
        'service.adopt', 'service.up', 'machine.connect', 'machine.rename', 'machine.metadata', 'machine.environment', 'machine.readme_write', 'machine.protect_services', 'machine.policy', 'machine.online', 'machine.log_skip', 'machine.log_ip_masking',
        'machine.cves_fixed', 'app.deploy_key', 'app.hook', 'app.push_skipped', 'backups.schedule'];

    /** @param  Closure(): bool  $time  whether there's time for more */
    public function __construct(private readonly Explore $explore, private readonly Closure $time) {}

    /**
     * What was deployed, restarted or changed shortly before, nearest first,
     * with what's about the same app or machine before the rest.
     *
     * @param  list<string>  $others  apps found to be doing something else than usual then
     * @return list<array{at: int, text: string, app: string|null, machine: string|null, same: bool, deploy: bool}>
     */
    public function events(Query $query, Window $then, array $others = []): array
    {
        [$app, $machine] = [$query->is('app'), $query->is('machine')];
        [$from, $to] = [$then->from - self::BEFORE, $then->from + max($then->step, 300)];
        $scope = $this->explore->scope;
        $time = fn (int $at) => now()->setTimestamp($at);
        $found = [];

        $jobs = DaemonJob::query()->whereIntegerInRaw('machine_id', $scope->machineIds())->whereIn('kind', ['deploy', 'rollback'])->whereIn('state', ['succeeded', 'failed'])
            ->where('created_at', '>=', $time($from - 7200))->where('created_at', '<', $time($to))->whereBetween('finished_at', [$time($from), $time($to)])
            ->with('user:id,name')->orderByDesc('finished_at')->limit(50)->get(['id', 'machine_id', 'user_id', 'service', 'kind', 'state', 'command', 'finished_at']);
        foreach ($jobs as $job) {
            $commit = $job->command['job']['commit'] ?? null;
            $name = (string) $job->service;
            $found[] = [
                'at' => (int) $job->finished_at?->getTimestamp(), 'app' => $name, 'machine' => $scope->machine($job->machine_id)['name'] ?? null, 'deploy' => true,
                'text' => match (true) {
                    $job->state === 'failed' => WhyText::say('A deploy of :app failed', ['app' => $name]),
                    $job->kind === 'rollback' => $job->user === null ? WhyText::say(':app was rolled back', ['app' => $name]) : WhyText::say(':person rolled back :app', ['person' => $job->user->name, 'app' => $name]),
                    default => $job->user === null ? WhyText::say(':app was deployed', ['app' => $name]) : WhyText::say(':person deployed :app', ['person' => $job->user->name, 'app' => $name]),
                }.(is_string($commit) && $commit !== '' ? ' ('.substr($commit, 0, 7).')' : ''),
            ];
        }

        $did = Activity::query()->where('workspace_id', $scope->workspace->id)->where('created_at', '>=', $time($from))->where('created_at', '<', $time($to))
            ->whereNotIn('action', self::QUIET)
            ->where(function ($q): void {
                foreach (self::CHANGES as $start) {
                    $q->orWhereRaw('substr(action, 1, ?) = ?', [strlen($start), $start]);
                }
            })->orderByDesc('id')->limit(50)->get();
        foreach ($did as $one) {
            $line = ActivityLine::describe($one, false);
            $subject = $line['subject'] ?? $one->machine_name;
            $found[] = [
                'at' => (int) $one->created_at->getTimestamp(), 'app' => str_starts_with($one->action, 'machine.') ? null : $one->subject, 'machine' => $one->machine_name, 'deploy' => false,
                'text' => implode(' ', array_filter($line['leads'] ? [$subject, $line['verb'], $line['after']] : [$one->actor_name ?? 'ServerOS', $line['verb'], $subject, $line['after']])),
            ];
        }

        foreach ($found as $i => $one) {
            $found[$i]['same'] = ($app !== null ? $one['app'] === $app : ($machine !== null && $one['machine'] === $machine)) || in_array($one['app'], $others, true);
        }
        $near = fn (array $one) => abs($then->from - $one['at']);
        usort($found, fn (array $a, array $b) => [$b['same'], $near($a)] <=> [$a['same'], $near($b)]);
        $seen = [];

        return array_slice(array_filter($found, function (array $one) use (&$seen): bool {
            // An app on three machines is deployed on each, and that's one thing.
            $new = ! isset($seen[$one['text']]);
            $seen[$one['text']] = true;

            return $new;
        }), 0, self::EVENTS);
    }

    /**
     * The other readings that could have to do with it, the ones that moved too first.
     *
     * @return list<Beside>
     */
    public function related(Query $query, Window $then, Window $base): array
    {
        [$app, $machine] = [$query->is('app'), $query->is('machine')];
        $of = fn (?string $name) => $name === null ? [] : [['field' => 'app', 'op' => '==', 'value' => $name]];
        $on = fn (?string $name) => $name === null ? [] : [['field' => 'machine', 'op' => '==', 'value' => $name]];
        $figure = $query->show[0];
        $counting = in_array($figure, ['count()', 'rate()'], true);
        $asked = $query->is('request');
        $many = count($this->explore->scope->machineIds()) > 1;

        $traffic = fn (Window $base) => $this->one('traffic', ($asked ?? $app) === null ? WhyText::say('Requests a minute') : WhyText::say('Requests a minute to :name', ['name' => $asked ?? $app]), 'requests', 'rate()',
            [...$of($app), ...($asked === null ? [] : [['field' => 'request', 'op' => '==', 'value' => $asked]])], $then, $base);
        $calls = fn (Window $base) => $this->call([...$of($app), ...$on($machine)], $then, $base);
        $cpu = fn () => $machine === null && $many ? $this->most('cpu', 'CPU on :name', 'machines', 'avg(cpu)', 'machine', $this->where($query, $then), $then, $base) : $this->one('cpu', $machine === null ? WhyText::say('CPU') : WhyText::say('CPU on :name', ['name' => $machine]), 'machines', 'avg(cpu)', $on($machine), $then, $base);
        $memory = fn () => $machine === null && $many ? $this->most('memory', 'Memory on :name', 'machines', 'avg(memory)', 'machine', $this->where($query, $then), $then, $base) : $this->one('memory', $machine === null ? WhyText::say('Memory') : WhyText::say('Memory on :name', ['name' => $machine]), 'machines', 'avg(memory)', $on($machine), $then, $base);
        $errors = fn (Window $base) => $this->one('log_errors', $app === null ? WhyText::say('Error lines in the logs') : WhyText::say('Error lines from :app', ['app' => $app]), 'logs', 'errors()', [...$of($app), ...$on($machine)], $then, $base);
        $failed = fn (Window $base) => $this->one('failed', $app === null ? WhyText::say('Failed requests') : WhyText::say('Failed requests to :app', ['app' => $app]), 'requests', 'errors()', $of($app), $then, $base);
        $users = fn (string $what, string $title) => fn (Window $base) => $this->most('app_'.$what, $title, 'apps', "all({$what})", 'app', $on($machine), $then, $base);
        $busy = fn (Window $base) => $this->most('traffic', 'Requests a minute to :name', 'requests', 'rate()', 'app', $on($machine), $then, $base);

        $looks = match ($query->source) {
            'requests', 'traces' => [...($counting ? [] : [$calls, $traffic]), $cpu, $memory, $errors, ...($counting ? [$failed] : [])],
            'calls' => [...($counting ? [$traffic] : [$traffic, $cpu]), $errors],
            'machines' => str_contains($figure, 'memory') ? [$users('memory', 'Memory used by :name'), $busy] : (str_contains($figure, 'disk') ? [] : [$users('cpu', 'CPU used by :name'), $busy]),
            'apps' => [$traffic, $calls, $errors],
            'logs' => [$traffic, $failed, $cpu],
            'sites' => [$cpu, $memory],
            'metrics' => $app === null ? [] : [$traffic, $failed, $calls],
            default => [],
        };

        // The same hours of another day say more than the hours before, for whatever has them.
        $shift = (int) ceil($then->length() / 86400) * 86400;
        $day = new Window($then->from - $shift, $then->to - $shift, $then->step);
        $found = [];
        foreach ($looks as $look) {
            $one = null;
            foreach ($then->from - $base->from === $shift ? [$base] : [$day, $base] as $usual) {
                if (! ($this->time)()) {
                    break 2;
                }
                $one = rescue(fn () => $look($usual), null, fn (Throwable $e) => ! $e instanceof ExploreError);
                if ($one !== null && ($one['usual'] ?? 0.0) !== 0.0) {
                    break;
                }
            }
            $one !== null && $found[] = $one;
        }
        usort($found, fn (array $a, array $b) => $b['moved'] <=> $a['moved']);

        return $found;
    }

    /**
     * The machines an app answers from, so another's trouble isn't blamed for it.
     *
     * @return list<array{field: string, op: string, value: string|list<string>}>
     */
    private function where(Query $query, Window $then): array
    {
        $app = $query->is('app');
        if ($app === null || ! in_array($query->source, ['requests', 'traces', 'calls', 'apps', 'logs', 'sites'], true)) {
            return [];
        }
        $names = array_values(array_filter(array_column($this->explore->apart($query, 'machine', $then)['groups'], 'name'), is_string(...)));

        return $names === [] ? [] : [['field' => 'machine', 'op' => '==', 'value' => count($names) === 1 ? $names[0] : array_slice($names, 0, 50)]];
    }

    /**
     * @param  list<array<string, mixed>>  $where
     * @return Beside|null
     */
    private function one(string $kind, string $title, string $source, string $figure, array $where, Window $then, Window $base, string $name = ''): ?array
    {
        $query = Query::from(['source' => $source, 'show' => [$figure], 'where' => $where], $this->explore->scope);
        [$then, $base] = $this->fitting($query, $then, $base);
        $now = $this->explore->run($query, $then, points: false);
        $was = $this->explore->run($query, $base, points: false)['totals'][0];

        return $this->beside($kind, $title, $name, $query, $now['figures'][0], $now['totals'][0], $was, $then, $base);
    }

    /**
     * The one of them that went up or down most.
     *
     * @param  list<array<string, mixed>>  $where
     * @return Beside|null
     */
    private function most(string $kind, string $title, string $source, string $figure, string $by, array $where, Window $then, Window $base): ?array
    {
        $query = Query::from(['source' => $source, 'show' => [$figure], 'where' => $where], $this->explore->scope);
        $alone = Query::from(['source' => $source, 'show' => [$figure], 'where' => array_values(array_filter($where, fn (array $one) => $one['field'] !== $by))], $this->explore->scope);
        [$then, $base] = $this->fitting($query, $then, $base);
        $about = Sources::make($source, $this->explore->scope)->measure($figure, $query);
        $name = $this->furthest($query, $by, $then, $base, $about !== null && $about->grows);
        if ($name === null || $about === null) {
            return null;
        }
        [$now, $was, $picked] = [$name[1], $name[2], $alone->and([['field' => $by, 'op' => '==', 'value' => $name[0]]])];

        return $this->beside($kind, WhyText::say($title, ['name' => $name[0]]), $name[0], $picked, $about->toArray(), $now, $was, $then, $base, scaled: true);
    }

    /** @return array{0: string, 1: float, 2: float}|null its name, what it is and what's usual */
    private function furthest(Query $query, string $by, Window $then, Window $base, bool $grows): ?array
    {
        $now = $this->explore->apart($query, $by, $then)['groups'];
        $was = $this->explore->apart($query, $by, $base)['groups'];
        $times = $grows ? $then->length() / max(1, $base->length()) : 1.0;
        $best = null;
        foreach ($now as $key => $group) {
            $usual = ($was[$key]['value'] ?? 0.0) * $times;
            if ($group['name'] !== null && $group['value'] !== null && ($best === null || $group['value'] - $usual > $best[1] - $best[2])) {
                $best = [$group['name'], $group['value'], round($usual, 4)];
            }
        }

        return $best;
    }

    /**
     * The query or call that took up more of the app's time, and whether
     * that's because it's slower or because there are more of them.
     *
     * @param  list<array<string, mixed>>  $where
     * @return Beside|null
     */
    private function call(array $where, Window $then, Window $base): ?array
    {
        $query = Query::from(['source' => 'calls', 'show' => ['sum(duration)'], 'where' => $where], $this->explore->scope);
        [$then, $base] = $this->fitting($query, $then, $base);
        $most = $this->furthest($query, 'call', $then, $base, true);
        if ($most === null) {
            return null;
        }
        $its = [...$where, ['field' => 'call', 'op' => '==', 'value' => $most[0]]];
        $slower = $this->one('call_slow', WhyText::say('How long :call takes (p95)', ['call' => $most[0]]), 'calls', 'p95(duration)', $its, $then, $base, $most[0]);
        if ($slower !== null && $slower['moved']) {
            return $slower;
        }
        $more = $this->one('call_often', WhyText::say('How often :call runs', ['call' => $most[0]]), 'calls', 'count()', $its, $then, $base, $most[0]);

        return $more !== null && $more['moved'] ? $more : $slower;
    }

    /**
     * In steps the source has, so an hour of five-minute readings isn't cut short.
     *
     * @return array{0: Window, 1: Window}
     */
    private function fitting(Query $query, Window $then, Window $base): array
    {
        $source = Sources::make($query->source, $this->explore->scope);
        $every = max($source->every($then->from), $source->every($base->from));
        $fit = fn (Window $one) => new Window($one->from - $one->from % $every, max($one->to, $one->from - $one->from % $every + $every), max($one->step, $every));

        return [$fit($then), $fit($base)];
    }

    /**
     * @param  array{key: string, label: string, of: string|null, unit: string, adds: bool, spread: bool}  $figure
     * @return Beside|null
     */
    private function beside(string $kind, string $title, string $name, Query $query, array $figure, ?float $now, ?float $was, Window $then, Window $base, bool $scaled = false): ?array
    {
        if ($now === null && $was === null) {
            return null;
        }
        $grows = Sources::make($query->source, $this->explore->scope)->measure($figure['key'], $query)->grows ?? false;
        $usual = $was === null ? null : ($grows && ! $scaled ? round($was * $then->length() / max(1, $base->length()), 4) : $was);
        if ($grows && ($now ?? 0.0) === 0.0 && ($usual ?? 0.0) === 0.0) {
            return null;
        }

        return [
            'kind' => $kind, 'title' => $title, 'name' => $name, 'text' => QueryText::write($query), 'unit' => $figure['unit'], 'now' => $now, 'usual' => $usual,
            'up' => ($now ?? 0) > ($usual ?? 0), 'moved' => Stretch::matters($now, $usual ?? ($figure['adds'] ? 0.0 : null), $figure['unit'], $figure['key']),
        ];
    }

    /**
     * What the error lines say, the same ones counted together, and whether
     * they're said at an ordinary time too.
     *
     * @return list<array{app: string, text: string, count: int, new: bool}>
     */
    public function messages(Query $query, Window $then, ?Window $base): array
    {
        // Another app's errors have nothing to do with a queue's length.
        $about = in_array($query->source, ['requests', 'traces', 'calls', 'logs'], true) || (in_array($query->source, ['apps', 'metrics', 'sites'], true) && $query->is('app') !== null);
        if (! $about || ! ($this->time)()) {
            return [];
        }
        $said = $this->said($query, $then);
        $usual = $base === null || $said === [] ? null : $this->said($query, $base);
        uasort($said, fn (array $a, array $b) => $b['count'] <=> $a['count']);
        $told = [];
        foreach (array_slice($said, 0, 3, true) as $key => $one) {
            $told[] = [...$one, 'new' => $usual !== null && ! isset($usual[$key])];
        }

        return $told;
    }

    /** @return array<string, array{app: string, text: string, count: int}> */
    private function said(Query $query, Window $when): array
    {
        [$app, $machine] = [$query->is('app'), $query->is('machine')];
        $scope = $this->explore->scope;
        $machines = array_values(array_filter($scope->machineIds(), fn (int $id) => $machine === null || ($scope->machine($id)['name'] ?? null) === $machine));
        try {
            $lines = $this->explore->limited(LogStore::entries($scope->workspace)->getModel()->getConnection(), fn () => LogStore::entries($scope->workspace)->whereIntegerInRaw('machine_id', $machines)
                ->where('logged_at', '>=', $when->from * 1000)->where('logged_at', '<', min($when->to, $when->from + self::LINES_FROM) * 1000)
                ->where('level', 'error')->orderBy('logged_at')->limit(self::LINES)->get(['id', 'service', 'message']));
        } catch (Throwable) {
            // Too many lines to read through in the time there is, or a store that isn't answering.
            return [];
        }
        $said = [];
        foreach ($lines as $line) {
            /** @var LogEntry $line */
            $from = Scope::app($line->service);
            if ($app !== null && $from !== $app) {
                continue;
            }
            $text = self::first($line->message);
            $key = $from."\0".self::shape($text);
            $said[$key] ??= ['app' => $from, 'text' => mb_substr($text, 0, 240), 'count' => 0];
            $said[$key]['count']++;
        }

        return $said;
    }

    /** A line without its time and colours. */
    private static function first(string $message): string
    {
        $line = trim(strtok((string) preg_replace('/\x1b\[[\d;]*[A-Za-z]/', '', $message), "\n") ?: $message);

        $line = (string) preg_replace('/\s*\b(trace_id|traceId|span_id|request_id)[=:]\s*\S+$/', '', $line);

        return trim((string) preg_replace('/^\[?\d{4}-\d\d-\d\d[T ][\d:.,]+(Z|[+-]\d\d:?\d\d)?\]?\s*/', '', $line));
    }

    /** The same for two lines that only differ in an id, a number or a name in quotes. */
    private static function shape(string $line): string
    {
        return mb_substr((string) preg_replace(['/\b[0-9a-f]{8}-[0-9a-f-]{27}\b/i', '/\b(?=[a-f]*\d)[0-9a-f]{7,}\b/i', '/"[^"]*"|\'[^\']*\'/', '/\d+/'], ['#', '#', '""', '#'], $line), 0, 160);
    }

    /**
     * Traces from then worth opening: the failed ones for failures, the slowest otherwise.
     *
     * @return list<array{id: string, app: string, name: string, at: int, ms: float, error: bool, failure: string|null}>
     */
    public function traces(Query $query, Window $then): array
    {
        if (! in_array($query->source, ['requests', 'traces', 'calls'], true)) {
            return [];
        }
        $failed = str_starts_with($query->show[0], 'error');
        $request = $query->is('request');
        $found = OtelTrace::query()->where('workspace_id', $this->explore->scope->workspace->id)->where('entry', true)
            ->where('started_at', '>=', $then->from * 1000)->where('started_at', '<', $then->to * 1000)
            ->when($query->is('app') !== null, fn ($q) => $q->where('service', $query->is('app')))
            ->when($request !== null, fn ($q) => $q->where('name', $request))
            ->when($failed, fn ($q) => $q->where('error', true)->orderByDesc('started_at'), fn ($q) => $q->orderByDesc('duration_us'))
            ->limit(3)->get(['id', 'trace_id', 'service', 'name', 'started_at', 'duration_us', 'error', 'failure']);

        return array_values($found->map(fn (OtelTrace $one) => [
            'id' => $one->trace_id, 'app' => $one->service, 'name' => $one->name, 'at' => $one->started_at, 'ms' => round($one->duration_us / 1000, 1), 'error' => (bool) $one->error, 'failure' => $one->failure,
        ])->all());
    }
}
