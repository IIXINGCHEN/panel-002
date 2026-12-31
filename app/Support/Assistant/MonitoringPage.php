<?php

namespace App\Support\Assistant;

use App\Mcp\Tools\Explore\AlertView;
use App\Models\ChartAlert;
use App\Models\ChartDashboard;
use App\Models\Workspace;
use App\Support\Explore\Ask;
use App\Support\Explore\ExploreError;
use App\Support\Explore\Query;
use App\Support\Explore\QueryHelp;
use App\Support\Explore\QueryText;
use App\Support\Explore\Readout;
use App\Support\Explore\Scope;
use App\Support\Otel\TraceReport;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * What someone in Monitoring is looking at, for Ask AI: the chart, the
 * dashboard, the alert or the trace, with the tools to look into it.
 */
final class MonitoringPage
{
    /** Tools that ask or make charts: with one of them loaded, the model is told how a query is written. */
    public const array QUERIES = ['query_data', 'explain_change', 'create_dashboard', 'update_dashboard', 'create_chart_alert', 'update_chart_alert'];

    /** @var list<string> */
    private const array ALWAYS = ['query_data', 'explain_change', 'create_dashboard', 'update_dashboard', 'get_dashboard', 'create_chart_alert'];

    /** @return list<string> the tools worth having ready on this page */
    public static function tools(?string $path): array
    {
        return match (self::on($path)[0]) {
            null => [],
            'alerts' => [...self::ALWAYS, 'list_chart_alerts', 'update_chart_alert'],
            'traces' => [...self::ALWAYS, 'list_traces', 'get_trace'],
            default => self::ALWAYS,
        };
    }

    /** @return array{0: string|null, 1: string|null} which page of Monitoring, and which one of its things */
    private static function on(?string $path): array
    {
        return preg_match('#/monitors/(explore|dashboards|alerts|traces|telemetry)(?:/([\w-]{1,64}))?/?$#', (string) $path, $m) === 1 ? [$m[1], $m[2] ?? null] : [null, null];
    }

    /** What's on the page, in a few lines. */
    public static function about(Workspace $workspace, ?string $path, ?string $search): ?string
    {
        [$page, $id] = self::on($path);
        parse_str(ltrim((string) $search, '?'), $asked);

        return match (true) {
            $page === 'explore' => self::explore($workspace, $asked),
            $page === 'dashboards' && $id !== null => self::dashboard($workspace, $id),
            $page === 'dashboards' => 'That’s the list of dashboards. '.(($names = $workspace->chartDashboards()->orderBy('name')->limit(40)->get(['id', 'name'])->map(fn (ChartDashboard $one) => "{$one->name} (id {$one->id})")->implode(', ')) === '' ? 'There are none yet.' : "There’s: {$names}."),
            $page === 'alerts' && $id !== null => ($alert = $workspace->chartAlerts()->find((int) $id)) === null ? null
                : 'That’s an alert on a chart: '.json_encode(AlertView::of($alert, $workspace, new Scope($workspace)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $page === 'alerts' => 'That’s the alerts on charts. '.(($over = $workspace->chartAlerts()->where('state', 'over')->where('paused', false)->orderBy('name')->get(['id', 'name', 'state'])->map(fn (ChartAlert $one) => "{$one->name} (id {$one->id})")->implode(', ')) === '' ? 'None are past their limit.' : "Past their limit now: {$over}."),
            $page === 'traces' && $id !== null => self::trace($workspace, $id),
            $page === 'traces' => 'That’s the traces: single requests, step by step'.(is_string($asked['app'] ?? null) ? ", of the app {$asked['app']}" : '').(is_string($asked['show'] ?? null) ? ", showing {$asked['show']}" : '').'.',
            default => null,
        };
    }

    /** @param  array<array-key, mixed>  $asked */
    private static function explore(Workspace $workspace, array $asked): string
    {
        $text = is_string($asked['q'] ?? null) ? $asked['q'] : '';
        $shown = $text === '' ? null : self::chart($workspace, ['query' => $text, 'range' => $asked['range'] ?? null, 'from' => $asked['from'] ?? null, 'to' => $asked['to'] ?? null]);

        return 'That’s Explore, where they put charts together.'.($shown === null ? '' : " The chart on it: {$shown}");
    }

    private static function dashboard(Workspace $workspace, string $id): ?string
    {
        $one = $workspace->chartDashboards()->find((int) $id);
        if ($one === null) {
            return null;
        }
        $scope = new Scope($workspace);
        $charts = implode("\n", array_map(fn (array $tile) => "  - {$tile['id']}: “{$tile['title']}”".($tile['kind'] === 'note' ? ' (a note)' : ' '.self::text($tile['query'] ?? [], $scope)), $one->tiles));

        return "That’s the dashboard “{$one->name}” (id {$one->id}), over the last {$one->looks_back}. Its charts, with their ids:\n".($charts === '' ? '  none yet' : $charts)."\n  get_dashboard says what they show now.";
    }

    /** @param  array<string, mixed>  $query */
    private static function text(array $query, Scope $scope): string
    {
        try {
            return str_replace("\n", ' ', QueryText::write(Query::from($query, $scope)));
        } catch (Throwable) {
            return '(what it was about is gone)';
        }
    }

    private static function trace(Workspace $workspace, string $id): ?string
    {
        $trace = TraceReport::trace($workspace, strtolower($id));

        return $trace === null ? null : "That’s one trace (id {$trace['id']}): {$trace['name']} in {$trace['service']}, ".CarbonImmutable::createFromTimestampMs($trace['at'])->format('D H:i:s').' UTC, '.$trace['ms'].' ms, '.($trace['error'] ? 'failed' : 'fine').', '.count($trace['spans']).' steps. get_trace has every step.';
    }

    /**
     * A chart someone pressed Explain on, or has open: its query, when, and what it shows.
     *
     * @param  array<mixed>  $chart  title, query as text, and range or from and to
     */
    public static function chart(Workspace $workspace, array $chart): ?string
    {
        $text = is_string($chart['query'] ?? null) ? trim($chart['query']) : '';
        if ($text === '') {
            return null;
        }
        $range = is_string($chart['range'] ?? null) ? $chart['range'] : null;
        [$from, $to] = [$chart['from'] ?? null, $chart['to'] ?? null];
        $title = is_string($chart['title'] ?? null) && trim($chart['title']) !== '' ? '“'.trim($chart['title']).'”, ' : '';
        $ask = new Ask($workspace);
        $ask->explore->seconds = 3;
        try {
            $said = $ask->answer(['text' => $text, 'range' => $range, 'from' => $from, 'to' => $to, 'compare' => true, 'filters' => is_array($chart['filters'] ?? null) ? $chart['filters'] : []]);
        } catch (ExploreError $e) {
            return "{$title}the query `".str_replace("\n", ' ', mb_substr($text, 0, 1000)).'`, which doesn’t work: '.$e->getMessage();
        }
        $shows = Readout::figures($said['answer']);
        $when = is_numeric($from) && is_numeric($to) ? 'from '.self::iso((int) $from).' to '.self::iso((int) $to) : 'over the last '.($said['range'] ?? Ask::USUAL_RANGE);

        return "{$title}the query `".str_replace("\n", ' ', $said['text'])."`, {$when}. It shows: {$shows['shows']}.".(isset($shows['groups']) ? ' Biggest: '.implode('; ', $shows['groups']).'.' : '');
    }

    private static function iso(int $at): string
    {
        return CarbonImmutable::createFromTimestampUTC($at)->toIso8601ZuluString();
    }

    /** How a query is written and what's called what, for a model about to write one. */
    public static function help(Workspace $workspace): string
    {
        $ask = new Ask($workspace);
        $ask->explore->seconds = 3;

        return QueryHelp::text($ask->explore->scope)."\n\nWhat things are called here:\n".QueryHelp::names($workspace, $ask);
    }
}
