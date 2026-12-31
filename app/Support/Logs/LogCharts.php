<?php

namespace App\Support\Logs;

use App\Models\ChartDashboard;
use App\Models\Workspace;
use App\Support\Explore\Tiles;

/**
 * The charts on the Logs page. They're ordinary queries, so any of them opens
 * in Explore, goes on a dashboard or gets an alert.
 *
 * @phpstan-import-type Tile from ChartDashboard
 */
final class LogCharts
{
    /**
     * @param  bool  $service  the page is about one service
     * @param  bool  $machine  the page is about one machine
     * @return list<Tile>
     */
    public static function for(Workspace $workspace, bool $service, bool $machine): array
    {
        $by = $service && ! $machine ? 'machine' : 'app';
        $what = $by === 'machine' ? 'machine' : 'service';
        $tiles = [
            ["Error lines by {$what}", 'bars', 6, 4, "logs | show errors() by {$by} | top 8"],
            ['Share that are errors', 'line', 6, 4, "logs | show error_rate() by {$by} | top 5"],
            ["Lines a minute by {$what}", 'area', 6, 4, "logs | show rate() by {$by} | top 8"],
            ['Lines by level', 'bars', 6, 4, 'logs | show count() by level'],
            ["Most lines by {$what}", 'list', 4, 5, "logs | show count() by {$by} | top 10"],
            ['Errors by service and machine', 'table', 8, 5, 'logs | show errors(), count(), error_rate() by app, machine | top 25'],
        ];

        return Tiles::check(array_map(fn (array $tile, int $i) => [
            'id' => 'logs-'.($i + 1), 'kind' => 'chart', 'title' => __($tile[0]), 'chart' => $tile[1], 'w' => $tile[2], 'h' => $tile[3], 'ask' => $tile[4],
        ], $tiles, array_keys($tiles)), $workspace);
    }
}
