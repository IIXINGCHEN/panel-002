<?php

namespace App\Support\Explore;

/**
 * Finds the part of a line that isn't like the rest: where it starts, where
 * it ends and how far off it is. Only arithmetic, on figures already worked
 * out, so it says the same thing every time it's asked.
 */
final class Stretch
{
    /** How many times its usual wobble a line has to move by. */
    private const float SCORE = 5.0;

    /** How much of what's usual it has to move by. */
    private const float SHARE = .2;

    /** A straight line this good a fit is a climb or a fall, not a jump. */
    private const float FIT = .85;

    /**
     * The stretch of points furthest from what's usual, when it's far enough to matter.
     *
     * @param  list<float|null>  $now
     * @param  list<float|null>|null  $usual  the same points on an ordinary day; without it, the line's own middle
     * @param  bool  $counts  a count of things, which wobbles by itself when there are few
     * @param  float  $least  how sure to be
     * @return array{from: int, to: int, score: float}|null the first and last point
     */
    public static function find(array $now, ?array $usual, bool $counts, float $least = self::SCORE): ?array
    {
        $known = array_filter($now, fn (?float $value) => $value !== null);
        if (count($known) < 4) {
            return null;
        }
        $middle = self::median(array_values($known));
        $off = [];
        foreach ($now as $i => $value) {
            $wanted = $usual === null ? $middle : ($usual[$i] ?? null);
            $off[$i] = $value === null || $wanted === null ? null : $value - $wanted;
        }
        $wobble = self::wobble($off, abs($middle), $counts);

        $sums = [0.0];
        $counted = [0];
        foreach ($off as $value) {
            $sums[] = end($sums) + ($value ?? 0);
            $counted[] = end($counted) + ($value === null ? 0 : 1);
        }
        $best = null;
        for ($from = 0, $last = count($now); $from < $last; $from++) {
            if ($off[$from] === null) {
                continue;
            }
            for ($to = $from; $to < $last; $to++) {
                $points = $counted[$to + 1] - $counted[$from];
                if ($off[$to] === null || $points === 0) {
                    continue;
                }
                $score = abs($sums[$to + 1] - $sums[$from]) / ($wobble * sqrt($points));
                if ($best === null || $score > $best['score'] + 1e-9) {
                    $best = ['from' => $from, 'to' => $to, 'score' => $score];
                }
            }
        }
        if ($best === null || $best['score'] < $least) {
            return null;
        }

        return $usual === null ? self::later($best, count($now)) : $best;
    }

    /**
     * A line that changed level and stayed there: against its own middle, the
     * shorter part looks odd, and that can be what came before the change.
     *
     * @param  array{from: int, to: int, score: float}  $best
     * @return array{from: int, to: int, score: float}
     */
    private static function later(array $best, int $points): array
    {
        return $best['from'] <= 1 && $best['to'] < $points - 2 ? [...$best, 'from' => $best['to'] + 1, 'to' => $points - 1] : $best;
    }

    /** Whether the difference is one worth telling anyone about. */
    public static function matters(?float $now, ?float $usual, string $unit, string $figure = ''): bool
    {
        if ($now === null || $usual === null) {
            return false;
        }
        $change = abs($now - $usual);
        $least = match ($unit) {
            'percent' => in_array($figure, ['error_rate()', 'uptime()'], true) ? .5 : 2.0,
            'ms' => 5.0,
            'count' => 5.0,
            'per_minute' => .2,
            'bytes' => 1024 ** 2 * 5,
            'bytes_per_second' => 1024 * 10,
            default => 0.0,
        };

        return $change > 0 && $change >= $least && $change >= abs($usual) * self::SHARE;
    }

    /**
     * Whether what was odd was the ordinary day: today's line hardly moves
     * there, and the one it's held against does.
     *
     * @param  list<float|null>  $now
     * @param  list<float|null>  $usual
     */
    public static function wasTheOther(array $now, array $usual, int $from, int $to): bool
    {
        $moved = function (array $line) use ($from, $to): ?float {
            $near = max(3, $to - $from + 1);
            $inside = self::mean(array_slice($line, $from, $to - $from + 1));
            $around = self::mean([...array_slice($line, max(0, $from - $near), min($near, $from)), ...array_slice($line, $to + 1, $near)]);

            return $inside === null || $around === null ? null : abs($inside - $around);
        };
        $today = $moved($now);
        $then = $moved($usual);

        return $today !== null && $then !== null && $then > 0 && $today < $then * .7;
    }

    /**
     * A line that climbs or falls the whole way, like a disk filling up.
     *
     * @param  list<float|null>  $now
     * @param  list<int>  $at  when each point is, in seconds
     * @return array{from: float, to: float, perDay: float}|null
     */
    public static function climb(array $now, array $at): ?array
    {
        $x = [];
        $y = [];
        foreach ($now as $i => $value) {
            if ($value !== null) {
                $x[] = (float) $at[$i];
                $y[] = $value;
            }
        }
        if (count($x) < 12 || ($meanX = self::mean($x)) === null || ($meanY = self::mean($y)) === null) {
            return null;
        }
        $xy = $xx = $yy = 0.0;
        foreach ($x as $i => $one) {
            $xy += ($one - $meanX) * ($y[$i] - $meanY);
            $xx += ($one - $meanX) ** 2;
            $yy += ($y[$i] - $meanY) ** 2;
        }
        if ($xx <= 0.0 || $yy <= 0.0 || $xy ** 2 / ($xx * $yy) < self::FIT) {
            return null;
        }
        $slope = $xy / $xx;
        $first = $meanY + $slope * ($x[0] - $meanX);
        $last = $meanY + $slope * ($x[count($x) - 1] - $meanX);

        return abs($last - $first) < abs($meanY) * .05 ? null : ['from' => $first, 'to' => $last, 'perDay' => $slope * 86400];
    }

    /**
     * How much a line moves from one point to the next when nothing is going on.
     *
     * @param  array<int, float|null>  $off
     */
    private static function wobble(array $off, float $level, bool $counts): float
    {
        $steps = [];
        $was = null;
        foreach ($off as $value) {
            if ($value !== null) {
                $was !== null && $steps[] = abs($value - $was);
                $was = $value;
            }
        }
        $usual = $steps === [] ? 0.0 : self::median($steps) * 1.4826 / M_SQRT2;

        return max($usual, $level * .03, $counts ? sqrt($level + 1) : 0.0, 1e-6);
    }

    /** @param  list<float>  $values */
    private static function median(array $values): float
    {
        sort($values);
        $half = intdiv(count($values), 2);

        return count($values) % 2 === 1 ? $values[$half] : ($values[$half - 1] + $values[$half]) / 2;
    }

    /** @param  array<int, float|null>  $values */
    private static function mean(array $values): ?float
    {
        $known = array_filter($values, fn (?float $value) => $value !== null);

        return $known === [] ? null : array_sum($known) / count($known);
    }
}
