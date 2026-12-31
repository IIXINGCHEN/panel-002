<?php

namespace App\Support\Explore\Sources;

use App\Models\ServiceSample;
use App\Support\Explore\Field;
use App\Support\Explore\Measure;
use App\Support\Explore\Source;
use App\Support\Explore\Window;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** What each app and service on the machines is using. */
final class AppsSource extends Source
{
    public const string KEY = 'apps';

    public static function label(): string
    {
        return 'Apps and services';
    }

    public static function about(): string
    {
        return 'CPU and memory of every app, database and service on your machines.';
    }

    public function days(): int
    {
        return intdiv(ServiceSample::KEEP_SECONDS, 86400);
    }

    protected function list(): array
    {
        $scope = $this->scope;

        return [
            new Field('app', 'App or service', 'service', read: fn (mixed $key) => $scope->service((string) $key)),
            ...$this->machineFields(),
        ];
    }

    protected function figures(): array
    {
        $has = fn (string $column) => "case when {$column} is null then 0 else 1 end";

        return [
            Measure::together('all(cpu)', 'all copies together', 'cpu', 'ts', 'percent', 'CPU'),
            Measure::average('avg(cpu)', 'average of each', 'cpu', $has('cpu'), 'percent', 'CPU'),
            Measure::highest('max(cpu)', 'highest', 'cpu', 'percent', 'CPU'),
            Measure::together('all(memory)', 'all copies together', 'mem_used', 'ts', 'bytes', 'Memory'),
            Measure::average('avg(memory)', 'average of each', 'mem_used', $has('mem_used'), 'bytes', 'Memory'),
            Measure::highest('max(memory)', 'highest', 'mem_used', 'bytes', 'Memory'),
            Measure::together('all(processes)', 'all copies together', 'pids', 'ts', 'number', 'Processes'),
        ];
    }

    public function rows(Window $window): Builder
    {
        // The last hour is there every 15 seconds and the rest every minute, at whatever second it came in: a reading a minute, on the minute, so each counts the same.
        $minutes = DB::table('service_samples')
            ->selectRaw('machine_id, service, ts - ts % 60 as ts, avg(cpu) as cpu, avg(mem_used) as mem_used, avg(pids) as pids')
            ->whereIntegerInRaw('machine_id', $this->scope->machineIds())
            ->where('ts', '>=', $window->from - $window->from % 60)->where('ts', '<', $window->to)
            ->groupByRaw('machine_id, service, ts - ts % 60');

        return DB::query()->fromSub($minutes, 'readings')->where('ts', '>=', $window->from);
    }

    protected function at(): string
    {
        return 'ts';
    }
}
