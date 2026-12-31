<?php

namespace App\Support\Explore\Sources;

use App\Support\Explore\Field;
use App\Support\Explore\Measure;
use App\Support\Explore\Source;
use App\Support\Explore\Window;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Deploys, backups, updates and everything else ServerOS ran on the machines. */
final class JobsSource extends Source
{
    public const string KEY = 'jobs';

    /** @var list<int> how long jobs take, in ms: seconds to an hour */
    private const array LIMITS_MS = [1000, 2000, 5000, 10000, 20000, 30000, 60000, 120000, 300000, 900000, 3600000];

    public static function label(): string
    {
        return 'Deploys, backups and jobs';
    }

    public static function about(): string
    {
        return 'Every deploy, backup, update and restart ServerOS ran, how long it took and whether it worked.';
    }

    public function days(): int
    {
        return intdiv(Window::LONGEST, 86400);
    }

    protected function list(): array
    {
        return [
            new Field('kind', 'Kind', 'kind'),
            new Field('app', 'App or service', 'service', read: fn (mixed $name) => $name === null || $name === '' ? null : (string) $name),
            new Field('state', 'State', 'state'),
            new Field('started_by', 'Started by', 'trigger'),
            ...$this->machineFields(),
        ];
    }

    protected function figures(): array
    {
        $failed = "case when state = 'failed' then 1 else 0 end";
        $took = '('.self::epoch('finished_at').' - '.self::epoch('created_at').') * 1000';
        $ended = 'case when finished_at is null then 0 else 1 end';

        return [
            Measure::sum('count()', 'Jobs', '1'),
            Measure::sum('errors()', 'Failed jobs', $failed),
            Measure::share('error_rate()', 'Failure rate', $failed, $ended),
            ...Measure::times(Measure::steps($took, self::LIMITS_MS), self::LIMITS_MS, $took, $ended),
            Measure::highest('max(duration)', 'longest', $took, 'ms', 'Duration'),
        ];
    }

    public function rows(Window $window): Builder
    {
        return DB::table('daemon_jobs')->whereIntegerInRaw('machine_id', $this->scope->machineIds())
            ->where('created_at', '>=', now()->setTimestamp($window->from))->where('created_at', '<', now()->setTimestamp($window->to));
    }

    protected function at(): string
    {
        return self::epoch('created_at');
    }
}
