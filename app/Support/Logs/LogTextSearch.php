<?php

namespace App\Support\Logs;

use App\Models\LogEntry;
use Closure;
use Illuminate\Support\Collection;

/**
 * Text and level can't use an index, so matching lines are found by reading them. Reading every
 * line a busy machine kept took minutes and pushed everything else out of the database's memory.
 * This reads the newest first, a slice of ids at a time, growing while it finds nothing, and stops
 * once it has enough or has spent its time, saying where it stopped so the search can go on.
 */
final class LogTextSearch
{
    private const FIRST_SLICE = 50_000;

    private const MAX_SLICE = 2_000_000;

    /**
     * @param  Closure(int, int, int): Collection<int, LogEntry>  $slice  up to the given number of the newest matching lines with lower <= id < upper
     * @return array{0: Collection<int, LogEntry>, 1: int|null} the newest matches first, and the id the search got back to when it stopped early
     */
    public static function newest(string $connection, Closure $slice, int $limit, ?int $before = null, int $floor = 0): array
    {
        $upper = $before ?? (int) LogEntry::on($connection)->max('id') + 1;
        $size = self::FIRST_SLICE;
        $found = collect();
        $started = hrtime(true);

        while ($upper > $floor) {
            $lower = max($floor, $upper - $size);
            $need = $limit - $found->count();
            $found = $found->concat($slice($lower, $upper, $need)->sortByDesc('id')->take($need)->values());
            $upper = $lower;

            if ($found->count() >= $limit) {
                break;
            }
            if ($upper > $floor && (hrtime(true) - $started) / 1_000_000 >= self::budgetMs()) {
                return [$found->values(), $upper];
            }
            $size = min(self::MAX_SLICE, $size * 2);
        }

        return [$found->values(), null];
    }

    public static function budgetMs(): int
    {
        return (int) config('serveros.log_search_budget_ms', 2500);
    }

    /**
     * The id of the first line logged at or after a time, a little early for lines that came in
     * late, or null when none has been since.
     */
    public static function floor(string $connection, int $sinceMs): ?int
    {
        $id = LogEntry::on($connection)->where('logged_at', '>=', $sinceMs)->orderBy('logged_at')->value('id');

        return $id === null ? null : max(0, (int) $id - self::FIRST_SLICE);
    }

    /**
     * The id past the last line logged before a time, a little late for lines that came in
     * late, or null when nothing has been logged since.
     */
    public static function ceiling(string $connection, int $untilMs): ?int
    {
        $id = LogEntry::on($connection)->where('logged_at', '>=', $untilMs)->orderBy('logged_at')->value('id');

        return $id === null ? null : (int) $id + self::FIRST_SLICE;
    }
}
