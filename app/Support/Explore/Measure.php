<?php

namespace App\Support\Explore;

use App\Support\Otel\TraceReport;
use Closure;

/**
 * A figure a source can give: how many, how long, how full. It's put
 * together from parts the database adds up, each of which can be joined
 * across rows (added, or the highest or lowest kept), so rows can be put in
 * groups the database knows nothing about and still come out right.
 */
final class Measure
{
    /** @var array<string, float> what p50 to p99 mean */
    private const array PERCENTILES = ['p50' => .5, 'p75' => .75, 'p90' => .9, 'p95' => .95, 'p99' => .99];

    /**
     * @param  list<array{0: string, 1: 'sum'|'max'|'min'}>  $parts
     * @param  Closure(list<float|null>, int): ?float  $finish  the parts and how many seconds they cover
     * @param  string|null  $of  what it's a figure of, when a source has several figures of the same thing
     * @param  bool  $adds  whether the groups' figures add up to the whole, so they can be stacked
     * @param  list<string>|null  $spread  the names of the steps, for a figure that is a spread over them
     * @param  bool  $grows  whether it's higher simply for covering longer, like a count
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $unit,
        public readonly array $parts,
        public readonly Closure $finish,
        public readonly ?string $of = null,
        public readonly bool $adds = false,
        public readonly ?array $spread = null,
        public readonly bool $grows = false,
    ) {}

    public static function sum(string $key, string $label, string $sql, string $unit = 'count', ?string $of = null): self
    {
        return new self($key, $label, $unit, [["sum({$sql})", 'sum']], fn (array $p) => $p[0] ?? 0.0, $of, adds: true, grows: true);
    }

    public static function perMinute(string $key, string $label, string $sql, ?string $of = null): self
    {
        return new self($key, $label, 'per_minute', [["sum({$sql})", 'sum']], fn (array $p, int $seconds) => $seconds > 0 ? ($p[0] ?? 0) / ($seconds / 60) : null, $of, adds: true);
    }

    public static function perSecond(string $key, string $label, string $sql, string $unit, ?string $of = null): self
    {
        return new self($key, $label, $unit, [["sum({$sql})", 'sum']], fn (array $p, int $seconds) => $seconds > 0 && $p[0] !== null ? $p[0] / $seconds : null, $of, adds: true);
    }

    /** One part of another, as a percentage. */
    public static function share(string $key, string $label, string $part, string $whole, ?string $of = null): self
    {
        return new self($key, $label, 'percent', [["sum({$part})", 'sum'], ["sum({$whole})", 'sum']], fn (array $p) => ($p[1] ?? 0) > 0 ? $p[0] / $p[1] * 100 : null, $of);
    }

    /** @param  string  $weight  how many readings are in the sum, as SQL */
    public static function average(string $key, string $label, string $sum, string $weight, string $unit, ?string $of = null): self
    {
        return new self($key, $label, $unit, [["sum({$sum})", 'sum'], ["sum({$weight})", 'sum']], fn (array $p) => ($p[1] ?? 0) > 0 && $p[0] !== null ? $p[0] / $p[1] : null, $of);
    }

    public static function highest(string $key, string $label, string $sql, string $unit, ?string $of = null): self
    {
        return new self($key, $label, $unit, [["max({$sql})", 'max']], fn (array $p) => $p[0], $of);
    }

    public static function lowest(string $key, string $label, string $sql, string $unit, ?string $of = null): self
    {
        return new self($key, $label, $unit, [["min({$sql})", 'min']], fn (array $p) => $p[0], $of);
    }

    /** Several readings taken at once, added up: the memory of every container an app has. */
    public static function together(string $key, string $label, string $sql, string $at, string $unit, ?string $of = null): self
    {
        return new self($key, $label, $unit, [["sum({$sql})", 'sum'], ["count(distinct {$at})", 'max']], fn (array $p) => ($p[1] ?? 0) > 0 && $p[0] !== null ? $p[0] / $p[1] : null, $of, adds: true);
    }

    /**
     * The average and the percentiles of a length of time, and how it's spread.
     *
     * @param  list<string>  $steps  how many fell in each step, as SQL
     * @param  list<int>  $limits  the top of each step but the last, in ms
     * @return list<self>
     */
    public static function times(array $steps, array $limits, string $sum, string $count, string $of = 'Duration', string $name = 'duration'): array
    {
        $parts = array_map(fn (string $sql) => ["sum({$sql})", 'sum'], $steps);
        $figures = [self::average("avg({$name})", 'average', $sum, $count, 'ms', $of)];
        foreach (self::PERCENTILES as $key => $share) {
            $figures[] = new self("{$key}({$name})", $key, 'ms', $parts, fn (array $p) => TraceReport::percentile(array_map(intval(...), $p), $share, $limits), $of);
        }
        $names = array_map(fn (int $ms) => (string) $ms, $limits);
        $figures[] = new self("spread({$name})", 'spread', 'count', $parts, fn (array $p) => array_sum($p), $of, spread: [...$names, '+']);

        return $figures;
    }

    /**
     * The steps of a length of time that's there row by row.
     *
     * @param  list<int>  $limits
     * @return list<string>
     */
    public static function steps(string $ms, array $limits): array
    {
        $steps = [];
        foreach ($limits as $i => $limit) {
            $steps[] = $i === 0 ? "case when {$ms} <= {$limit} then 1 else 0 end" : "case when {$ms} > {$limits[$i - 1]} and {$ms} <= {$limit} then 1 else 0 end";
        }
        $steps[] = "case when {$ms} > ".$limits[count($limits) - 1].' then 1 else 0 end';

        return $steps;
    }

    /** @return array{key: string, label: string, of: string|null, unit: string, adds: bool, spread: bool} */
    public function toArray(): array
    {
        return ['key' => $this->key, 'label' => $this->label, 'of' => $this->of, 'unit' => $this->unit, 'adds' => $this->adds, 'spread' => $this->spread !== null];
    }
}
