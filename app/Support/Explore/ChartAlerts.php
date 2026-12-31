<?php

namespace App\Support\Explore;

use App\Models\Activity;
use App\Models\ChartAlert;
use App\Models\Workspace;
use App\Support\Monitors\MonitorAlerts;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Checks charts against the limits people put on them, and says so when one is past it. */
final class ChartAlerts
{
    public const int MOST = 50;

    /** How far back a check may look: it's worked out over and over. */
    private const int LONGEST = 86400;

    /** One check may keep the database busy this long, and all of a minute's together a little under the minute. */
    private const int SECONDS = 4;

    private const int BUDGET = 45;

    /** Finding out what's behind one may take this long, for this many in one go: the message mustn't wait for it. */
    private const float WHY_SECONDS = 3.0;

    private const int WHYS = 4;

    private int $explained = 0;

    public function __construct(private readonly MonitorAlerts $alerts) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function validate(array $input, Workspace $workspace): array
    {
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:80'],
            'query' => ['required', 'array'],
            'looks_back' => ['required', 'string', 'max:6'],
            'limit_side' => ['required', Rule::in(['above', 'below'])],
            'limit_value' => ['required', 'numeric', 'between:-1000000000000000,1000000000000000'],
            'every' => ['required', 'integer', Rule::in(ChartAlert::EVERY)],
        ], ['limit_value.required' => 'Say what the limit is.', 'limit_value.numeric' => 'The limit has to be a number.'])->validate();

        $back = Window::seconds($data['looks_back']);
        if ($back === null || $back > self::LONGEST) {
            throw ValidationException::withMessages(['looks_back' => 'An alert can look back between 5 minutes and 24 hours.']);
        }
        try {
            $explore = new Explore($workspace);
            $query = Query::from($data['query'], $explore->scope);
            $source = Sources::make($query->source, $explore->scope);
            $refused = $source->refuse($query, Window::sliding($back, $source::EVERY));
            if ($refused !== null) {
                throw new ExploreError($refused);
            }
            if ($source->measure($query->show[0], $query)?->spread !== null) {
                throw new ExploreError('Pick a single figure to alert on, like p95(duration).');
            }
        } catch (ExploreError $e) {
            throw ValidationException::withMessages(['query' => $e->getMessage()]);
        }

        // One figure is watched, and every group of the split is looked at, not only the first few.
        return [
            'name' => trim($data['name']),
            'query' => [...$query->toArray(), 'show' => [$query->show[0]], 'limit' => Query::MOST, 'order' => $data['limit_side'] === 'below' ? 'asc' : 'desc'],
            'looks_back' => $data['looks_back'],
            'limit_side' => $data['limit_side'],
            'limit_value' => (float) $data['limit_value'],
            'every' => (int) $data['every'],
        ];
    }

    public function runDue(): int
    {
        $started = hrtime(true);
        $this->explained = 0;
        $checked = 0;
        ChartAlert::query()->with('workspace')->where('paused', false)->where(fn ($q) => $q->whereNull('next_at')->orWhere('next_at', '<=', now()))
            ->orderBy('next_at')->limit(1000)->get()->groupBy('workspace_id')
            ->each(function (Collection $alerts) use ($started, &$checked): void {
                $workspace = $alerts->first()->workspace;
                if (! $workspace->isActive()) {
                    return;
                }
                $explore = new Explore($workspace);
                $explore->seconds = self::SECONDS;
                foreach ($alerts as $alert) {
                    if ((hrtime(true) - $started) / 1e9 > self::BUDGET) {
                        return;
                    }
                    $this->check($alert, $explore);
                    $checked++;
                }
            });

        return $checked;
    }

    public function check(ChartAlert $alert, ?Explore $explore = null): void
    {
        $explore ??= new Explore($alert->workspace);
        $next = now()->addSeconds($alert->every);
        try {
            [$value, $detail, $unit, $figure, $names] = self::find($alert, $explore);
        } catch (Throwable $e) {
            // Not being able to check isn't the same as being past the limit: it's shown, and nobody is woken for it.
            $e instanceof ExploreError || report($e);
            $alert->forceFill(['error' => $e instanceof ExploreError ? mb_substr($e->getMessage(), 0, 300) : 'Something went wrong working it out.', 'checked_at' => now(), 'next_at' => $next])->save();

            return;
        }

        $past = $value !== null && ($alert->limit_side === 'above' ? $value > $alert->limit_value : $value < $alert->limit_value);
        $misses = $past ? $alert->misses + 1 : 0;
        $was = $alert->state;
        $state = match (true) {
            $misses >= ChartAlert::CONFIRM_AFTER => 'over',
            $past => $was,
            default => 'ok',
        };
        $alert->forceFill([
            'value' => $value, 'detail' => $detail, 'error' => null, 'misses' => min(1000, $misses), 'state' => $state, 'checked_at' => now(),
            // Looked at again soon when it's just gone past, so a real one is told about quickly.
            'next_at' => $past && $state !== 'over' ? now()->addSeconds(min(60, $alert->every)) : $next,
            ...($state !== $was ? ['changed_at' => now()] : []),
        ])->save();

        $why = $state === 'over' && $was !== 'over' ? $this->why($alert, $explore, $names) : null;
        if ($state === 'over') {
            $event = $alert->events()->whereNull('ended_at')->latest('started_at')->first();
            if ($event === null) {
                $alert->events()->create(['value' => $value, 'detail' => $detail, 'why' => $why, 'started_at' => now()]);
            } elseif ($event->value === null || ($alert->limit_side === 'above' ? $value > $event->value : $value < $event->value)) {
                $event->update(['value' => $value, 'detail' => $detail]);
            }
        }
        if ($state === 'over' && $was !== 'over') {
            Activity::system($alert->workspace_id, 'chart_alert.over', $alert->name, null, ['alert_id' => $alert->id, 'value' => Units::show($value, $unit)]);
            $this->tell($alert, 'chart.over', $alert->name.' is '.$alert->limit_side.' its limit', [
                $figure.' is '.Units::show($value, $unit).($detail === null ? '' : " for {$detail}").'.',
                'The limit is '.Units::show($alert->limit_value, $unit).", over the last {$alert->looks_back}.",
                ...($why === null ? [] : [$why]),
            ], bad: true);
        } elseif ($state === 'ok' && $was === 'over') {
            $alert->events()->whereNull('ended_at')->update(['ended_at' => now()]);
            Activity::system($alert->workspace_id, 'chart_alert.ok', $alert->name, null, ['alert_id' => $alert->id]);
            $this->tell($alert, 'chart.ok', $alert->name.' is back within its limit', [
                $figure.' is '.Units::show($value, $unit).'.', 'The limit is '.Units::show($alert->limit_value, $unit).'.',
            ], bad: false);
        }
    }

    /**
     * What stood out when it went past: who's behind it and what happened just before, for the message.
     *
     * @param  list<string|null>  $names  the group it went past in
     */
    private function why(ChartAlert $alert, Explore $explore, array $names): ?string
    {
        if ($this->explained >= self::WHYS) {
            return null;
        }
        $this->explained++;
        try {
            $query = Query::from($alert->query, $explore->scope);
            $source = Sources::make($query->source, $explore->scope);
            $one = $query->only($query->show[0]);
            $one = $names === [] ? $one : $one->and(Why::conditions($query->by, $names, $source));
            $why = new Why($explore);
            $why->budget = self::WHY_SECONDS;
            $found = $why->explain($one, Window::sliding(max(6 * 3600, 4 * (Window::seconds($alert->looks_back) ?? 900)), $source::EVERY), around: false);
            if ($found['verdict'] !== 'moved' || $found['up'] !== ($alert->limit_side === 'above')) {
                return null;
            }
            $said = implode(' ', array_filter([$found['causes'] === [] ? null : WhyText::behind($found), WhyText::just($found)]));

            return $said === '' ? null : mb_strimwidth($said, 0, 600, '…');
        } catch (Throwable $e) {
            // The alert goes out either way.
            $e instanceof ExploreError || report($e);

            return null;
        }
    }

    /**
     * The figure furthest past the limit, and which group it's for.
     *
     * @return array{0: float|null, 1: string|null, 2: string, 3: string, 4: list<string|null>}
     */
    private static function find(ChartAlert $alert, Explore $explore): array
    {
        $query = Query::from($alert->query, $explore->scope);
        $source = Sources::make($query->source, $explore->scope);
        $answer = $explore->run($query, Window::sliding(Window::seconds($alert->looks_back) ?? 900, $source::EVERY), points: false);
        $figure = $answer['figures'][0];
        $name = $figure['of'] === null ? $figure['label'] : $figure['of'].' '.$figure['label'];
        if ($query->by === []) {
            return [$answer['totals'][0], null, $figure['unit'], $name, []];
        }
        $groups = array_values(array_filter($answer['groups'], fn (array $group) => $group['values'][0] !== null));
        $first = $groups[0] ?? null;

        return [$first['values'][0] ?? null, $first === null ? null : mb_substr(implode(', ', array_map(fn (?string $one) => $one ?? 'no name', $first['names'])), 0, 300), $figure['unit'], $name, $first['names'] ?? []];
    }

    /** @param  list<string>  $lines */
    private function tell(ChartAlert $alert, string $event, string $subject, array $lines, bool $bad): void
    {
        $workspace = $alert->workspace;
        $this->alerts->notify($workspace, $event, $subject, $lines, $workspace->url('/monitors/alerts/'.$alert->id), $bad, 'Open the alert', ['alert' => ['id' => $alert->id, 'name' => $alert->name, 'value' => $alert->value, 'limit' => $alert->limit_value]]);
    }

    /**
     * Keeps an alert's new limit, query or name. What it watches may be
     * something else now, so it starts over.
     *
     * @param  array<string, mixed>  $checked  from validate()
     */
    public static function change(ChartAlert $alert, array $checked): void
    {
        $alert->events()->whereNull('ended_at')->update(['ended_at' => now()]);
        $alert->fill([...$checked, 'state' => 'new', 'misses' => 0, 'value' => null, 'detail' => null, 'error' => null, 'next_at' => $alert->paused ? null : now()])->save();
    }

    public static function pause(ChartAlert $alert, bool $paused): void
    {
        if ($paused) {
            $alert->events()->whereNull('ended_at')->update(['ended_at' => now()]);
        }
        $alert->forceFill(['paused' => $paused, 'state' => 'new', 'misses' => 0, 'changed_at' => now(), 'next_at' => $paused ? null : now()])->save();
    }
}
