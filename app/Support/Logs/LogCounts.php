<?php

namespace App\Support\Logs;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class LogCounts
{
    public const MINUTE = 60_000;

    public const HOUR = 3_600_000;

    /** Each roll-up sums this many finished hours again, for lines that come in late. */
    private const REDO_HOURS = 3;

    /** The newest hour the roll-up has summed up to, even when no lines came in since. */
    private const ROLLED_UNTIL = 'log-counts:rolled-until';

    /** @var array<string, bool> */
    private static array $keepsHours = [];

    private const BUCKETS = [1, 2, 5, 10, 15, 30, 60, 120, 180, 360, 720, 1440];

    private const MAX_BARS = 90;

    /** @param  list<array{machine_id: int, service: string, logged_at: int, level: string}>  $rows */
    public static function add(array $rows, ?string $connection = null): void
    {
        $counts = [];
        foreach ($rows as $row) {
            $minute = $row['logged_at'] - ($row['logged_at'] % self::MINUTE);
            $key = $row['machine_id'].'|'.$minute.'|'.$row['service'].'|'.$row['level'];
            $counts[$key] ??= [$row['machine_id'], $minute, $row['service'], $row['level'], 0];
            $counts[$key][4]++;
        }

        $db = DB::connection($connection ?? LogStore::ours());
        foreach (array_chunk(array_values($counts), 200) as $chunk) {
            $db->statement(
                'insert into log_counts (machine_id, minute, service, level, n) values '
                .implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?, ?)'))
                .(self::mysql($db)
                    ? ' on duplicate key update n = log_counts.n + values(n)'
                    : ' on conflict (machine_id, minute, service, level) do update set n = log_counts.n + excluded.n'),
                array_merge(...$chunk),
            );
        }

        // Lines older than the roll-up sums again change an hour that's already summed.
        $resum = self::currentHour() - self::REDO_HOURS * self::HOUR;
        if ($rows !== [] && min(array_column($rows, 'logged_at')) < $resum) {
            self::resum(array_values(array_filter($rows, fn (array $row) => $row['logged_at'] < $resum)), $connection);
        }
    }

    /** @param  list<array{machine_id: int, service: string, logged_at: int, level: string}>  $rows */
    public static function subtract(array $rows, ?string $connection = null): void
    {
        $counts = [];
        foreach ($rows as $row) {
            $minute = $row['logged_at'] - ($row['logged_at'] % self::MINUTE);
            $key = $row['machine_id'].'|'.$minute.'|'.$row['service'].'|'.$row['level'];
            $counts[$key] ??= ['machine_id' => $row['machine_id'], 'minute' => $minute, 'service' => $row['service'], 'level' => $row['level'], 'n' => 0];
            $counts[$key]['n']++;
        }

        foreach ($counts as $count) {
            $row = DB::connection($connection ?? LogStore::ours())->table('log_counts')->where('machine_id', $count['machine_id'])->where('minute', $count['minute'])
                ->where('service', $count['service'])->where('level', $count['level']);
            $row->clone()->where('n', '<=', $count['n'])->delete();
            $row->clone()->where('n', '>', $count['n'])->decrement('n', $count['n']);
        }

        self::resum($rows, $connection);
    }

    public static function recount(int $fromMs, int $untilMs, ?string $connection = null): void
    {
        $db = DB::connection($connection ?? LogStore::ours());
        $db->statement(
            'insert into log_counts (machine_id, minute, service, level, n)
            select machine_id, logged_at - (logged_at % '.self::MINUTE.'), service, level, count(*)
            from log_entries
            where logged_at >= ? and logged_at < ?
            group by machine_id, logged_at - (logged_at % '.self::MINUTE.'), service, level
            '.(self::mysql($db) ? 'on duplicate key update n = values(n)' : 'on conflict (machine_id, minute, service, level) do update set n = excluded.n'),
            [$fromMs, $untilMs],
        );

        if (self::keepsHours($connection)) {
            for ($hour = $fromMs - ($fromMs % self::HOUR); $hour < $untilMs; $hour += self::HOUR) {
                self::sumHour($hour);
            }
        }
    }

    /**
     * Whether this database keeps each finished hour's sum in log_count_hours. Only ours does: a
     * workspace's own log database counts from its minutes.
     */
    public static function keepsHours(?string $connection = null): bool
    {
        $connection ??= LogStore::ours();
        if ($connection !== LogStore::ours()) {
            return false;
        }

        return self::$keepsHours[$connection] ??= Schema::connection($connection)->hasTable('log_count_hours');
    }

    /** Where the hourly sums end: the start of the hour after the newest one with lines, or null before any. */
    public static function hoursUntil(): ?int
    {
        $newest = DB::connection(LogStore::ours())->table('log_count_hours')->max('hour');

        return $newest === null ? null : (int) $newest + self::HOUR;
    }

    /**
     * Sums every finished hour of minute counts into log_count_hours: from the oldest minute the
     * first time, then from a few hours back on each run. Returns how many hours it summed.
     */
    public static function rollUpHours(): int
    {
        if (! self::keepsHours()) {
            return 0;
        }

        $until = self::currentHour();
        $done = max(self::hoursUntil() ?? 0, (int) Cache::get(self::ROLLED_UNTIL, 0));
        if ($done === 0) {
            $oldest = DB::connection(LogStore::ours())->table('log_counts')->min('minute');
            if ($oldest === null) {
                Cache::forever(self::ROLLED_UNTIL, $until);

                return 0;
            }
            $from = (int) $oldest - ((int) $oldest % self::HOUR);
        } else {
            $from = $done - self::REDO_HOURS * self::HOUR;
        }

        $summed = 0;
        for ($hour = $from; $hour < $until; $hour += self::HOUR) {
            self::sumHour($hour);
            $summed++;
        }
        Cache::forever(self::ROLLED_UNTIL, $until);

        return $summed;
    }

    /**
     * Drops a machine's hourly sums, or just some services', when its lines are cleared.
     *
     * @param  list<string>|null  $services
     */
    public static function forgetHours(int $machineId, ?array $services = null, ?string $connection = null): void
    {
        if (! self::keepsHours($connection)) {
            return;
        }

        DB::connection(LogStore::ours())->table('log_count_hours')
            ->where('machine_id', $machineId)
            ->when($services !== null, fn ($q) => $q->whereIn('service', $services))
            ->delete();
    }

    /**
     * Sums one hour of minute counts again, for every machine or one, replacing what was there.
     */
    private static function sumHour(int $hour, ?int $machineId = null): void
    {
        $db = DB::connection(LogStore::ours());
        $select = $db->table('log_counts')
            ->where('minute', '>=', $hour)
            ->where('minute', '<', $hour + self::HOUR)
            ->when($machineId !== null, fn ($q) => $q->where('machine_id', $machineId))
            ->groupByRaw('machine_id, minute - (minute % '.self::HOUR.'), service, level')
            ->selectRaw('machine_id, minute - (minute % '.self::HOUR.') as hour, service, level, sum(n) as n');

        $db->transaction(function () use ($db, $hour, $machineId, $select) {
            $db->table('log_count_hours')
                ->where('hour', $hour)
                ->when($machineId !== null, fn ($q) => $q->where('machine_id', $machineId))
                ->delete();
            $db->statement(
                'insert into log_count_hours (machine_id, hour, service, level, n) '.$select->toSql()
                .(self::mysql($db)
                    ? ' on duplicate key update n = values(n)'
                    : ' on conflict (machine_id, hour, service, level) do update set n = excluded.n'),
                $select->getBindings(),
            );
        });
    }

    /**
     * Sums again each machine's hours these lines fall in, when those hours are already summed.
     *
     * @param  list<array{machine_id: int, service: string, logged_at: int, level: string}>  $rows
     */
    private static function resum(array $rows, ?string $connection): void
    {
        if ($rows === [] || ! self::keepsHours($connection)) {
            return;
        }
        $until = self::hoursUntil();
        if ($until === null) {
            return;
        }

        $hours = [];
        foreach ($rows as $row) {
            $hour = $row['logged_at'] - ($row['logged_at'] % self::HOUR);
            if ($hour < $until) {
                $hours[$row['machine_id'].'|'.$hour] = [$row['machine_id'], $hour];
            }
        }
        foreach ($hours as [$machineId, $hour]) {
            self::sumHour($hour, $machineId);
        }
    }

    private static function currentHour(): int
    {
        $now = CarbonImmutable::now()->getTimestampMs();

        return $now - ($now % self::HOUR);
    }

    private static function mysql(Connection $db): bool
    {
        return in_array($db->getDriverName(), ['mysql', 'mariadb'], true);
    }

    /**
     * @param  list<int>  $machineIds
     * @return array{bucketMinutes: int, buckets: list<array{at: int, lines: int, warn: int, error: int}>}
     */
    public static function histogram(array $machineIds, int $minutes, ?string $service = null, ?string $level = null, ?string $connection = null): array
    {
        $bucketMinutes = self::BUCKETS[array_key_last(self::BUCKETS)];
        foreach (self::BUCKETS as $size) {
            if ($minutes / $size <= self::MAX_BARS) {
                $bucketMinutes = $size;
                break;
            }
        }
        $size = $bucketMinutes * self::MINUTE;

        $now = CarbonImmutable::now()->getTimestampMs();
        $last = $now - ($now % $size);
        $first = $last - (int) ceil($minutes / $bucketMinutes - 1) * $size;

        $counts = [];
        if ($machineIds !== []) {
            $db = DB::connection($connection ?? LogStore::ours());
            $filtered = fn ($q) => $q->whereIn('machine_id', $machineIds)
                ->when($service !== null, fn ($q) => $q->where('service', $service))
                ->when($level !== null, fn ($q) => $q->whereIn('level', $level === 'error' ? ['error'] : ['error', 'warn']));
            $tally = function (iterable $rows) use (&$counts): void {
                foreach ($rows as $row) {
                    $bucket = (int) $row->bucket;
                    $counts[$bucket] ??= ['lines' => 0, 'warn' => 0, 'error' => 0];
                    $counts[$bucket]['lines'] += (int) $row->n;
                    if ($row->level === 'error' || $row->level === 'warn') {
                        $counts[$bucket][$row->level] += (int) $row->n;
                    }
                }
            };

            // Bars of an hour or more come from the hourly sums, as far as they go, and minutes after.
            $minutesFrom = $first;
            $hoursUntil = $size % self::HOUR === 0 && self::keepsHours($connection) ? self::hoursUntil() : null;
            if ($hoursUntil !== null && $hoursUntil > $first) {
                $tally($filtered($db->table('log_count_hours'))
                    ->where('hour', '>=', $first)
                    ->where('hour', '<', $hoursUntil)
                    ->selectRaw("hour - (hour % {$size}) as bucket, level, sum(n) as n")
                    ->groupByRaw("hour - (hour % {$size}), level")
                    ->get());
                $minutesFrom = $hoursUntil;
            }

            $tally($filtered($db->table('log_counts'))
                ->where('minute', '>=', $minutesFrom)
                ->selectRaw("minute - (minute % {$size}) as bucket, level, sum(n) as n")
                ->groupByRaw("minute - (minute % {$size}), level")
                ->get());
        }

        $buckets = [];
        for ($at = $first; $at <= $last; $at += $size) {
            $buckets[] = ['at' => $at, ...($counts[$at] ?? ['lines' => 0, 'warn' => 0, 'error' => 0])];
        }

        return ['bucketMinutes' => $bucketMinutes, 'buckets' => $buckets];
    }

    /** @param  list<int>  $machineIds */
    public static function prune(array $machineIds, int $beforeMs, ?string $connection = null): int
    {
        if (self::keepsHours($connection)) {
            DB::connection(LogStore::ours())->table('log_count_hours')->whereIn('machine_id', $machineIds)->where('hour', '<', $beforeMs - ($beforeMs % self::HOUR))->delete();
        }

        return DB::connection($connection ?? LogStore::ours())->table('log_counts')->whereIn('machine_id', $machineIds)->where('minute', '<', $beforeMs - ($beforeMs % self::MINUTE))->delete();
    }
}
