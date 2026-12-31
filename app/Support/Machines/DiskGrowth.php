<?php

namespace App\Support\Machines;

use App\Models\Machine;
use App\Models\MachineSample;

/** How fast a machine's main disk is filling up, from the readings it sends anyway. */
final class DiskGrowth
{
    private const int DAYS = 14;

    /** Fewer days than this say nothing about the ones ahead. */
    private const int AT_LEAST = 4;

    private const int DAY = 86400;

    /**
     * Null when it isn't clearly filling up: readings are whole percents, so
     * one point either way is noise.
     *
     * @return array{bytes: int, days: int, fullInDays: int|null}|null
     */
    public static function for(Machine $machine, string $mount): ?array
    {
        $disk = $machine->volumes()[0] ?? null;
        // disk_percent is the fullest disk's, so only that one's is known.
        if ($disk === null || $disk['mount'] !== $mount || (int) floor($disk['used'] / $disk['total'] * 100) !== $machine->fullestDisk()) {
            return null;
        }

        $days = MachineSample::query()
            ->where('machine_id', $machine->id)
            ->where('ts', '>=', now()->getTimestamp() - self::DAYS * self::DAY)
            ->whereNotNull('disk_percent')
            ->selectRaw('ts - (ts % ?) as day, avg(disk_percent) as percent', [self::DAY])
            ->groupBy('day')
            ->orderBy('day')
            ->get()
            ->map(fn (MachineSample $row) => [(int) $row->getAttribute('day'), (float) $row->getAttribute('percent')])
            ->all();

        // A clean-up starts the count again.
        $from = 0;
        for ($i = 1; $i < count($days); $i++) {
            if ($days[$i][1] < $days[$i - 1][1] - 2) {
                $from = $i;
            }
        }
        $days = array_slice($days, $from);
        if (count($days) < self::AT_LEAST) {
            return null;
        }

        [$first, $last] = [$days[0], $days[count($days) - 1]];
        $span = (int) round(($last[0] - $first[0]) / self::DAY);
        $points = $last[1] - $first[1];
        if ($points < 2 || $span < 1) {
            return null;
        }
        $full = (int) ceil((100 - $last[1]) / ($points / $span));

        return ['bytes' => (int) ($disk['total'] * $points / 100), 'days' => $span, 'fullInDays' => $full <= 90 ? max(1, $full) : null];
    }
}
