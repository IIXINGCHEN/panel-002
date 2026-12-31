<?php

namespace App\Support\Explore;

/**
 * A question for Explore: which readings, which figures of them, which rows
 * count and how they're split. The same thing is behind a chart on a
 * dashboard and an alert. When it's asked about is separate (Window), so a
 * dashboard can move every chart at once.
 *
 * @phpstan-type Condition array{field: string, op: string, value: string|float|int|bool|list<string|float|int>}
 * @phpstan-type Shape array{source: string, show: list<string>, where: list<Condition>, by: list<string>, order: 'desc'|'asc', limit: int}
 */
final readonly class Query
{
    /** @var array<string, list<string>> */
    public const array OPS = [
        'text' => ['==', '!=', 'contains', '!contains'],
        'number' => ['==', '!=', '>', '>=', '<', '<='],
        'flag' => ['=='],
    ];

    public const int FIGURES = 4;

    public const int CONDITIONS = 10;

    public const int SPLITS = 3;

    public const int MOST = 100;

    public const int USUAL = 10;

    /** @var list<string> */
    private const array TIME = ['time', 'timestamp', 'minute', 'hour', 'day', 'date'];

    /**
     * @param  list<string>  $show
     * @param  list<Condition>  $where
     * @param  list<string>  $by
     * @param  'desc'|'asc'  $order  by the first figure
     */
    private function __construct(public string $source, public array $show, public array $where, public array $by, public string $order, public int $limit) {}

    /** @param  array<mixed>  $input */
    public static function from(array $input, Scope $scope): self
    {
        $text = fn (mixed $value) => is_string($value) ? trim($value) : '';
        $list = fn (mixed $value) => is_array($value) ? array_values($value) : [];
        $source = Sources::make($text($input['source'] ?? null), $scope);

        $show = array_values(array_unique(array_filter(array_map($text, $list($input['show'] ?? null)))));
        // Every chart is over time as it is, so splitting by it says nothing more.
        $by = array_values(array_unique(array_filter(array_map($text, $list($input['by'] ?? null)), fn (string $key) => $key !== '' && (! in_array(strtolower($key), self::TIME, true) || $source->field($key) !== null))));
        $where = [];
        foreach ($list($input['where'] ?? null) as $one) {
            $where[] = self::condition(is_array($one) ? $one : [], $source);
        }
        $query = new self(
            $source::KEY, $show ?: [$source->first()], $where, $by,
            ($input['order'] ?? 'desc') === 'asc' ? 'asc' : 'desc',
            max(1, min(self::MOST, (int) (is_numeric($input['limit'] ?? null) ? $input['limit'] : self::USUAL))),
        );
        if (count($query->show) > self::FIGURES) {
            throw new ExploreError('Show up to '.self::FIGURES.' figures at once.');
        }
        if (count($query->where) > self::CONDITIONS) {
            throw new ExploreError('Use up to '.self::CONDITIONS.' filters.');
        }
        if (count($query->by) > self::SPLITS) {
            throw new ExploreError('Split by up to '.self::SPLITS.' fields.');
        }
        foreach ($query->show as $key) {
            $measure = $source->measure($key, $query) ?? throw new ExploreError(self::unknown($key, array_keys($source->measures()), "There’s no figure “{$key}” in ".$source::KEY.'.'));
            if ($measure->spread !== null && count($query->show) > 1) {
                throw new ExploreError("Show {$key} on its own.");
            }
        }
        foreach ($query->by as $key) {
            $field = self::field($key, $source);
            if ($field->filterOnly) {
                throw new ExploreError("You can filter by {$key}, but not split by it.");
            }
        }

        return $query;
    }

    private static function field(string $key, Source $source): Field
    {
        return $source->field($key) ?? throw new ExploreError(self::unknown($key, array_keys($source->fields()), "There’s no field “{$key}” in ".$source::KEY.'.'));
    }

    /**
     * @param  array<mixed>  $one
     * @return Condition
     */
    private static function condition(array $one, Source $source): array
    {
        $field = self::field(is_string($one['field'] ?? null) ? trim($one['field']) : '', $source);
        $op = is_string($one['op'] ?? null) ? $one['op'] : '==';
        if (! in_array($op, $field->ops(), true)) {
            throw new ExploreError("{$field->key} can be ".implode(', ', $field->ops()).", not {$op}.");
        }
        $value = $one['value'] ?? '';
        if (is_array($value)) {
            $values = array_values(array_map(fn (mixed $v) => self::value($v, $field), array_slice($value, 0, 50)));
            if ($values === [] || ! in_array($op, ['==', '!='], true) || $field->kind === 'flag') {
                throw new ExploreError("Give {$field->key} one value.");
            }
            /** @var list<string|float|int> $values */
            $value = count($values) === 1 ? $values[0] : $values;
        } else {
            $value = self::value($value, $field);
        }

        return ['field' => $field->key, 'op' => $op, 'value' => $value];
    }

    private static function value(mixed $value, Field $field): string|float|int|bool
    {
        if ($field->kind === 'flag') {
            return filter_var($value, FILTER_VALIDATE_BOOL);
        }
        if (! is_scalar($value)) {
            throw new ExploreError("{$field->key} needs a value.");
        }
        if ($field->kind === 'number') {
            if (! is_numeric($value)) {
                throw new ExploreError("{$field->key} needs a number.");
            }

            return $value + 0;
        }

        return mb_substr((string) $value, 0, 300);
    }

    /** @param  list<string>  $options */
    public static function unknown(string $key, array $options, string $message): string
    {
        $best = null;
        foreach ($options as $option) {
            $distance = levenshtein(mb_strtolower($key), $option);
            if ($distance <= max(2, intdiv(strlen($option), 3)) && ($best === null || $distance < $best[0])) {
                $best = [$distance, $option];
            }
        }

        return $best === null ? $message.' There’s '.implode(', ', array_slice($options, 0, 24)).'.' : "{$message} Did you mean {$best[1]}?";
    }

    /**
     * The same question about fewer rows.
     *
     * @param  list<Condition>  $conditions
     */
    public function and(array $conditions): self
    {
        return new self($this->source, $this->show, [...$this->where, ...$conditions], $this->by, $this->order, $this->limit);
    }

    /** @param  list<string>  $by */
    public function splitBy(array $by, int $limit): self
    {
        return new self($this->source, $this->show, $this->where, $by, $this->order, $limit);
    }

    /** One figure over everything it covers, with no split. */
    public function only(string $figure): self
    {
        return new self($this->source, [$figure], $this->where, [], $this->order, $this->limit);
    }

    /** What a field has to be, when the question is about one of them. */
    public function is(string $field): ?string
    {
        foreach ($this->where as $condition) {
            if ($condition['field'] === $field && $condition['op'] === '==' && ! is_array($condition['value'])) {
                return (string) $condition['value'];
            }
        }

        return null;
    }

    /** @return Shape */
    public function toArray(): array
    {
        return ['source' => $this->source, 'show' => $this->show, 'where' => $this->where, 'by' => $this->by, 'order' => $this->order, 'limit' => $this->limit];
    }
}
