<?php

namespace App\Support\Explore\Sources;

use App\Support\Explore\Field;
use App\Support\Explore\Measure;
use App\Support\Explore\Query;
use App\Support\Explore\Scope;
use App\Support\Explore\Source;
use App\Support\Explore\Window;
use App\Support\Logs\LogCounts;
use App\Support\Logs\LogStore;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** How many lines were logged. The count of each minute answers most of it; only looking inside messages reads the lines. */
final class LogsSource extends Source
{
    public const string KEY = 'logs';

    protected const int SCALE = 1000;

    /** How far back looking inside messages goes: it reads every line in between. */
    private const int INSIDE = 86400;

    /** Past this the finished hours' own sums are used. */
    private const int BY_HOUR = 2 * 86400;

    private bool $inside = false;

    public static function label(): string
    {
        return 'Logs';
    }

    public static function about(): string
    {
        return 'How many lines each app logs, how many are errors, and how many say what you’re looking for.';
    }

    public function days(): int
    {
        return max(1, $this->scope->workspace->logRetentionDays());
    }

    protected function list(): array
    {
        return [
            new Field('app', 'App or service', 'service', read: fn (mixed $name) => Scope::app((string) $name)),
            new Field('level', 'Level', 'level'),
            new Field('message', 'Message', 'message', filterOnly: true),
            ...$this->machineFields(),
        ];
    }

    protected function figures(): array
    {
        $errors = "case when level = 'error' then n else 0 end";

        return [
            Measure::sum('count()', 'Lines', 'n'),
            Measure::perMinute('rate()', 'Lines a minute', 'n'),
            Measure::sum('errors()', 'Error lines', $errors),
            Measure::share('error_rate()', 'Share that are errors', $errors, 'n'),
        ];
    }

    public function refuse(Query $query, Window $window): ?string
    {
        $this->inside = in_array('message', array_column($query->where, 'field'), true);

        return $this->inside && $window->length() > self::INSIDE + 3600 ? 'Looking inside messages goes back 24 hours at most. Pick a shorter range, or take the message filter off.' : null;
    }

    public function connection(): Connection
    {
        return DB::connection(LogStore::connection($this->scope->workspace));
    }

    public function rows(Window $window): Builder
    {
        $db = $this->connection();
        $machines = $this->scope->machineIds();
        [$from, $to] = [$window->from * 1000, $window->to * 1000];
        if ($this->inside) {
            return $db->query()->fromSub($db->table('log_entries')->selectRaw('machine_id, service, level, message, logged_at as minute, 1 as n')
                ->whereIntegerInRaw('machine_id', $machines)->where('logged_at', '>=', $from)->where('logged_at', '<', $to), 'lines');
        }
        $minutes = fn (int $since) => $db->table('log_counts')->selectRaw('machine_id, service, level, minute, n')
            ->whereIntegerInRaw('machine_id', $machines)->where('minute', '>=', $since)->where('minute', '<', $to);

        $until = $window->length() > self::BY_HOUR && $window->step >= 3600 && $window->from % 3600 === 0 && LogCounts::keepsHours(LogStore::connection($this->scope->workspace)) ? LogCounts::hoursUntil() : null;
        if ($until === null || $until <= $from) {
            return $db->query()->fromSub($minutes($from), 'counts');
        }

        return $db->query()->fromSub($db->table('log_count_hours')->selectRaw('machine_id, service, level, hour as minute, n')
            ->whereIntegerInRaw('machine_id', $machines)->where('hour', '>=', $from)->where('hour', '<', min($until, $to))
            ->unionAll($minutes($until)), 'counts');
    }

    protected function at(): string
    {
        return 'minute';
    }
}
