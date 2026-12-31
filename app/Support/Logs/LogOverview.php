<?php

namespace App\Support\Logs;

use App\Models\LogEntry;
use App\Support\Explore\Scope;
use App\Support\Explore\Window;
use App\Support\StatusPages\StatusReport;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What's above and beside the lines on the Logs page: how many there were and
 * when, and how many each service and machine wrote. It adds up the counts of
 * each minute and hour, never the lines.
 *
 * @phpstan-type Counted array{lines: int, warn: int, error: int}
 * @phpstan-type Service array{name: string, label: string, app: string, lines: int, warn: int, error: int}
 * @phpstan-type Logger array{id: int, lines: int, warn: int, error: int}
 */
final readonly class LogOverview
{
    /** The most services and machines it names. */
    private const int NAMED = 200;

    private const array NONE = ['lines' => 0, 'warn' => 0, 'error' => 0];

    /** @param  list<int>  $machines */
    public function __construct(private string $connection, private array $machines) {}

    /**
     * @param  bool  $compare  count the same length of time before it too
     * @return array{at: list<int>, step: int, to: int, levels: array<string, list<int>>, before: Counted|null, services: list<Service>, machines: list<Logger>}
     */
    public function read(Window $window, ?int $machine = null, ?string $service = null, bool $compare = false): array
    {
        return [
            ...$this->chart($window, $machine, $service),
            'before' => $compare ? $this->total($window->before(), $machine, $service) : null,
            ...$this->sources($window, $machine, $service),
        ];
    }

    /** When the oldest line that's counted was logged, in seconds. */
    public function since(): ?int
    {
        $oldest = function (string $table, string $time): ?int {
            $at = DB::connection($this->connection)->table($table)->whereIntegerInRaw('machine_id', $this->machines)->min($time);

            return $at === null ? null : intdiv((int) $at, 1000);
        };

        return (LogCounts::keepsHours($this->connection) ? $oldest('log_count_hours', 'hour') : null) ?? $oldest('log_counts', 'minute');
    }

    /** @return array{at: list<int>, step: int, to: int, levels: array<string, list<int>>} */
    public function chart(Window $window, ?int $machine = null, ?string $service = null): array
    {
        $at = $window->points();
        $counts = [];
        $size = $window->step * 1000;
        $rows = $this->rows($window, $machine, $service, fn (Builder $counts, string $time) => $counts
            ->selectRaw($time === 'hour' ? 'hour - (hour % ?) as bucket, level, sum(n) as n' : 'minute - (minute % ?) as bucket, level, sum(n) as n', [$size])
            ->groupBy('bucket', 'level'), byHour: $window->step % 3600 === 0);
        foreach ($rows as $row) {
            $counts[(string) $row['level']][intdiv((int) $row['bucket'], 1000)] = ($counts[(string) $row['level']][intdiv((int) $row['bucket'], 1000)] ?? 0) + (int) $row['n'];
        }
        $levels = [];
        foreach (LogEntry::LEVELS as $level) {
            $levels[$level] = array_map(fn (int $point) => $counts[$level][$point] ?? 0, $at);
        }

        return ['at' => $at, 'step' => $window->step, 'to' => $window->to, 'levels' => $levels];
    }

    /** @return Counted */
    private function total(Window $window, ?int $machine, ?string $service): array
    {
        $total = self::NONE;
        foreach ($this->rows($window, $machine, $service, fn (Builder $counts) => $counts->selectRaw('level, sum(n) as n')->groupBy('level')) as $row) {
            $total = self::add($total, $row);
        }

        return $total;
    }

    /**
     * Every service on the machine that's picked, and every machine the
     * service that's picked runs on: what there is to pick instead.
     *
     * @return array{services: list<Service>, machines: list<Logger>}
     */
    private function sources(Window $window, ?int $machine, ?string $service): array
    {
        $services = [];
        $machines = [];
        $rows = $this->rows($window, null, null, fn (Builder $counts) => $counts
            ->selectRaw('machine_id, service, level, sum(n) as n')->groupBy('machine_id', 'service', 'level'));
        foreach ($rows as $row) {
            $id = (int) $row['machine_id'];
            $name = (string) $row['service'];
            if ($machine === null || $machine === $id) {
                $services["={$name}"] = self::add($services["={$name}"] ?? self::NONE, $row);
            }
            if ($service === null || $service === $name) {
                $machines[$id] = self::add($machines[$id] ?? self::NONE, $row);
            }
        }
        $services = array_map(fn (string $key, array $counted) => ['name' => substr($key, 1), 'label' => StatusReport::friendlyName(substr($key, 1)), 'app' => Scope::app(substr($key, 1)), ...$counted], array_keys($services), $services);
        $machines = array_map(fn (int $id, array $counted) => ['id' => $id, ...$counted], array_keys($machines), $machines);
        usort($services, fn (array $a, array $b) => [$b['lines'], $a['name']] <=> [$a['lines'], $b['name']]);
        usort($machines, fn (array $a, array $b) => [$b['lines'], $a['id']] <=> [$a['lines'], $b['id']]);

        return ['services' => array_slice($services, 0, self::NAMED), 'machines' => array_slice($machines, 0, self::NAMED)];
    }

    /**
     * @param  Counted  $to
     * @param  array<string, mixed>  $row
     * @return Counted
     */
    private static function add(array $to, array $row): array
    {
        $to['lines'] += (int) $row['n'];
        if ($row['level'] === 'error' || $row['level'] === 'warn') {
            $to[$row['level']] += (int) $row['n'];
        }

        return $to;
    }

    /**
     * The counts in a stretch of time: the finished hours from their own sums, and the minutes either side.
     *
     * @param  Closure(Builder, string): Builder  $ask  what to add up, given the column with the time in it
     * @param  bool  $byHour  whether a whole hour at a time will do
     * @return iterable<array<string, mixed>>
     */
    private function rows(Window $window, ?int $machine, ?string $service, Closure $ask, bool $byHour = true): iterable
    {
        $hour = LogCounts::HOUR;
        [$from, $to] = [$window->from * 1000, $window->to * 1000];
        $first = (int) ceil($from / $hour) * $hour;
        $until = $byHour && $to - $from > 2 * $hour && LogCounts::keepsHours($this->connection) ? min(LogCounts::hoursUntil() ?? 0, $to - $to % $hour) : 0;
        $parts = $until > $first
            ? [['log_counts', 'minute', $from, $first], ['log_count_hours', 'hour', $first, $until], ['log_counts', 'minute', $until, $to]]
            : [['log_counts', 'minute', $from, $to]];

        foreach ($parts as [$table, $time, $since, $before]) {
            if ($before <= $since) {
                continue;
            }
            $counts = DB::connection($this->connection)->table($table)
                ->whereIntegerInRaw('machine_id', $machine === null ? $this->machines : [$machine])
                ->when($service !== null, fn (Builder $q) => $q->where('service', $service))
                ->where($time, '>=', $since)->where($time, '<', $before);
            foreach ($ask($counts, $time)->get() as $row) {
                yield get_object_vars($row);
            }
        }
    }
}
