<?php

namespace App\Support\Otel;

use App\Support\Explore\Sql;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Joins readings into longer steps once they're a few days old: a month of
 * them takes a third of the room, and a chart of it is quicker to work out.
 * Everything in them is a sum, a lowest or a highest, so no figure changes.
 *
 * @phpstan-type Table array{days: int, step: int, by: list<string>, sums: list<string>, lowest: list<string>, highest: list<string>}
 */
final class OldReadings
{
    private const int HOUR = 3600;

    /** Hours looked back over, for when this hasn't run for a while. */
    private const int HOURS = 48;

    /** @return array<string, Table> after how many days each table's are joined, and how long a step is then */
    private static function tables(): array
    {
        $counted = fn (string $number, string ...$by) => ['days' => 7, 'step' => self::HOUR, 'by' => ['workspace_id', 'machine_id', ...array_values($by)], 'sums' => [$number, 'errors', 'total_ms', ...TraceIngest::buckets()], 'lowest' => [], 'highest' => []];

        return [
            'otel_requests' => $counted('requests', 'service', 'route', 'status'),
            'otel_calls' => $counted('calls', 'service', 'kind', 'target', 'name', 'hash'),
            'otel_points' => ['days' => 2, 'step' => 300, 'by' => ['series_id'], 'sums' => ['n', 'total'], 'lowest' => ['lowest'], 'highest' => ['highest']],
        ];
    }

    /** The shortest step a chart starting then can have. */
    public static function step(string $table, int $from, int $newest): int
    {
        $about = self::tables()[$table];

        return $from < self::until($about) ? $about['step'] : $newest;
    }

    public static function join(): int
    {
        $joined = 0;
        foreach (self::tables() as $table => $about) {
            $until = self::until($about);
            for ($hour = $until - self::HOURS * self::HOUR; $hour < $until; $hour += self::HOUR) {
                $rows = fn (): Builder => DB::table($table)->where('at', '>=', $hour)->where('at', '<', $hour + self::HOUR);
                if (! $rows()->whereRaw('at % ? <> 0', [$about['step']])->exists()) {
                    continue;
                }
                // A machine (or some metrics) at a time, so only a little is held at once.
                $one = $table === 'otel_points' ? 'series_id' : 'machine_id';
                foreach ($rows()->distinct()->orderBy($one)->pluck($one)->chunk($one === 'series_id' ? 100 : 1) as $ids) {
                    $joined += self::hour($table, $about, fn () => $rows()->whereIn($one, $ids->all()));
                }
            }
        }

        return $joined;
    }

    /**
     * @param  Table  $about
     * @param  \Closure(): Builder  $rows
     */
    private static function hour(string $table, array $about, \Closure $rows): int
    {
        return DB::transaction(function () use ($table, $about, $rows): int {
            $at = "at - at % {$about['step']}";
            $query = $rows()->select($about['by'])->addSelect(new Sql("{$at} as point"));
            foreach (['sum' => $about['sums'], 'min' => $about['lowest'], 'max' => $about['highest']] as $how => $columns) {
                foreach ($columns as $column) {
                    $query->addSelect(new Sql("{$how}({$column}) as {$column}"));
                }
            }
            $joined = $query->groupBy($about['by'])->groupBy(new Sql($at))->get()->map(function (object $row): array {
                $row = (array) $row;
                $row['at'] = $row['point'];
                unset($row['point']);

                return $row;
            });
            $gone = $rows()->delete();
            foreach ($joined->chunk(200) as $chunk) {
                DB::table($table)->insert(array_values($chunk->all()));
            }

            return $gone - $joined->count();
        });
    }

    /** @param  Table  $about  what's from before this has been joined */
    private static function until(array $about): int
    {
        $then = now()->subDays($about['days'])->getTimestamp();

        return $then - $then % self::HOUR;
    }
}
