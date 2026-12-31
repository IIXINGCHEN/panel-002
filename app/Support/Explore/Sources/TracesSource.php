<?php

namespace App\Support\Explore\Sources;

use App\Models\OtelRequest;
use App\Support\Explore\Field;
use App\Support\Explore\Measure;
use App\Support\Explore\Source;
use App\Support\Explore\Window;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** The traces kept: every failed or slow request, and some of the rest. */
final class TracesSource extends Source
{
    public const string KEY = 'traces';

    protected const int SCALE = 1000;

    public static function label(): string
    {
        return 'Traces';
    }

    public static function about(): string
    {
        return 'The traces kept: every failed or slow request, and a share of the rest.';
    }

    public function days(): int
    {
        return (int) config('otel.keep_days');
    }

    protected function list(): array
    {
        return [
            new Field('app', 'App', 'service'),
            new Field('request', 'Request', 'name'),
            new Field('failed', 'Failed', 'error', 'flag'),
            new Field('error', 'Error', 'failure'),
            new Field('duration', 'Duration (ms)', 'duration_us / 1000.0', 'number', filterOnly: true),
            new Field('steps', 'Steps', 'span_count', 'number', filterOnly: true),
            ...$this->machineFields(),
        ];
    }

    protected function figures(): array
    {
        $ms = 'duration_us / 1000.0';
        $failed = 'case when error then 1 else 0 end';

        return [
            Measure::sum('count()', 'Traces', '1'),
            Measure::sum('errors()', 'Failed traces', $failed),
            Measure::share('error_rate()', 'Failure rate', $failed, '1'),
            ...Measure::times(Measure::steps($ms, OtelRequest::LIMITS_MS), OtelRequest::LIMITS_MS, $ms, '1'),
            Measure::highest('max(duration)', 'longest', $ms, 'ms', 'Duration'),
            Measure::average('avg(steps)', 'average', 'span_count', '1', 'number', 'Steps'),
            Measure::highest('max(steps)', 'most', 'span_count', 'number', 'Steps'),
        ];
    }

    public function rows(Window $window): Builder
    {
        // Only where each came in: a trace over three machines is kept on each of them.
        return DB::table('otel_traces')->where('workspace_id', $this->scope->workspace->id)->where('entry', true)
            ->where('started_at', '>=', $window->from * 1000)->where('started_at', '<', $window->to * 1000);
    }

    protected function at(): string
    {
        return 'started_at';
    }
}
