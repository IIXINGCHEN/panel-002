<?php

namespace App\Support\Explore\Sources;

use App\Models\OtelSeries;
use App\Support\Explore\Field;
use App\Support\Explore\Measure;
use App\Support\Explore\Query;
use App\Support\Explore\Source;
use App\Support\Explore\Sql;
use App\Support\Explore\Window;
use App\Support\Otel\OldReadings;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** What the apps measure themselves and send with OpenTelemetry, or with one HTTP call. */
final class MetricsSource extends Source
{
    public const string KEY = 'metrics';

    /** Whether the query adds series up at each moment. */
    private bool $together = false;

    public static function label(): string
    {
        return 'Your own metrics';
    }

    public static function about(): string
    {
        return 'Anything your apps and scripts count or measure themselves: orders, sign-ups, queue length.';
    }

    public function days(): int
    {
        return (int) config('otel.metric_days');
    }

    public function every(int $from): int
    {
        return OldReadings::step('otel_points', $from, self::EVERY);
    }

    protected function list(): array
    {
        $labels = $this->scope->series()->flatMap(fn (OtelSeries $series) => array_keys($series->labels ?? []))->unique()->sort()->take(100);

        return [
            $this->of('metric', 'Metric', fn (OtelSeries $series) => $series->name),
            $this->of('app', 'App', fn (OtelSeries $series) => $series->service),
            ...array_values($labels->map(fn (string $label) => $this->ofLabel($label))->all()),
            ...array_map(fn (Field $field) => $this->of($field->key, $field->label, fn (OtelSeries $series) => $series->machine_id === null ? null : ($field->read)($series->machine_id)), $this->machineFields()),
        ];
    }

    /** One of the apps' own labels. */
    private function ofLabel(string $label): Field
    {
        return $this->of('label.'.$label, $label, fn (OtelSeries $series) => $series->labels[$label] ?? null);
    }

    public function field(string $key): ?Field
    {
        // A label nothing sends any more: a saved chart still opens.
        return parent::field($key) ?? (preg_match('/^label\.[\w.\-\/]{1,100}$/', $key) === 1 ? $this->ofLabel(substr($key, 6)) : null);
    }

    /** @param  \Closure(OtelSeries): (string|list<string>|null)  $read */
    private function of(string $key, string $label, \Closure $read): Field
    {
        $scope = $this->scope;

        return new Field($key, $label, 'series_id',
            read: fn (mixed $id) => ($series = $scope->series()->get((int) $id)) === null ? null : $read($series),
            known: fn () => array_values($scope->series()->modelKeys()));
    }

    protected function figures(): array
    {
        return [
            Measure::sum('sum(value)', 'total', 'total', 'number', 'Value'),
            Measure::average('avg(value)', 'average', 'total', 'n', 'number', 'Value'),
            Measure::highest('max(value)', 'highest', 'highest', 'number', 'Value'),
            Measure::lowest('min(value)', 'lowest', 'lowest', 'number', 'Value'),
            Measure::perMinute('rate(value)', 'a minute', 'total', 'Value'),
            Measure::together('all(value)', 'added up across apps and labels', 'total / n', 'at', 'number', 'Value'),
            Measure::sum('count()', 'Readings', 'n'),
        ];
    }

    /** In the unit the metric itself came with, when the query is about one. */
    public function measure(string $key, Query $query): ?Measure
    {
        $measure = parent::measure($key, $query);
        if ($measure === null || $measure->of === null) {
            return $measure;
        }
        $names = $this->named($query);
        $unit = $names === null ? '' : (string) $this->scope->series()->whereIn('name', $names)->pluck('unit')->unique()->pipe(fn ($units) => $units->count() === 1 ? $units->first() : '');
        [$unit, $times] = self::unit($unit);
        if ($unit === 'number' && $times === 1.0) {
            return $measure;
        }
        $finish = $measure->finish;

        return new Measure($measure->key, $measure->label, $measure->unit === 'per_minute' ? 'per_minute' : $unit, $measure->parts,
            function (array $parts, int $seconds) use ($finish, $times): ?float {
                $value = $finish($parts, $seconds);

                return $value === null ? null : $value * $times;
            }, $measure->of, $measure->adds, grows: $measure->grows);
    }

    /** @return array{0: string, 1: float} a unit the charts know, and what to multiply by to get to it */
    private static function unit(string $unit): array
    {
        return match ($unit) {
            'ms' => ['ms', 1.0],
            's' => ['ms', 1000.0],
            'us' => ['ms', .001],
            'ns' => ['ms', .000001],
            'By' => ['bytes', 1.0],
            'KiBy' => ['bytes', 1024.0],
            'MiBy' => ['bytes', 1048576.0],
            '%' => ['percent', 1.0],
            default => ['number', 1.0],
        };
    }

    /** @return list<string>|null the metrics the query names */
    private function named(Query $query): ?array
    {
        foreach ($query->where as $condition) {
            if ($condition['field'] === 'metric' && $condition['op'] === '==') {
                return array_map(strval(...), (array) $condition['value']);
            }
        }

        return null;
    }

    public function refuse(Query $query, Window $window): ?string
    {
        $this->together = in_array('all(value)', $query->show, true);

        return $this->named($query) === null && ! in_array('metric', $query->by, true) && $query->show !== ['count()']
            ? 'Pick which metric to show, or split by metric.' : null;
    }

    public function rows(Window $window): Builder
    {
        $rows = DB::table('otel_points')->whereIntegerInRaw('series_id', $this->scope->series()->modelKeys())->where('at', '>=', $window->from)->where('at', '<', $window->to);
        $step = $this->every($window->from);
        if (! $this->together || $step === self::EVERY) {
            return $rows;
        }

        // An average over time counts each step once, so they all have to be as long as the oldest.
        return DB::query()->fromSub($rows->addSelect('series_id', new Sql("at - at % {$step} as at"))->selectRaw('sum(n) as n, sum(total) as total, min(lowest) as lowest, max(highest) as highest')->groupBy('series_id', new Sql("at - at % {$step}")), 'readings');
    }

    protected function at(): string
    {
        return 'at';
    }
}
