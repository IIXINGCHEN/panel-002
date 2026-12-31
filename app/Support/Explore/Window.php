<?php

namespace App\Support\Explore;

/** The stretch of time a query covers, and how long each point on its chart does. */
final readonly class Window
{
    /** How long a point can cover, in seconds. */
    private const array STEPS = [60, 120, 300, 600, 900, 1800, 3600, 7200, 14400, 28800, 43200, 86400, 172800, 604800];

    private const int POINTS = 100;

    public const int LONGEST = 90 * 86400;

    private const array UNITS = ['m' => 60, 'h' => 3600, 'd' => 86400];

    /** @param  string|null  $range  how far back it goes, when it's up to now and not between two times */
    public function __construct(public int $from, public int $to, public int $step, public ?string $range = null) {}

    public static function seconds(string $range): ?int
    {
        if (preg_match('/^([1-9]\d{0,3})([mhd])$/', $range, $m) !== 1) {
            return null;
        }
        $seconds = (int) $m[1] * self::UNITS[$m[2]];

        return $seconds >= 300 && $seconds <= self::LONGEST ? $seconds : null;
    }

    /** The time up to now. */
    public static function last(string $range, int $smallest = 60): self
    {
        $back = self::seconds($range) ?? throw new ExploreError("“{$range}” isn’t a length of time. Use minutes, hours or days, from 5m to 90d.");
        $now = now()->getTimestamp();
        $step = self::step($back, $smallest);

        // The point now falls in, and as many before it as make up the range.
        return new self($now - $now % $step - $back + $step, $now + 1, $step, $range);
    }

    /** At least this long up to now, whatever the time is, for a check that runs every minute. */
    public static function sliding(int $seconds, int $smallest = 60): self
    {
        $now = now()->getTimestamp();
        $from = $now - $seconds;

        return new self($from - $from % $smallest, $now + 1, self::step($seconds, $smallest));
    }

    public static function between(int $from, int $to, int $smallest = 60): self
    {
        $to = min($to, now()->getTimestamp() + 1);
        if ($to - $from < 60 || $to - $from > self::LONGEST) {
            throw new ExploreError('Pick between a minute and 90 days.');
        }
        $step = self::step($to - $from, $smallest);

        return new self($from - $from % $step, $to, $step);
    }

    /** The same length of time, just before this one. */
    public function before(): self
    {
        return new self($this->from - ($this->to - $this->from), $this->from, $this->step);
    }

    private static function step(int $length, int $smallest): int
    {
        foreach (self::STEPS as $step) {
            if ($step >= $smallest && $length / $step <= self::POINTS) {
                return $step;
            }
        }

        return 604800;
    }

    public function length(): int
    {
        return $this->to - $this->from;
    }

    /** @return list<int> when each point starts */
    public function points(): array
    {
        // One point when it's shorter than a step, which range() won't do.
        return $this->to - 1 - $this->from < $this->step ? [$this->from] : range($this->from, $this->to - 1, $this->step);
    }

    /** How much of a point's time there has been: the newest is still going. */
    public function covers(int $point): int
    {
        return max(1, min($this->step, $this->to - $point));
    }
}
