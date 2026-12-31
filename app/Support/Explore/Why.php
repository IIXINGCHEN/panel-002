<?php

namespace App\Support\Explore;

use App\Models\Workspace;
use Illuminate\Support\Facades\Cache;

/**
 * Why a chart looks the way it does: whether it's moved, when that started,
 * which app, request or machine is behind it, and what else happened around
 * then. All of it is worked out from the readings, so every part can be
 * checked by opening the query it came from.
 *
 * @phpstan-import-type Condition from Query
 *
 * @phpstan-type Cause array{field: string, label: string, name: string|null, value: float|null, usual: float|null, without: float|null, share: float|null, said: string}
 * @phpstan-type Reasons array{
 *     verdict: 'moved'|'climbing'|'steady'|'empty',
 *     figure: array{key: string, label: string, of: string|null, unit: string, adds: bool, spread: bool},
 *     name: string|null, text: string, query: array<string, mixed>, from: int, to: int,
 *     focus: list<array{field: string, label: string, name: string|null}>,
 *     stretch: array{from: int, to: int, going: bool, earlier: bool}|null,
 *     value: float|null, usual: float|null, up: bool|null, change: float|null, against: 'day'|'week'|'before'|'after'|null,
 *     climb: array{from: float, to: float, perDay: float, fullAt: int|null}|null,
 *     causes: list<Cause>, even: list<string>,
 *     events: list<array<string, mixed>>, related: list<array<string, mixed>>, messages: list<array<string, mixed>>, traces: list<array<string, mixed>>,
 *     narrowed: string, took: int,
 * }
 */
final class Why
{
    /** How long one question to the database may take, and all of them together. */
    private const int SECONDS = 4;

    public float $budget = 8.0;

    /** A short range is looked at along with what came just before it. */
    private const int POINTS = 24;

    /** How many steps of "and in that, it's this one" to go. */
    private const int DEEP = 3;

    /** @var list<string> fields that only say in other words which machine it is */
    private const array SAME_AS_MACHINE = ['tag', 'environment', 'provider', 'region'];

    /** @var array<string, list<string>> fields that would only say again what the figure is */
    private const array SAID = [
        'error_rate()' => ['status', 'level', 'failed', 'error', 'passed', 'state'],
        'errors()' => ['level', 'failed', 'passed', 'state'],
        'uptime()' => ['status', 'passed'],
    ];

    private const array SHIFTS = ['day' => 86400, 'week' => 604800];

    private int $started = 0;

    public function __construct(private readonly Explore $explore) {}

    /**
     * From what the page or a tool sends, as Ask has it.
     *
     * @param  array<mixed>  $input  query or text; range, or from and to; filters; and stretch, when a part of the chart was picked
     * @return Reasons
     */
    public static function answer(Workspace $workspace, array $input): array
    {
        $ask = new Ask($workspace);
        [$query, $window] = $ask->about($input);
        $picked = is_array($input['stretch'] ?? null) && is_numeric($input['stretch']['from'] ?? null) && is_numeric($input['stretch']['to'] ?? null)
            ? [(int) $input['stretch']['from'], (int) $input['stretch']['to']] : null;
        $round = 60;
        $key = 'explore-why:'.$workspace->id.':'.hash('xxh128', serialize([$query->toArray(), $window->length(), $window->step, intdiv($window->to, $round), $picked]));

        return Cache::remember($key, $round, fn () => (new self($ask->explore))->explain($query, $window, $picked));
    }

    /**
     * @param  array{0: int, 1: int}|null  $picked  the part to explain, when someone picked it
     * @param  bool  $around  also look at what else happened, in the logs and the other readings
     * @return Reasons
     */
    public function explain(Query $query, Window $window, ?array $picked = null, bool $around = true): array
    {
        $this->started = hrtime(true);
        $this->explore->seconds = min($this->explore->seconds, self::SECONDS);
        $source = Sources::make($query->source, $this->explore->scope);
        $figure = $source->measure($query->show[0], $query);
        $one = $query->only($figure === null || $figure->spread !== null ? 'p95(duration)' : $figure->key);
        $figure = $source->measure($one->show[0], $one) ?? throw new ExploreError('Pick a figure to explain.');
        $look = $picked === null ? self::look($window, $source) : self::near($picked, $source);

        $whole = $source->refuse($one, $look) === null ? $this->line($one, $look, $source, $figure) : null;
        $found = $whole === null ? null : ($picked === null ? $this->odd($whole, $figure) : self::picked($picked, $whole));
        $line = $whole;
        $climb = $whole === null || $picked !== null ? null : self::climb($whole, $figure);
        $focus = [];
        if ($picked === null && $climb === null && $query->by !== [] && ($found === null || ! $this->worth($found, $one, $look, $whole, $figure))) {
            // Nothing in the whole of it: one of the lines may still have moved.
            [$moved, $its, $names, $climb] = $this->oddest($query, $one, $look, $source, $figure, $whole['at'][0] ?? $look->from);
            if ($moved !== null || $climb !== null) {
                [$found, $line] = [$moved, $its];
                foreach ($query->by as $i => $field) {
                    $focus[] = ['field' => $field, 'label' => (string) $source->field($field)?->label, 'name' => $names[$i] ?? null];
                }
                $one = $one->and(self::conditions($query->by, $names, $source));
            }
        }

        $reasons = [
            'verdict' => 'steady', 'figure' => $figure->toArray(), 'name' => $one->is('metric'), 'text' => QueryText::write($one), 'query' => $one->toArray(), 'from' => $look->from, 'to' => $look->to,
            'focus' => $focus, 'stretch' => null, 'value' => null, 'usual' => null, 'up' => null, 'change' => null, 'against' => null, 'climb' => null,
            'causes' => [], 'even' => [], 'events' => [], 'related' => [], 'messages' => [], 'traces' => [], 'narrowed' => QueryText::write($one), 'took' => 0,
        ];
        if ($line === null || count(array_filter($line['now'], fn (?float $value) => $value !== null && ($value !== 0.0 || ! $figure->grows))) === 0) {
            return $this->took([...$reasons, 'verdict' => 'empty']);
        }

        // A disk that fills a little every hour has no moment it moved at.
        if ($climb !== null) {
            return $this->took($this->climbing($reasons, $query, $one, $look, $source, $figure, $climb));
        }

        [$then, $base, $against] = $found === null ? $this->whole($look, $line) : $this->windows($found, $look, $line);
        [$value, $usual] = $this->both($one, $then, $base, $figure);
        if ($found === null && $base !== null && self::counted($figure) && $value !== null && $usual !== null && abs($value - $usual) > 5 * sqrt($usual + 1) && Stretch::matters($value, $usual, $figure->unit, $figure->key)) {
            // Too few at a time for any point to stand out, and still far more than usual.
            $found = Stretch::find($line['now'], $line['was'], true, 1.0) ?? ['from' => 0, 'to' => count($line['at']) - 1, 'score' => 1.0];
            [$then, $base, $against] = $this->windows($found, $look, $line);
            [$value, $usual] = $this->both($one, $then, $base, $figure);
        }
        $reasons = [...$reasons, 'value' => $value, 'usual' => $usual, 'against' => $base === null ? null : $against];
        if ($found === null || ($picked === null && ! Stretch::matters($value, $usual, $figure->unit, $figure->key))) {
            return $this->took($reasons);
        }

        $last = count($line['at']) - 1;
        $reasons = [...$reasons,
            'verdict' => Stretch::matters($value, $usual, $figure->unit, $figure->key) ? 'moved' : 'steady',
            'stretch' => ['from' => $then->from, 'to' => $then->to, 'going' => $found['to'] >= $last && $look->to >= now()->getTimestamp() - 2 * $look->step, 'earlier' => $picked === null && $found['from'] === 0],
            'up' => $value !== null && $usual !== null ? $value > $usual : null,
            'change' => $value !== null && $usual !== null && $usual != 0.0 ? round(($value - $usual) / abs($usual) * 100, 1) : null,
        ];
        $narrow = $one;
        if ($base !== null && $reasons['verdict'] === 'moved') {
            [$reasons['causes'], $reasons['even'], $narrow] = $this->behind($one, $then, $base, $source, $figure);
            $reasons['narrowed'] = QueryText::write($narrow);
        }
        $beside = new Around($this->explore, fn () => $this->left());
        if ($around && $base !== null) {
            $reasons['related'] = $beside->related($narrow, $then, $base);
        }
        $reasons['events'] = $reasons['stretch']['earlier'] ? [] : $beside->events($narrow, $then, array_values(array_map(fn (array $one) => $one['name'], array_filter($reasons['related'], fn (array $one) => $one['moved'] && $one['kind'] !== 'traffic'))));
        if ($around) {
            $reasons['messages'] = $beside->messages($narrow, $then, $base);
            $reasons['traces'] = $beside->traces($narrow, $then);
        }

        return $this->took($reasons);
    }

    /**
     * Whether a line is on its way up or down the whole time, and isn't every day.
     *
     * @param  array{at: list<int>, now: list<float|null>, was: list<float|null>|null, against: 'day'|'week'|null}  $line
     * @return array{from: float, to: float, perDay: float}|null
     */
    private static function climb(array $line, Measure $figure): ?array
    {
        $climb = Stretch::climb($line['now'], $line['at']);
        if ($climb === null || str_contains($figure->key, 'disk')) {
            return $climb;
        }
        if (abs($climb['to'] - $climb['from']) < .15 * max(abs($climb['to']), abs($climb['from'])) || ! Stretch::matters($climb['to'], $climb['from'], $figure->unit === 'count' ? 'number' : $figure->unit, $figure->key)) {
            return null;
        }
        $usual = $line['was'] === null || str_contains($figure->key, 'memory') ? null : Stretch::climb($line['was'], $line['at']);

        return $usual !== null && $usual['perDay'] * $climb['perDay'] > 0 && abs($climb['perDay']) < 1.5 * abs($usual['perDay']) ? null : $climb;
    }

    /**
     * A line on its way somewhere: which one, how fast, and when a disk or memory would be full.
     *
     * @param  Reasons  $reasons
     * @param  array{from: float, to: float, perDay: float}  $climb
     * @return Reasons
     */
    private function climbing(array $reasons, Query $query, Query $one, Window $look, Source $source, Measure $figure, array $climb): array
    {
        $by = $reasons['focus'] !== [] || $figure->adds ? [] : ($query->by ?: ($source->field('machine') !== null && count($this->explore->scope->machineIds()) > 1 ? ['machine'] : []));
        $names = null;
        foreach ($by === [] ? [] : $this->explore->run($one->splitBy($by, Explore::DRAWN), $look)['groups'] as $group) {
            $its = Stretch::climb(array_slice($group['points'][0] ?? [], 0, -1), $look->points());
            // The one that would be full first, or moves fastest.
            $soon = fn (array $line) => $figure->unit === 'percent' && $line['perDay'] > 0 ? -(100 - $line['to']) / $line['perDay'] : abs($line['perDay']) - 1e12;
            if ($its !== null && ($names === null || $soon($its) > $soon($climb))) {
                [$climb, $names] = [$its, $group['names']];
            }
        }
        if ($names !== null) {
            foreach ($by as $i => $field) {
                $reasons['focus'][] = ['field' => $field, 'label' => (string) $source->field($field)?->label, 'name' => $names[$i] ?? null];
            }
            $one = $one->and(self::conditions($by, $names, $source));
        }
        $full = $figure->unit === 'percent' && $climb['perDay'] > 0 && preg_match('/disk|memory/', $figure->key) === 1 ? (int) round((100 - $climb['to']) / $climb['perDay'] * 86400) : null;

        return [...$reasons, 'verdict' => 'climbing', 'climb' => [...array_map(fn (float $value) => round($value, 4), $climb), 'fullAt' => $full !== null && $full > 0 && $full < 120 * 86400 ? $look->to + $full : null],
            'value' => round($climb['to'], 4), 'usual' => round($climb['from'], 4), 'up' => $climb['perDay'] > 0, 'narrowed' => QueryText::write($one)];
    }

    /** At least this many points, so there's something to hold the newest ones against. */
    private static function look(Window $window, Source $source): Window
    {
        return $window->length() / $window->step >= self::POINTS ? $window : Window::between($window->to - self::POINTS * $window->step, $window->to, $source->every($window->from));
    }

    /**
     * A part someone picked, with as much again on either side.
     *
     * @param  array{0: int, 1: int}  $picked
     */
    private static function near(array $picked, Source $source): Window
    {
        [$from, $to] = $picked;
        $side = max($to - $from, 12 * $source->every($from));

        return Window::between($from - $side, $to + $side, $source->every($from));
    }

    /**
     * The figure over time, and over the same time the day or the week before when there was one.
     *
     * @return array{at: list<int>, now: list<float|null>, was: list<float|null>|null, against: 'day'|'week'|null}
     */
    private function line(Query $one, Window $look, Source $source, Measure $figure): array
    {
        $now = $this->explore->run($one, $look)['points'][0] ?? array_fill(0, count($look->points()), null);
        [$against, $before] = $this->earlier($look, $source);
        $was = $before === null ? null : ($this->explore->run($one, $before)['points'][0] ?? null);
        $line = self::pair($look, $now, $was, $against, $figure, $figure->adds && $before !== null && $this->going($one, $before, $source));
        // None yet isn't the same as none: what came before the first reading says nothing.
        $begins = $figure->adds && ($line['now'][0] ?? 0.0) === 0.0 && ($line['now'][1] ?? 0.0) === 0.0 && $line['was'] === null ? $this->begins($one, $look, $source) : 0;
        if ($begins > 0 && count($line['at']) - $begins >= 8) {
            $line = [...$line, 'at' => array_slice($line['at'], $begins), 'now' => array_slice($line['now'], $begins)];
        }

        return self::ordinary($line, $look);
    }

    /**
     * Over several days with nothing before them, each hour is held against
     * the same hour of the other days: every night is quiet.
     *
     * @param  array{at: list<int>, now: list<float|null>, was: list<float|null>|null, against: 'day'|'week'|null}  $line
     * @return array{at: list<int>, now: list<float|null>, was: list<float|null>|null, against: 'day'|'week'|null}
     */
    private static function ordinary(array $line, Window $look): array
    {
        $day = intdiv(86400, $look->step);
        if ($line['was'] !== null || $day < 2 || 86400 % $look->step !== 0 || count($line['at']) < 3 * $day) {
            return $line;
        }
        $was = [];
        foreach ($line['now'] as $i => $value) {
            $others = [];
            for ($at = $i % $day; $at < count($line['now']); $at += $day) {
                $at !== $i && $line['now'][$at] !== null && $others[] = $line['now'][$at];
            }
            sort($others);
            $was[] = $others === [] ? null : $others[intdiv(count($others), 2)];
        }

        return [...$line, 'was' => $was, 'against' => 'day'];
    }

    /**
     * The first whole point there's anything at all for.
     */
    private function begins(Query $one, Window $look, Source $source): int
    {
        foreach ($this->any($one, $look, $source) as $i => $value) {
            if ($value !== null && $value !== 0.0) {
                return $i === 0 ? 0 : $i + 1;
            }
        }

        return 0;
    }

    /** Whether there were readings most of that time. */
    private function going(Query $one, Window $when, Source $source): bool
    {
        $any = $this->any($one, $when, $source);

        return count(array_filter($any, fn (?float $value) => $value !== null && $value !== 0.0)) >= .6 * count($any);
    }

    /** @return list<float|null> how many readings of any kind there are of the same app, machine or metric */
    private function any(Query $one, Window $when, Source $source): array
    {
        $where = array_values(array_filter($one->where, fn (array $each) => in_array($each['field'], ['app', 'machine', 'metric'], true)));
        $any = Query::from(['source' => $one->source, 'show' => [isset($source->measures()['count()']) ? 'count()' : $source->first()], 'where' => $where], $this->explore->scope);

        return $this->explore->run($any, $when)['points'][0] ?? [];
    }

    /** @return array{0: 'day'|'week'|null, 1: Window|null} */
    private function earlier(Window $look, Source $source): array
    {
        foreach (self::SHIFTS as $name => $shift) {
            if ($look->length() <= $shift * 1.05 && $look->from - $shift >= now()->getTimestamp() - $source->days() * 86400) {
                return [$name, new Window($look->from - $shift, $look->to - $shift, $look->step)];
            }
        }

        return [null, null];
    }

    /**
     * @param  list<float|null>  $now
     * @param  list<float|null>|null  $was
     * @param  'day'|'week'|null  $against
     * @param  bool  $kept  whether there were readings then, so none of something was really none
     * @return array{at: list<int>, now: list<float|null>, was: list<float|null>|null, against: 'day'|'week'|null}
     */
    private static function pair(Window $look, array $now, ?array $was, ?string $against, Measure $figure, bool $kept): array
    {
        $at = $look->points();
        // The newest point is still filling up.
        if (count($at) > 8 && $look->to < $at[count($at) - 1] + $look->step) {
            array_pop($at);
            array_pop($now);
        }
        $was = $was === null ? null : array_slice($was, 0, count($at));
        // A day with next to nothing in it is a day before anything was set up, not a quiet one.
        $there = fn (array $line) => count(array_filter($line, fn (?float $value) => $value !== null && (! $figure->adds || $value !== 0.0)));
        if ($was !== null && ! $kept && $there($was) < max(3, .6 * $there($now))) {
            $was = null;
        }

        return ['at' => $at, 'now' => $now, 'was' => $was, 'against' => $was === null ? null : $against];
    }

    /**
     * @param  array{at: list<int>, now: list<float|null>, was: list<float|null>|null, against: 'day'|'week'|null}  $line
     * @return array{from: int, to: int, score: float}|null
     */
    private function odd(array $line, Measure $figure): ?array
    {
        $counts = self::counted($figure);
        $was = $line['was'];
        for ($i = 0; $was !== null && $i < 3; $i++) {
            $found = Stretch::find($line['now'], $was, $counts);
            if ($found === null || ! Stretch::wasTheOther($line['now'], $was, $found['from'], $found['to'])) {
                return $found;
            }
            // It was the other day that was odd there: that part says nothing about this one.
            for ($at = $found['from']; $at <= $found['to']; $at++) {
                $was[$at] = null;
            }
            $was = array_values($was);
        }

        return $was === null ? Stretch::find($line['now'], null, $counts) : null;
    }

    /**
     * The group whose line moved most, or failing that climbed most.
     *
     * @param  int  $begins  when there started to be anything
     * @return array{0: array{from: int, to: int, score: float}|null, 1: array{at: list<int>, now: list<float|null>, was: list<float|null>|null, against: 'day'|'week'|null}|null, 2: list<string|null>, 3: array{from: float, to: float, perDay: float}|null}
     */
    private function oddest(Query $query, Query $one, Window $look, Source $source, Measure $figure, int $begins): array
    {
        $split = $one->splitBy($query->by, Explore::DRAWN);
        $now = $this->explore->run($split, $look)['groups'];
        [$against, $before] = $this->earlier($look, $source);
        $was = [];
        foreach ($before === null ? [] : $this->explore->run($one->splitBy($query->by, Query::MOST), $before)['groups'] as $group) {
            $was[json_encode($group['names'])] = $group['points'][0] ?? null;
        }
        $kept = $figure->adds && $before !== null && $this->going($one, $before, $source);
        $best = [null, null, [], null];
        $most = 0.0;
        foreach ($now as $group) {
            $line = self::pair($look, $group['points'][0] ?? [], $was[json_encode($group['names'])] ?? ($kept ? array_fill(0, count($look->points()), 0.0) : null), $against, $figure, $kept);
            $skip = $line['was'] !== null ? 0 : count(array_filter($line['at'], fn (int $at) => $at < $begins));
            $line = self::ordinary([...$line, 'at' => array_slice($line['at'], $skip), 'now' => array_slice($line['now'], $skip)], $look);
            $climb = self::climb($line, $figure);
            if ($climb !== null) {
                $size = 15 * self::times($climb['to'], $climb['from']);
                if ($size > $most) {
                    [$most, $best] = [$size, [null, $line, $group['names'], $climb]];
                }

                continue;
            }
            $found = $this->odd($line, $figure);
            if ($found === null) {
                continue;
            }
            $middle = fn (?array $values) => $values === null ? null : self::average(array_slice($values, $found['from'], $found['to'] - $found['from'] + 1));
            $usual = $middle($line['was']) ?? self::average([...array_slice($line['now'], 0, $found['from']), ...array_slice($line['now'], $found['to'] + 1)]);
            // How many times over it is, and only so much for how sure it is: a steady line's small step isn't the news.
            $size = min(15.0, $found['score']) * self::times($middle($line['now']), $usual);
            if ($size > $most && Stretch::matters($middle($line['now']), $usual, $figure->unit === 'count' ? 'number' : $figure->unit, $figure->key)) {
                [$most, $best] = [$size, [$found, $line, $group['names'], null]];
            }
        }

        return $best;
    }

    private static function times(?float $now, ?float $usual): float
    {
        return $now === null || $usual === null ? 0.0 : min(5.0, abs(log(max(abs($now), 1e-6) / max(abs($usual), 1e-6))));
    }

    /** @param  array<int, float|null>  $values */
    private static function average(array $values): ?float
    {
        $known = array_filter($values, fn (?float $value) => $value !== null);

        return $known === [] ? null : array_sum($known) / count($known);
    }

    /**
     * @param  array{from: int, to: int, score: float}  $found
     * @param  array{at: list<int>, now: list<float|null>, was: list<float|null>|null, against: 'day'|'week'|null}  $line
     */
    private function worth(array $found, Query $one, Window $look, array $line, Measure $figure): bool
    {
        [$then, $base] = $this->windows($found, $look, $line);

        return Stretch::matters(...[...$this->both($one, $then, $base, $figure), $figure->unit, $figure->key]);
    }

    /**
     * @param  array{0: int, 1: int}  $picked
     * @param  array{at: list<int>, now: list<float|null>, was: list<float|null>|null, against: 'day'|'week'|null}  $line
     * @return array{from: int, to: int, score: float}
     */
    private static function picked(array $picked, array $line): array
    {
        $inside = array_keys(array_filter($line['at'], fn (int $at) => $at >= $picked[0] && $at < $picked[1]));
        $first = $inside[0] ?? 0;

        return ['from' => $first, 'to' => $inside === [] ? $first : $inside[count($inside) - 1], 'score' => 0.0];
    }

    /**
     * When it moved, and the time to hold that against.
     *
     * @param  array{from: int, to: int, score: float}  $found
     * @param  array{at: list<int>, now: list<float|null>, was: list<float|null>|null, against: 'day'|'week'|null}  $line
     * @return array{0: Window, 1: Window|null, 2: 'day'|'week'|'before'|'after'|null}
     */
    private function windows(array $found, Window $look, array $line): array
    {
        $step = $look->step;
        $then = new Window($line['at'][$found['from']], min($line['at'][$found['to']] + $step, $look->to), $step);
        $points = count($line['at']);
        if ($line['against'] !== null) {
            $shift = (int) ceil($then->length() / self::SHIFTS[$line['against']]) * self::SHIFTS[$line['against']];
            // Within a longer look, the first day has only the one after it.
            $shift = $look->length() > $shift * 1.05 && $then->from - $shift < $line['at'][0] ? ($then->to + $shift <= $look->to ? -$shift : 0) : $shift;
            if ($shift !== 0) {
                return [$then, new Window($then->from - $shift, $then->to - $shift, $step), $line['against']];
            }
        }

        return match (true) {
            $found['from'] >= 3 => [$then, new Window($line['at'][0], $then->from, $step), 'before'],
            $points - 1 - $found['to'] >= 3 => [$then, new Window($then->to, $line['at'][$points - 1] + $step, $step), 'after'],
            default => [$then, null, null],
        };
    }

    /**
     * All of it against the day or the week before, when nothing moved.
     *
     * @param  array{at: list<int>, now: list<float|null>, was: list<float|null>|null, against: 'day'|'week'|null}  $line
     * @return array{0: Window, 1: Window|null, 2: 'day'|'week'|null}
     */
    private function whole(Window $look, array $line): array
    {
        $then = new Window($look->from, min($look->to, $line['at'][count($line['at']) - 1] + $look->step), $look->step);
        $shift = $line['against'] === null || $look->length() > self::SHIFTS[$line['against']] * 1.05 ? null : self::SHIFTS[$line['against']];

        return [$then, $shift === null ? null : new Window($then->from - $shift, $then->to - $shift, $look->step), $line['against']];
    }

    /** @return array{0: float|null, 1: float|null} the figure then, and what's usual for as long */
    private function both(Query $one, Window $then, ?Window $base, Measure $figure): array
    {
        $now = $this->explore->run($one, $then, points: false)['totals'][0];
        $was = $base === null ? null : $this->explore->run($one, $base, points: false)['totals'][0];

        return [$now, $was === null ? null : round($was * self::longer($figure, $then, $base), 4)];
    }

    private static function counted(Measure $figure): bool
    {
        return $figure->grows && $figure->unit === 'count';
    }

    /** A count over an hour is held against an hour's worth of the usual. */
    private static function longer(Measure $figure, Window $then, Window $base): float
    {
        return $figure->grows ? $then->length() / max(1, $base->length()) : 1.0;
    }

    /**
     * Which one is behind it, and then which one in that: the app, its
     * request, the status it answered with. One is behind it when the rest
     * hardly changed without it.
     *
     * @return array{0: list<Cause>, 1: list<string>, 2: Query}
     */
    private function behind(Query $one, Window $then, Window $base, Source $source, Measure $figure): array
    {
        $times = self::longer($figure, $then, $base);
        // Whether it failed is part of what happened, not who did it.
        $left = array_filter($source->fields(), fn (Field $field) => ! $field->filterOnly && $field->kind !== 'flag' && ! in_array($field->key, [...self::SAME_AS_MACHINE, ...(self::SAID[$figure->key] ?? [])], true) && $one->is($field->key) === null
            && ($field->key !== 'machine' || count($this->explore->scope->machineIds()) > 1));
        $causes = [];
        $even = [];
        for ($i = 0; $i < self::DEEP && $left !== []; $i++) {
            $best = null;
            foreach ($left as $key => $field) {
                if (! $this->left()) {
                    break 2;
                }
                try {
                    $now = $this->explore->apart($one, $key, $then);
                    $was = $this->explore->apart($one, $key, $base);
                } catch (ExploreError) {
                    unset($left[$key]);

                    continue;
                }
                $cause = self::blame($field, $now, $was, $times, $figure);
                if ($cause === false) {
                    // Only ever one of them: it says nothing, here or further in.
                    unset($left[$key]);
                } elseif ($cause === null) {
                    $i === 0 && $even[$key] = $field->label;
                } elseif ($best === null || $cause['kept'] < $best['kept'] - .1) {
                    $best = [...$cause, 'field' => $key, 'label' => $field->label];
                }
            }
            if ($best === null) {
                break;
            }
            unset($best['kept'], $left[$best['field']], $even[$best['field']]);
            $causes[] = [...$best, 'said' => self::named($best['field'], $best['name'])];
            $one = $one->and(self::conditions([$best['field']], [$best['name']], $source));
        }
        if ($causes !== [] && isset($source->fields()['app']) && $one->is('app') === null && $this->left()) {
            // “POST /checkout” is said along with whose it is, when it's only one app's.
            $apps = array_values(array_filter($this->explore->apart($one, 'app', $then)['groups'], fn (array $group) => $group['name'] !== null && $group['value'] !== null && ($group['value'] !== 0.0 || ! $figure->adds)));
            if (count($apps) === 1) {
                array_unshift($causes, ['field' => 'app', 'label' => $source->fields()['app']->label, 'name' => $apps[0]['name'], 'value' => null, 'usual' => null, 'without' => null, 'share' => null, 'said' => (string) $apps[0]['name']]);
                $one = $one->and(self::conditions(['app'], [$apps[0]['name']], $source));
            }
        }

        return [$causes, array_values($even), $one];
    }

    /**
     * @param  array{total: float|null, groups: array<string, array{name: string|null, value: float|null, without: float|null}>}  $now
     * @param  array{total: float|null, groups: array<string, array{name: string|null, value: float|null, without: float|null}>}  $was
     * @return array{name: string|null, value: float|null, usual: float|null, without: float|null, share: float|null, kept: float}|false|null the one behind it, null when it's spread over them, false when there's only one
     */
    private static function blame(Field $field, array $now, array $was, float $times, Measure $figure): array|false|null
    {
        $names = array_keys($now['groups'] + $was['groups']);
        if (count($names) < 2) {
            return false;
        }
        $nothing = $figure->adds ? 0.0 : null;
        $total = [$now['total'] ?? $nothing, ($was['total'] ?? $nothing) === null ? null : ($was['total'] ?? 0.0) * $times];
        if ($total[0] === null || $total[1] === null || $total[0] === $total[1]) {
            return null;
        }
        $best = null;
        foreach ($names as $key) {
            $name = ($now['groups'][$key] ?? $was['groups'][$key])['name'];
            if ($name === null && $field->kind !== 'text') {
                continue;
            }
            $value = ($now['groups'][$key] ?? null) === null ? $nothing : $now['groups'][$key]['value'];
            $usual = ($was['groups'][$key] ?? null) === null ? $nothing : $was['groups'][$key]['value'];
            $usual = $usual === null ? null : $usual * $times;
            $rest = [
                isset($now['groups'][$key]) ? $now['groups'][$key]['without'] : $total[0],
                isset($was['groups'][$key]) ? ($was['groups'][$key]['without'] === null ? null : $was['groups'][$key]['without'] * $times) : $total[1],
            ];
            if ($rest[0] === null || $rest[1] === null) {
                continue;
            }
            // How much of the change is still there without it, each held against its own size.
            $scaled = $total[1] > 0 && $rest[1] > 0;
            $kept = max(0.0, $scaled ? ($rest[0] / $rest[1] - 1) / ($total[0] / $total[1] - 1) : ($rest[0] - $rest[1]) / ($total[0] - $total[1]));
            if (! $figure->adds) {
                // Leaving out the quick requests moves a percentile on both days: without the one behind it, it's also back near what's usual.
                $back = min(1.5, max(0.0, ($rest[0] - $total[1]) / ($total[0] - $total[1])));
                $kept = in_array($figure->parts[0][1], ['max', 'min'], true) ? $back : ($kept + $back) / 2;
            }
            $share = $figure->adds && $value !== null && $usual !== null ? ($value - $usual) / ($total[0] - $total[1]) : null;
            $behind = $share === null ? $kept < .5 : ($share >= .8 || ($share >= .5 && $kept < .5));
            $kept = $share !== null && $share >= .8 ? min($kept, 1 - min(1.0, $share)) : $kept;
            if ($behind && ($best === null || $kept < $best['kept'])) {
                $best = ['name' => $name, 'value' => $value, 'usual' => $usual === null ? null : round($usual, 4), 'without' => $figure->adds ? null : $rest[0], 'share' => $share === null ? null : round(min(1.0, $share) * 100, 1), 'kept' => $kept];
            }
        }

        return $best;
    }

    /**
     * @param  list<string>  $fields
     * @param  list<string|null>  $names
     * @return list<Condition>
     */
    public static function conditions(array $fields, array $names, Source $source): array
    {
        $conditions = [];
        foreach ($fields as $i => $key) {
            $name = $names[$i] ?? null;
            $conditions[] = ['field' => $key, 'op' => '==', 'value' => match ($source->field($key)?->kind) {
                'number' => is_numeric($name) ? $name + 0 : 0,
                'flag' => $name === 'true',
                default => $name ?? '',
            }];
        }

        return $conditions;
    }

    /** One of a field's values the way it's said. */
    private static function named(string $field, ?string $name): string
    {
        return $name === null || $name === '' ? WhyText::say('no name') : ($field === 'status' ? WhyText::say('status').' ' : '').$name;
    }

    private function left(): bool
    {
        return (hrtime(true) - $this->started) / 1e9 < $this->budget;
    }

    /**
     * @param  Reasons  $reasons
     * @return Reasons
     */
    private function took(array $reasons): array
    {
        return [...$reasons, 'took' => (int) round((hrtime(true) - $this->started) / 1_000_000)];
    }
}
