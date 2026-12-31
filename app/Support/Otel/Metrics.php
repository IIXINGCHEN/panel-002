<?php

namespace App\Support\Otel;

use App\Models\OtelSeries;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the metrics a workspace sends of its own: one series for each metric
 * and set of labels, and a reading a minute for each series.
 *
 * @phpstan-type Reading array{service: string, name: string, kind: string, unit: string, description: string, labels: array<string, string>, at: int, n: int, total: float, lowest: float|null, highest: float|null}
 */
final class Metrics
{
    private const int LABELS = 10;

    private const int STEP = 60;

    /**
     * @param  list<Reading>  $readings
     * @return int how many were left out, because the workspace has all the series it may
     */
    public static function keep(int $workspaceId, ?int $machineId, array $readings): int
    {
        $wanted = [];
        $points = [];
        foreach ($readings as $reading) {
            $labels = array_slice($reading['labels'], 0, self::LABELS, true);
            ksort($labels);
            $hash = hash('xxh128', serialize([$machineId, $reading['service'], $reading['name'], $labels]));
            $wanted[$hash] ??= [
                'workspace_id' => $workspaceId, 'machine_id' => $machineId, 'service' => $reading['service'], 'name' => $reading['name'], 'kind' => $reading['kind'],
                'unit' => $reading['unit'], 'description' => $reading['description'] ?: null, 'labels' => $labels === [] ? null : json_encode($labels, JSON_UNESCAPED_UNICODE), 'hash' => $hash, 'seen_at' => now(),
            ];
            $at = $reading['at'] - $reading['at'] % self::STEP;
            $was = $points[$hash][$at] ?? null;
            $points[$hash][$at] = $was === null
                ? ['n' => $reading['n'], 'total' => $reading['total'], 'lowest' => $reading['lowest'], 'highest' => $reading['highest']]
                : ['n' => $was['n'] + $reading['n'], 'total' => $was['total'] + $reading['total'], 'lowest' => self::end('min', $was['lowest'], $reading['lowest']), 'highest' => self::end('max', $was['highest'], $reading['highest'])];
        }
        $ids = self::series($workspaceId, $wanted);

        DB::transaction(function () use ($points, $ids): void {
            $rows = [];
            foreach ($points as $hash => $list) {
                foreach (isset($ids[$hash]) ? $list : [] as $at => $point) {
                    $rows[] = ['series_id' => $ids[$hash], 'at' => $at, ...$point];
                }
            }
            foreach (array_chunk($rows, 200) as $chunk) {
                $was = DB::table('otel_points')->whereIn('series_id', array_unique(array_column($chunk, 'series_id')))->whereIn('at', array_unique(array_column($chunk, 'at')))
                    ->lockForUpdate()->get()->keyBy(fn (object $row) => $row->series_id.':'.$row->at);
                DB::table('otel_points')->upsert(array_map(function (array $row) use ($was): array {
                    $old = $was->get($row['series_id'].':'.$row['at']);

                    return $old === null ? $row : [
                        ...$row, 'n' => $row['n'] + (int) $old->n, 'total' => $row['total'] + (float) $old->total,
                        'lowest' => self::end('min', $row['lowest'], $old->lowest), 'highest' => self::end('max', $row['highest'], $old->highest),
                    ];
                }, $chunk), ['series_id', 'at'], ['n', 'total', 'lowest', 'highest']);
            }
        });

        return count(array_diff_key($wanted, $ids));
    }

    /**
     * The series each reading belongs to, added when it's new and there's room.
     *
     * @param  array<string, array<string, mixed>>  $wanted
     * @return array<string, int> ids by hash
     */
    private static function series(int $workspaceId, array $wanted): array
    {
        $find = fn () => OtelSeries::query()->where('workspace_id', $workspaceId)->whereIn('hash', array_keys($wanted))->get(['id', 'hash', 'seen_at']);
        $have = $find();
        $new = array_diff_key($wanted, $have->pluck('id', 'hash')->all());
        if ($new !== []) {
            $room = max(0, (int) config('otel.metric_series') - OtelSeries::query()->where('workspace_id', $workspaceId)->count());
            foreach (array_chunk(array_slice(array_values($new), 0, $room), 100) as $chunk) {
                OtelSeries::query()->insertOrIgnore($chunk);
            }
            $have = $find();
        }
        $stale = $have->filter(fn (OtelSeries $series) => $series->seen_at === null || $series->seen_at->lt(now()->subHour()))->modelKeys();
        if ($stale !== []) {
            OtelSeries::query()->whereKey($stale)->update(['seen_at' => now()]);
        }

        return $have->pluck('id', 'hash')->all();
    }

    private static function end(string $which, mixed $a, mixed $b): ?float
    {
        return $a === null || $b === null ? ($a ?? $b) : (float) ($which === 'min' ? min((float) $a, (float) $b) : max((float) $a, (float) $b));
    }

    /** Drops readings past their days, and series nothing has sent for as long. */
    public static function prune(): void
    {
        $before = now()->subDays(max(1, (int) config('otel.metric_days')));
        $oldest = DB::table('otel_points')->min('at');
        // An hour at a time, so a busy table isn't held for long.
        while ($oldest !== null && $oldest < $before->getTimestamp()) {
            DB::table('otel_points')->where('at', '<', min((int) $oldest + 3600, $before->getTimestamp()))->delete();
            $oldest = DB::table('otel_points')->min('at');
        }
        OtelSeries::query()->where('seen_at', '<', $before)->delete();
    }
}
