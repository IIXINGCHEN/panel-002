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

/** Every request the apps answered. */
final class RequestsSource extends Source
{
    public const string KEY = 'requests';

    public const int EVERY = OtelRequest::SECONDS;

    public static function label(): string
    {
        return 'Requests';
    }

    public static function about(): string
    {
        return 'Every request your apps answered, how long each took and which failed.';
    }

    public function days(): int
    {
        return (int) config('otel.count_days');
    }

    public function every(int $from): int
    {
        return OldReadings::step('otel_requests', $from, self::EVERY);
    }

    protected function list(): array
    {
        return [
            new Field('app', 'App', 'service'),
            new Field('request', 'Request', 'route'),
            new Field('status', 'Status code', 'status', 'number'),
            ...$this->machineFields(),
        ];
    }

    protected function figures(): array
    {
        return [
            Measure::sum('count()', 'Requests', 'requests'),
            Measure::perMinute('rate()', 'Requests a minute', 'requests'),
            Measure::sum('errors()', 'Failed requests', 'errors'),
            Measure::share('error_rate()', 'Failure rate', 'errors', 'requests'),
            ...Measure::times(TraceIngest::buckets(), OtelRequest::LIMITS_MS, 'total_ms', 'requests'),
        ];
    }

    public function rows(Window $window): Builder
    {
        return DB::table('otel_requests')->where('workspace_id', $this->scope->workspace->id)->where('at', '>=', $window->from)->where('at', '<', $window->to);
    }

    protected function at(): string
    {
        return 'at';
    }
}
