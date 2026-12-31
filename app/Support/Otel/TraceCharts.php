<?php

namespace App\Support\Otel;

use App\Models\ChartDashboard;
use App\Models\Workspace;
use App\Support\Explore\Tiles;

/**
 * The charts on each part of the Traces page. They're ordinary queries, so
 * any of them opens in Explore or goes on a dashboard.
 *
 * @phpstan-import-type Tile from ChartDashboard
 */
final class TraceCharts
{
    /** @var list<string> */
    public const array VIEWS = ['overview', 'traces', 'errors', 'database', 'calls', 'map'];

    /** @return list<Tile> */
    public static function for(string $view, Workspace $workspace, bool $one): array
    {
        $tiles = self::all($one)[$view] ?? [];

        return Tiles::check(array_map(fn (array $tile, int $i) => [
            'id' => $view.'-'.($i + 1), 'kind' => 'chart', 'title' => __($tile[0]), 'chart' => $tile[1], 'w' => $tile[2], 'h' => $tile[3], 'ask' => $tile[4],
        ], $tiles, array_keys($tiles)), $workspace);
    }

    /** @return array<string, list<array{0: string, 1: string, 2: int, 3: int, 4: string}>> title, chart, width, height and query */
    private static function all(bool $one): array
    {
        $what = $one ? 'request' : 'app';
        $each = $one ? 'request' : 'app, request';
        $made = $one ? 'call' : 'call, app';

        return [
            'overview' => [
                ['Every request by how long it took', 'heat', 6, 4, 'requests | show spread(duration)'],
                ['How long requests take', 'line', 6, 4, 'requests | show p50(duration), p95(duration), p99(duration)'],
                [$one ? 'Requests a minute' : 'Requests a minute by app', 'area', 6, 4, "requests | show rate() by {$what} | top 8"],
                ['Answers by status code', 'bars', 6, 4, 'requests | where status > 0 | show count() by status | top 8'],
                ['Slowest requests', 'list', 4, 5, "requests | show p95(duration) by {$each} | top 10"],
                ['Most failures', 'list', 4, 5, "requests | where status >= 500 | show count() by {$each} | top 10"],
                ['Where the time goes', 'list', 4, 5, 'calls | show sum(duration) by target | top 10'],
            ],
            'errors' => [
                ['Failed requests', 'bars', 6, 4, "requests | show errors() by {$what} | top 8"],
                ['Failure rate', 'line', 6, 4, "requests | show error_rate() by {$what} | top 5"],
                ['What went wrong', 'table', 12, 6, "traces | where failed == true | show count(), p95(duration) by error, {$each} | top 50"],
            ],
            'database' => [
                ['Queries', 'number', 3, 2, 'calls | where kind == "database" | show count()'],
                ['Queries a minute', 'number', 3, 2, 'calls | where kind == "database" | show rate()'],
                ['95% are faster than', 'number', 3, 2, 'calls | where kind == "database" | show p95(duration)'],
                ['Failed queries', 'number', 3, 2, 'calls | where kind == "database" | show errors()'],
                ['Every query by how long it took', 'heat', 6, 4, 'calls | where kind == "database" | show spread(duration)'],
                ['How long queries take', 'line', 6, 4, 'calls | where kind == "database" | show p50(duration), p95(duration), p99(duration)'],
                [$one ? 'Queries a minute by database' : 'Queries a minute by app', 'area', 6, 4, 'calls | where kind == "database" | show rate() by '.($one ? 'target' : 'app').' | top 8'],
                ['Time spent on queries', 'area', 6, 4, 'calls | where kind == "database" | show sum(duration) by '.($one ? 'call' : 'app').' | top 8'],
                ['Queries that take the most time in all', 'table', 12, 6, "calls | where kind == \"database\" | show sum(duration), count(), p95(duration), errors() by {$made} | top 50"],
            ],
            'calls' => [
                ['Calls to other services', 'number', 3, 2, 'calls | where kind != "database" | show count()'],
                ['Calls a minute', 'number', 3, 2, 'calls | where kind != "database" | show rate()'],
                ['95% are faster than', 'number', 3, 2, 'calls | where kind != "database" | show p95(duration)'],
                ['Failed calls', 'number', 3, 2, 'calls | where kind != "database" | show errors()'],
                ['Calls a minute by service', 'area', 6, 4, 'calls | where kind != "database" | show rate() by target | top 8'],
                ['How long each service takes', 'line', 6, 4, 'calls | where kind != "database" | show p95(duration) by target | top 5'],
                ['Failure rate by service', 'line', 6, 4, 'calls | where kind != "database" | show error_rate() by target | top 5'],
                ['Slowest calls', 'list', 6, 4, 'calls | where kind != "database" | show p95(duration) by target, call | top 10'],
                ['Every call', 'table', 12, 6, 'calls | where kind != "database" | show count(), avg(duration), p95(duration), error_rate() by target, '.$made.' | top 50'],
            ],
        ];
    }
}
