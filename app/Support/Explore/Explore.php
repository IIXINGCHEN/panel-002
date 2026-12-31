<?php

namespace App\Support\Explore;

use App\Models\Workspace;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use PDOException;

/**
 * Answers a query over what the panel has: the total for each group, then
 * the biggest groups over time.
 *
 * The database adds up the parts of each figure by the columns behind the
 * split. Names it can't know (an app from its container, a machine's tags)
 * are worked out here and those rows joined, which is why a figure is kept
 * in parts until the end.
 *
 * @phpstan-import-type Condition from Query
 *
 * @phpstan-type Parts array<string, float|null>
 * @phpstan-type Group array{names: list<string|null>, values: list<float|null>, points: list<list<float|null>>, rest?: bool}
 * @phpstan-type Answer array{
 *     figures: list<array{key: string, label: string, of: string|null, unit: string, adds: bool, spread: bool}>,
 *     by: list<string>, from: int, to: int, step: int, at: list<int>,
 *     totals: list<float|null>, before: list<float|null>|null, points: list<list<float|null>>|null,
 *     groups: list<Group>, more: int, took: int,
 * }
 */
final class Explore
{
    /** Most rows the database may answer with before the names are worked out. */
    private const int MOST_ROWS = 20000;

    private const int MOST_POINTS = 60000;

    private const int SECONDS = 10;

    /** How long the database may take. */
    public int $seconds = self::SECONDS;

    /** How long an answer is kept, in seconds. */
    private const int KEPT = 3600;

    /** Groups drawn over time; the rest are only in the table. */
    public const int DRAWN = 12;

    /** @var array<string, string> what each part is called in the database's answer */
    private array $aliases = [];

    public readonly Scope $scope;

    public function __construct(Workspace $workspace)
    {
        $this->scope = new Scope($workspace);
    }

    /**
     * The same as run, unless it was asked a moment ago: a dashboard on a wall asks for the same thing over and over.
     *
     * @return Answer
     */
    public function cached(Query $query, Window $window, bool $compare = false): array
    {
        $key = $this->under($query, $window, $compare);
        $kept = Cache::get($key);
        // The more time a point covers, the longer the next one can wait.
        if (is_array($kept) && now()->getTimestamp() - $kept['made'] < max(15, min(60, intdiv($window->step, 20)))) {
            return $kept['answer'];
        }
        $answer = $this->run($query, $window, $compare);
        Cache::put($key, ['made' => now()->getTimestamp(), 'answer' => $answer], self::KEPT);

        return $answer;
    }

    /**
     * What it said last time, to have something to show while a new answer is worked out.
     *
     * @return Answer|null
     */
    public function last(Query $query, Window $window, bool $compare = false): ?array
    {
        return Cache::get($this->under($query, $window, $compare))['answer'] ?? null;
    }

    /** What an answer is kept under: the last day is the same question all day long. */
    private function under(Query $query, Window $window, bool $compare): string
    {
        return 'explore:'.$this->scope->workspace->id.':'.hash('xxh128', serialize([$query->toArray(), $window->range ?? [$window->from, $window->to], $compare]));
    }

    /**
     * @param  bool  $compare  work out the same length of time before it too
     * @param  bool  $points  whether to work out the chart, not only the totals
     * @return Answer
     */
    public function run(Query $query, Window $window, bool $compare = false, bool $points = true): array
    {
        $started = hrtime(true);
        $source = Sources::make($query->source, $this->scope);
        $measures = $this->figures($source, $query, $window);

        return $this->asking($source, fn () => $this->answer($source, $query, $window, $measures, $compare, $points, $started));
    }

    /**
     * What the first figure is for each value of a field, and what it would
     * be for everything else: how much of a change is down to one of them.
     *
     * @return array{total: float|null, groups: array<string, array{name: string|null, value: float|null, without: float|null}>}
     */
    public function apart(Query $query, string $field, Window $window): array
    {
        $query = $query->splitBy([$field], Query::MOST);
        $source = Sources::make($query->source, $this->scope);
        $measures = array_slice($this->figures($source, $query, $window), 0, 1);

        return $this->asking($source, function () use ($source, $query, $field, $window, $measures): array {
            $about = $source->field($field) ?? throw new ExploreError("There’s no field “{$field}”.");
            [$rows, $later] = $this->narrowed($source, $query, $window);
            $columns = array_values(array_unique([$about->column, ...array_map(fn (array $one) => $one[0]->column, $later)]));
            $parts = [];
            $names = [];
            foreach ($rows === null ? [] : $this->grouped($source, $rows, $columns, $measures, null, self::MOST_ROWS) as $row) {
                if ($this->passes($later, $columns, $row)) {
                    $name = $about->names($row['c0'])[0];
                    $key = self::key([$name]);
                    $names[$key] = $name;
                    $parts[$key] = $this->join($parts[$key] ?? [], $row);
                }
            }

            // Everything up to each group joined with everything after it: a highest can't be taken away from again.
            $length = $window->length();
            $keys = array_keys($parts);
            $after = [count($keys) => []];
            for ($i = count($keys) - 1; $i >= 0; $i--) {
                $after[$i] = $this->join($after[$i + 1], $parts[$keys[$i]]);
            }
            $groups = [];
            $before = [];
            foreach ($keys as $i => $key) {
                $groups[$key] = [
                    'name' => $names[$key],
                    'value' => $this->values($measures, $parts[$key], $length)[0],
                    'without' => $this->values($measures, $this->join($before, $after[$i + 1]), $length)[0],
                ];
                $before = $this->join($before, $parts[$key]);
            }

            return ['total' => $this->values($measures, $after[0], $length)[0], 'groups' => $groups];
        });
    }

    /** @return non-empty-list<Measure> */
    private function figures(Source $source, Query $query, Window $window): array
    {
        if (($reason = $source->refuse($query, $window)) !== null) {
            throw new ExploreError($reason);
        }
        $measures = array_map(fn (string $key) => $source->measure($key, $query) ?? throw new ExploreError("There’s no figure “{$key}”."), $query->show ?: [$source->first()]);
        $this->aliases = [];
        foreach ($measures as $measure) {
            foreach ($measure->parts as [$sql, $how]) {
                $this->aliases[$how.' '.$sql] ??= 'p'.count($this->aliases);
            }
        }

        return $measures;
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    private function asking(Source $source, \Closure $work): mixed
    {
        try {
            return $this->limited($source->connection(), $work);
        } catch (QueryException|PDOException $e) {
            if (self::tooSlow($e)) {
                throw new ExploreError('That took too long to work out. Pick a shorter range or add a filter.');
            }

            throw $e;
        }
    }

    /**
     * @param  list<Measure>  $measures
     * @return Answer
     */
    private function answer(Source $source, Query $query, Window $window, array $measures, bool $compare, bool $points, int $started): array
    {
        $fields = array_map(fn (string $key) => $source->field($key) ?? throw new ExploreError("There’s no field “{$key}”."), $query->by);
        [$rows, $later] = $this->narrowed($source, $query, $window);
        $columns = array_values(array_unique([...array_map(fn (Field $field) => $field->column, $fields), ...array_map(fn (array $one) => $one[0]->column, $later)]));

        $found = $rows === null ? [] : $this->grouped($source, $rows, $columns, $measures, null, self::MOST_ROWS);
        $all = [];
        $groups = [];
        /** @var array<string, array<string, true>> $keys the groups each combination of columns belongs to */
        $keys = [];
        foreach ($found as $row) {
            if (! $this->passes($later, $columns, $row)) {
                continue;
            }
            $all = $this->join($all, $row);
            foreach ($this->names($fields, $columns, $row) as $names) {
                $key = self::key($names);
                $groups[$key]['names'] = $names;
                $groups[$key]['parts'] = $this->join($groups[$key]['parts'] ?? [], $row);
                $keys[self::key($this->raw($columns, $row))][$key] = true;
            }
        }

        $length = $window->length();
        $listed = [];
        if ($fields !== []) {
            foreach ($groups as $key => $group) {
                $listed[$key] = ['names' => $group['names'], 'values' => $this->values($measures, $group['parts'], $length), 'points' => []];
            }
            uasort($listed, fn (array $a, array $b) => self::compare($a['values'][0], $b['values'][0], $query->order) ?: ($a['names'] <=> $b['names']));
        }
        $more = max(0, count($listed) - $query->limit);
        $listed = array_slice($listed, 0, $query->limit, true);

        $answer = [
            'figures' => array_map(fn (Measure $measure) => $measure->toArray(), $measures),
            'by' => $query->by, 'from' => $window->from, 'to' => $window->to, 'step' => $window->step, 'at' => $window->points(),
            'totals' => $this->values($measures, $all, $length),
            'before' => null, 'points' => null, 'groups' => [], 'more' => $more, 'took' => 0,
        ];
        if ($points && $rows !== null && $measures[0]->spread === null) {
            $drawn = array_slice($listed, 0, self::DRAWN, true);
            $chart = $this->points($source, $query, $window, $rows, $columns, $later, $measures, $fields === [] ? null : $drawn, $keys);
            foreach ($drawn as $key => $group) {
                $listed[$key] = [...$group, 'points' => $chart[$key] ?? []];
            }
            $answer['points'] = $chart[''] ?? null;
        }
        $answer['groups'] = array_values($listed);
        if ($measures[0]->spread !== null) {
            $answer = $this->spread($answer, $source, $window, $measures[0], $rows, $columns, $later, $all);
        }
        if ($compare) {
            [$rows, $later] = $this->narrowed($source, $query, $window->before());
            $was = [];
            foreach ($rows === null ? [] : $this->grouped($source, $rows, array_values(array_unique(array_map(fn (array $one) => $one[0]->column, $later))), $measures, null, self::MOST_ROWS) as $row) {
                if ($this->passes($later, array_values(array_unique(array_map(fn (array $one) => $one[0]->column, $later))), $row)) {
                    $was = $this->join($was, $row);
                }
            }
            $answer['before'] = $was === [] ? null : $this->values($measures, $was, $length);
        }
        $answer['took'] = (int) round((hrtime(true) - $started) / 1_000_000);

        return $answer;
    }

    /**
     * The rows the filters leave, and the filters that can only be checked
     * once a name has been worked out. No rows at all when a filter can't match.
     *
     * @return array{0: Builder|null, 1: list<array{0: Field, 1: Condition}>}
     */
    private function narrowed(Source $source, Query $query, Window $window): array
    {
        $rows = $source->rows($window);
        $later = [];
        foreach ($query->where as $condition) {
            $field = $source->field($condition['field']) ?? throw new ExploreError("There’s no field “{$condition['field']}”.");
            if ($field->known !== null) {
                $ids = array_values(array_filter(($field->known)(), fn (int|string $raw) => self::matches($field->names($raw), $condition)));
                if ($ids === []) {
                    return [null, []];
                }
                $rows->whereIn($field->column, $ids);
            } elseif ($field->read !== null) {
                $later[] = [$field, $condition];
            } else {
                $this->condition($rows, $field, $condition);
            }
        }

        return [$rows, $later];
    }

    /** @param  Condition  $condition */
    private function condition(Builder $rows, Field $field, array $condition): void
    {
        $column = $this->column($rows, $field->column);
        $value = $condition['value'];
        $op = $condition['op'];
        if ($field->kind === 'flag') {
            $rows->where($field->column, (bool) $value);
        } elseif ($op === 'contains' || $op === '!contains') {
            $like = '%'.preg_replace('/[!%_]/', '!$0', mb_strtolower((string) (is_array($value) ? '' : $value))).'%';
            $op === 'contains'
                ? $rows->whereRaw(new Sql("lower({$column}) like ? escape '!'"), [$like])
                : $rows->whereRaw(new Sql("({$column} is null or lower({$column}) not like ? escape '!')"), [$like]);
        } elseif (is_array($value)) {
            $marks = implode(', ', array_fill(0, count($value), '?'));
            $rows->whereRaw(new Sql($op === '==' ? "{$column} in ({$marks})" : "({$column} is null or {$column} not in ({$marks}))"), $value);
        } elseif ($value === '' && $field->kind === 'text') {
            $rows->whereRaw(new Sql($op === '==' ? "({$column} is null or {$column} = '')" : "({$column} is not null and {$column} <> '')"));
        } elseif ($op === '!=') {
            $rows->whereRaw(new Sql("({$column} is null or {$column} <> ?)"), [$value]);
        } else {
            $rows->whereRaw(new Sql($column.' '.($op === '==' ? '=' : $op).' ?'), [$value]);
        }
    }

    private function column(Builder $rows, string $column): string
    {
        return preg_match('/^\w+$/', $column) === 1 ? $rows->getGrammar()->wrap($column) : $column;
    }

    /**
     * @param  list<string|null>  $names
     * @param  Condition  $condition
     */
    private static function matches(array $names, array $condition): bool
    {
        $names = array_map(fn (?string $name) => mb_strtolower((string) $name), $names);
        $wanted = array_map(fn (mixed $value) => mb_strtolower((string) $value), (array) $condition['value']);
        $any = false;
        foreach ($names as $name) {
            foreach ($wanted as $value) {
                $any = $any || (str_ends_with($condition['op'], 'contains') ? $value !== '' && str_contains($name, $value) : $name === $value);
            }
        }

        return str_starts_with($condition['op'], '!') ? ! $any : $any;
    }

    /**
     * @param  list<string>  $columns
     * @param  list<Measure>  $measures
     * @return list<array<string, mixed>>
     */
    private function grouped(Source $source, Builder $rows, array $columns, array $measures, ?Window $over, int $most): array
    {
        $rows = clone $rows;
        $select = [];
        $by = [];
        foreach ($columns as $i => $column) {
            $select[] = $this->column($rows, $column).' as c'.$i;
            $by[] = $this->column($rows, $column);
        }
        if ($over !== null) {
            $select[] = $source->point($over).' as point';
            $by[] = $source->point($over);
        }
        foreach ($this->aliases as $part => $alias) {
            $select[] = substr($part, 4).' as '.$alias;
        }
        $rows->addSelect(array_map(fn (string $sql) => new Sql($sql), $select))->limit($most + 1);
        if ($by !== []) {
            $rows->groupBy(array_map(fn (string $sql) => new Sql($sql), $by));
            // Should there be more than can be read, the biggest are the ones to have.
            $over === null && $rows->orderByDesc(new Sql($measures[0]->parts[0][0]));
        }
        $found = $rows->get()->map(fn (object $row) => (array) $row)->all();
        if ($over !== null && count($found) > $most) {
            throw new ExploreError('That’s too much to draw at once. Pick a shorter range, split by less or add a filter.');
        }

        return array_values($found);
    }

    /**
     * @param  list<string>  $columns
     * @param  array<string, mixed>  $row
     * @return list<mixed>
     */
    private function raw(array $columns, array $row): array
    {
        return array_map(fn (int $i) => is_bool($row['c'.$i]) ? (int) $row['c'.$i] : $row['c'.$i], array_keys($columns));
    }

    /** @param  list<mixed>  $values */
    private static function key(array $values): string
    {
        return implode("\x1f", array_map(fn (mixed $value) => $value === null ? "\0" : (string) $value, $values));
    }

    /**
     * @param  list<array{0: Field, 1: Condition}>  $later
     * @param  list<string>  $columns
     * @param  array<string, mixed>  $row
     */
    private function passes(array $later, array $columns, array $row): bool
    {
        foreach ($later as [$field, $condition]) {
            if (! self::matches($field->names($row['c'.array_search($field->column, $columns, true)]), $condition)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Every group a row is in: more than one when a machine has several tags.
     *
     * @param  list<Field>  $fields
     * @param  list<string>  $columns
     * @param  array<string, mixed>  $row
     * @return list<list<string|null>>
     */
    private function names(array $fields, array $columns, array $row): array
    {
        $sets = [[]];
        foreach ($fields as $field) {
            $names = $field->names($row['c'.array_search($field->column, $columns, true)]);
            $sets = array_merge(...array_map(fn (array $set) => array_map(fn (?string $name) => [...$set, $name], $names), $sets));
        }

        return $sets;
    }

    /**
     * @param  Parts  $was
     * @param  array<string, mixed>  $row
     * @return Parts
     */
    private function join(array $was, array $row): array
    {
        foreach ($this->aliases as $part => $alias) {
            $value = $row[$alias] ?? null;
            if ($value === null) {
                $was[$alias] ??= null;

                continue;
            }
            $value = (float) $value;
            $old = $was[$alias] ?? null;
            $was[$alias] = $old === null ? $value : match (substr($part, 0, 3)) {
                'max' => max($old, $value),
                'min' => min($old, $value),
                default => $old + $value,
            };
        }

        return $was;
    }

    /**
     * @param  list<Measure>  $measures
     * @param  Parts  $parts
     * @return list<float|null>
     */
    private function values(array $measures, array $parts, int $seconds): array
    {
        return array_map(function (Measure $measure) use ($parts, $seconds): ?float {
            $value = ($measure->finish)(array_map(fn (array $part) => $parts[$this->aliases[$part[1].' '.$part[0]]] ?? null, $measure->parts), $seconds);

            return $value === null ? null : round($value, 4);
        }, $measures);
    }

    private static function compare(?float $a, ?float $b, string $order): int
    {
        // A group with no figure goes last either way.
        return $a === null || $b === null ? ($a === null) <=> ($b === null) : ($order === 'asc' ? $a <=> $b : $b <=> $a);
    }

    /**
     * Each figure at each point, for the groups drawn and, under '', for everything the query covers.
     *
     * @param  list<string>  $columns
     * @param  list<array{0: Field, 1: Condition}>  $later
     * @param  list<Measure>  $measures
     * @param  array<string, array{names: list<string|null>, values: list<float|null>, points: list<list<float|null>>}>|null  $drawn
     * @param  array<string, array<string, true>>  $keys
     * @return array<string, list<list<float|null>>>
     */
    private function points(Source $source, Query $query, Window $window, Builder $rows, array $columns, array $later, array $measures, ?array $drawn, array $keys): array
    {
        $parts = [];
        if ($drawn !== null && $drawn !== []) {
            $wanted = array_filter($keys, fn (array $groups) => array_intersect_key($groups, $drawn) !== []);
            $some = clone $rows;
            foreach ($columns as $i => $column) {
                $values = array_unique(array_map(fn (string $key) => explode("\x1f", $key)[$i], array_map(strval(...), array_keys($wanted))));
                $named = array_values(array_filter($values, fn (string $value) => $value !== "\0"));
                // Past this many a list is slower than reading the rest and leaving it.
                if (count($values) <= 1000) {
                    $some->where(function (Builder $q) use ($column, $named, $values): void {
                        $named !== [] && $q->whereIn($column, $named);
                        count($named) < count($values) && $q->orWhereNull($column);
                    });
                }
            }
            foreach ($this->grouped($source, $some, $columns, $measures, $window, self::MOST_POINTS) as $row) {
                foreach (array_keys(array_intersect_key($keys[self::key($this->raw($columns, $row))] ?? [], $drawn)) as $group) {
                    $at = $source->second($row['point']);
                    $parts[$group][$at] = $this->join($parts[$group][$at] ?? [], $row);
                }
            }
        }
        // The whole, for a chart with no split and for the line of everything else.
        if ($drawn === null || ($drawn !== [] && $measures[0]->adds)) {
            $needed = array_values(array_unique(array_map(fn (array $one) => $one[0]->column, $later)));
            foreach ($this->grouped($source, $rows, $needed, $measures, $window, self::MOST_POINTS) as $row) {
                if ($this->passes($later, $needed, $row)) {
                    $at = $source->second($row['point']);
                    $parts[''][$at] = $this->join($parts[''][$at] ?? [], $row);
                }
            }
        }

        $points = [];
        foreach ($parts as $group => $over) {
            $each = array_map(fn (int $at) => $this->values($measures, $over[$at] ?? [], $window->covers($at)), $window->points());
            $points[$group] = array_map(fn (int $i) => array_column($each, $i), array_keys($measures));
        }

        return $points;
    }

    /**
     * How many fell in each step of time, at each point: the steps are the groups.
     *
     * @param  Answer  $answer
     * @param  list<string>  $columns
     * @param  list<array{0: Field, 1: Condition}>  $later
     * @param  Parts  $all
     * @return Answer
     */
    private function spread(array $answer, Source $source, Window $window, Measure $measure, ?Builder $rows, array $columns, array $later, array $all): array
    {
        $needed = array_values(array_unique(array_map(fn (array $one) => $one[0]->column, $later)));
        $over = [];
        foreach ($rows === null ? [] : $this->grouped($source, $rows, $needed, [$measure], $window, self::MOST_POINTS) as $row) {
            if ($this->passes($later, $needed, $row)) {
                $at = $source->second($row['point']);
                $over[$at] = $this->join($over[$at] ?? [], $row);
            }
        }
        $answer['groups'] = [];
        foreach ($measure->spread ?? [] as $i => $name) {
            $alias = $this->aliases[$measure->parts[$i][1].' '.$measure->parts[$i][0]];
            $answer['groups'][] = ['names' => [$name], 'values' => [$all[$alias] ?? 0.0], 'points' => [array_map(fn (int $at) => $over[$at][$alias] ?? 0.0, $window->points())]];
        }

        return [...$answer, 'by' => [], 'more' => 0];
    }

    /**
     * With a limit on how long the database may take, so one question can't hold everything else up.
     *
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    public function limited(Connection $db, \Closure $work): mixed
    {
        $ms = $this->seconds * 1000;

        return match ($db->getDriverName()) {
            'pgsql' => $db->transaction(function () use ($db, $ms, $work): mixed {
                $db->statement("set local statement_timeout = {$ms}");
                // Postgres compiles a question it guesses is big, which here takes seconds longer than answering it. Before Postgres 11 there's no such setting.
                $db->select("select set_config(name, 'off', true) from pg_settings where name = 'jit'");
                $answer = $work();
                $db->statement('set local statement_timeout = default');

                return $answer;
            }),
            'mysql' => $this->during($db, "set session max_execution_time = {$ms}", 'set session max_execution_time = default', $work),
            'mariadb' => $this->during($db, 'set session max_statement_time = '.$this->seconds, 'set session max_statement_time = default', $work),
            default => $work(),
        };
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    private function during(Connection $db, string $before, string $after, \Closure $work): mixed
    {
        rescue(fn () => $db->statement($before), report: false);
        try {
            return $work();
        } finally {
            rescue(fn () => $db->statement($after), report: false);
        }
    }

    private static function tooSlow(PDOException $e): bool
    {
        return $e->getCode() === '57014' || in_array((int) ($e->errorInfo[1] ?? 0), [3024, 1969], true);
    }
}
