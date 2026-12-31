<?php

namespace App\Support\Explore\Sources;

use App\Models\TrafficRollup;
use App\Support\Explore\Field;
use App\Support\Explore\Measure;
use App\Support\Explore\Source;
use App\Support\Explore\Window;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Visits to the sites, counted from the web server's access logs. */
final class SitesSource extends Source
{
    public const string KEY = 'sites';

    public static function label(): string
    {
        return 'Site traffic';
    }

    public static function about(): string
    {
        return 'Visits to your sites, counted from the web server’s access logs.';
    }

    public function days(): int
    {
        return TrafficRollup::KEEP_HOURS_DAYS;
    }

    protected function list(): array
    {
        return [new Field('app', 'Site', 'site'), ...$this->machineFields()];
    }

    protected function figures(): array
    {
        $weighed = fn (string $column) => ["case when {$column} is null then 0 else {$column} * requests end", "case when {$column} is null then 0 else requests end"];

        return [
            Measure::sum('count()', 'Requests', 'requests'),
            Measure::perMinute('rate()', 'Requests a minute', 'requests'),
            Measure::sum('visitors()', 'Visitors', 'visitors'),
            Measure::sum('ok()', 'Answered fine (2xx)', 'status_2xx'),
            Measure::sum('redirects()', 'Redirected (3xx)', 'status_3xx'),
            Measure::sum('not_found()', 'Refused or not found (4xx)', 'status_4xx'),
            Measure::sum('errors()', 'Failed (5xx)', 'status_5xx'),
            Measure::share('error_rate()', 'Failure rate', 'status_5xx', 'requests'),
            Measure::sum('sum(bytes)', 'sent in all', 'bytes', 'bytes', 'Data'),
            Measure::average('p50(duration)', 'p50', ...$weighed('p50_ms'), unit: 'ms', of: 'Duration'),
            Measure::average('p95(duration)', 'p95', ...$weighed('p95_ms'), unit: 'ms', of: 'Duration'),
        ];
    }

    public function rows(Window $window): Builder
    {
        // Minutes are kept two days; past a day the hours are read, as on an app's Traffic tab.
        $hours = $window->length() > 90000 || $window->from < now()->getTimestamp() - TrafficRollup::KEEP_MINUTES_SECONDS;

        return DB::table('traffic_rollups')->whereIntegerInRaw('machine_id', $this->scope->machineIds())->where('seconds', $hours ? TrafficRollup::HOUR : TrafficRollup::MINUTE)
            ->where('bucket', '>=', $window->from)->where('bucket', '<', $window->to);
    }

    protected function at(): string
    {
        return 'bucket';
    }
}
