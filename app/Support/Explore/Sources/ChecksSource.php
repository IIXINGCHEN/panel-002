<?php

namespace App\Support\Explore\Sources;

use App\Models\MonitorCheck;
use App\Models\OtelRequest;
use App\Support\Explore\Field;
use App\Support\Explore\Measure;
use App\Support\Explore\Source;
use App\Support\Explore\Window;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Every check the monitors made. */
final class ChecksSource extends Source
{
    public const string KEY = 'checks';

    public static function label(): string
    {
        return 'Monitor checks';
    }

    public static function about(): string
    {
        return 'Every check your monitors made, whether it passed and how long the answer took.';
    }

    public function days(): int
    {
        return MonitorCheck::KEEP_DAYS;
    }

    protected function list(): array
    {
        $scope = $this->scope;

        return [
            new Field('monitor', 'Monitor', 'monitor_id', read: fn (mixed $id) => $scope->monitors()[(int) $id] ?? null, known: fn () => array_keys($scope->monitors())),
            new Field('passed', 'Passed', 'ok', 'flag'),
            new Field('status', 'Status code', 'status_code', 'number'),
        ];
    }

    protected function figures(): array
    {
        $passed = 'case when ok then 1 else 0 end';

        return [
            Measure::share('uptime()', 'Uptime', $passed, '1'),
            Measure::sum('errors()', 'Failed checks', 'case when ok then 0 else 1 end'),
            Measure::sum('count()', 'Checks', '1'),
            ...Measure::times(Measure::steps('response_ms', OtelRequest::LIMITS_MS), OtelRequest::LIMITS_MS, 'response_ms', 'case when response_ms is null then 0 else 1 end'),
            Measure::highest('max(duration)', 'longest', 'response_ms', 'ms', 'Duration'),
        ];
    }

    public function rows(Window $window): Builder
    {
        return DB::table('monitor_checks')->whereIntegerInRaw('monitor_id', array_keys($this->scope->monitors()))
            ->where('checked_at', '>=', now()->setTimestamp($window->from))->where('checked_at', '<', now()->setTimestamp($window->to));
    }

    protected function at(): string
    {
        return self::epoch('checked_at');
    }
}
