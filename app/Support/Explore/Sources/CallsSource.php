<?php

namespace App\Support\Explore\Sources;

use App\Models\OtelRequest;
use App\Support\Explore\Field;
use App\Support\Explore\Measure;
use App\Support\Explore\Source;
use App\Support\Explore\Window;
use App\Support\Otel\OldReadings;
use App\Support\Otel\TraceIngest;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Every query and call the apps made while answering. */
final class CallsSource extends Source
{
    public const string KEY = 'calls';

    public const int EVERY = OtelRequest::SECONDS;

    public static function label(): string
    {
        return 'Queries and calls out';
    }

    public static function about(): string
    {
        return 'Every database query your apps ran, and every other service they called.';
    }

    public function days(): int
    {
        return (int) config('otel.count_days');
    }

    public function every(int $from): int
    {
        return OldReadings::step('otel_calls', $from, self::EVERY);
    }

    protected function list(): array
    {
        return [
            new Field('app', 'App', 'service'),
            new Field('kind', 'Kind', 'kind'),
            new Field('target', 'Called', 'target'),
            new Field('call', 'Query or call', 'name'),
            ...$this->machineFields(),
        ];
    }

    protected function figures(): array
    {
        return [
            Measure::sum('count()', 'Calls', 'calls'),
            Measure::perMinute('rate()', 'Calls a minute', 'calls'),
            Measure::sum('errors()', 'Failed calls', 'errors'),
            Measure::share('error_rate()', 'Failure rate', 'errors', 'calls'),
            Measure::sum('sum(duration)', 'total', 'total_ms', 'ms', 'Duration'),
            ...Measure::times(TraceIngest::buckets(), OtelRequest::LIMITS_MS, 'total_ms', 'calls'),
        ];
    }

    public function rows(Window $window): Builder
    {
        return DB::table('otel_calls')->where('workspace_id', $this->scope->workspace->id)->where('at', '>=', $window->from)->where('at', '<', $window->to);
    }

    protected function at(): string
    {
        return 'at';
    }
}
