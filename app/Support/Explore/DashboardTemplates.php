<?php

namespace App\Support\Explore;

use App\Models\ChartDashboard;
use App\Models\Workspace;

/**
 * Dashboards to start from. Each chart is written the way someone would
 * write it themselves, so opening one shows how it's done.
 *
 * @phpstan-import-type Tile from ChartDashboard
 */
final class DashboardTemplates
{
    /**
     * Each tile is its title, chart, width, height and query.
     *
     * @return array<string, array{name: string, about: string, back: string, tiles: list<array{0: string, 1: string, 2: int, 3: int, 4: string}>}>
     */
    private static function all(): array
    {
        return [
            'apps' => ['name' => 'Apps', 'about' => 'Requests, failures and how long your apps take.', 'back' => '24h', 'tiles' => [
                ['Requests', 'number', 3, 2, 'requests | show count()'],
                ['Failure rate', 'number', 3, 2, 'requests | show error_rate()'],
                ['Half are faster than', 'number', 3, 2, 'requests | show p50(duration)'],
                ['95% are faster than', 'number', 3, 2, 'requests | show p95(duration)'],
                ['Requests a minute by app', 'area', 6, 4, 'requests | show rate() by app'],
                ['How long requests take', 'line', 6, 4, 'requests | show p50(duration), p95(duration), p99(duration)'],
                ['Every request by how long it took', 'heat', 6, 4, 'requests | show spread(duration)'],
                ['Answers of 400 and up by status code', 'bars', 6, 4, 'requests | where status >= 400 | show count() by status'],
                ['Slowest requests', 'list', 4, 5, 'requests | show p95(duration) by request'],
                ['Every request', 'table', 8, 5, 'requests | show count(), p95(duration), error_rate() by app, request | top 25'],
            ]],
            'database' => ['name' => 'Database and calls out', 'about' => 'The queries your apps run most, the slow ones, and the services they call.', 'back' => '24h', 'tiles' => [
                ['Queries', 'number', 3, 2, 'calls | where kind == "database" | show count()'],
                ['95% are faster than', 'number', 3, 2, 'calls | where kind == "database" | show p95(duration)'],
                ['Calls to other services', 'number', 3, 2, 'calls | where kind != "database" | show count()'],
                ['Failed calls', 'number', 3, 2, 'calls | show errors()'],
                ['Queries a minute by app', 'area', 6, 4, 'calls | where kind == "database" | show rate() by app'],
                ['How long queries take', 'line', 6, 4, 'calls | where kind == "database" | show p50(duration), p95(duration), p99(duration)'],
                ['Queries that take the most time in all', 'table', 12, 5, 'calls | where kind == "database" | show sum(duration), count(), avg(duration), p95(duration) by call, app | top 25'],
                ['Slowest services they call', 'list', 6, 4, 'calls | where kind != "database" | show p95(duration) by target'],
                ['Failure rate by what they call', 'line', 6, 4, 'calls | show error_rate() by target | top 5'],
            ]],
            'machines' => ['name' => 'Machines', 'about' => 'CPU, memory, disk and network across every machine.', 'back' => '24h', 'tiles' => [
                ['Average CPU', 'number', 3, 2, 'machines | show avg(cpu)'],
                ['Average memory', 'number', 3, 2, 'machines | show avg(memory)'],
                ['Fullest disk', 'number', 3, 2, 'machines | show max(disk)'],
                ['Sent', 'number', 3, 2, 'machines | show sum(sent)'],
                ['CPU by machine', 'line', 6, 4, 'machines | show avg(cpu) by machine | top 8'],
                ['Memory by machine', 'line', 6, 4, 'machines | show avg(memory) by machine | top 8'],
                ['Network', 'area', 6, 4, 'machines | show rate(received), rate(sent)'],
                ['Load by machine', 'line', 6, 4, 'machines | show avg(load) by machine | top 8'],
                ['Fullest disks', 'list', 4, 5, 'machines | show max(disk) by machine'],
                ['Every machine', 'table', 8, 5, 'machines | show avg(cpu), avg(memory), max(disk), avg(load) by machine | top 100'],
            ]],
            'containers' => ['name' => 'What uses the most', 'about' => 'CPU and memory for every app and service, minute by minute.', 'back' => '6h', 'tiles' => [
                ['CPU by app', 'area', 6, 4, 'apps | show all(cpu) by app | top 8'],
                ['Memory by app', 'area', 6, 4, 'apps | show all(memory) by app | top 8'],
                ['Most CPU', 'list', 6, 5, 'apps | show max(cpu) by app, machine'],
                ['Most memory', 'list', 6, 5, 'apps | show max(memory) by app, machine'],
            ]],
            'logs' => ['name' => 'Logs and errors', 'about' => 'Which apps write the most, and where the errors come from.', 'back' => '24h', 'tiles' => [
                ['Lines', 'number', 4, 2, 'logs | show count()'],
                ['Error lines', 'number', 4, 2, 'logs | show errors()'],
                ['Share that are errors', 'number', 4, 2, 'logs | show error_rate()'],
                ['Lines by level', 'bars', 6, 4, 'logs | show count() by level'],
                ['Error lines by app', 'bars', 6, 4, 'logs | show errors() by app'],
                ['Noisiest apps', 'list', 6, 5, 'logs | show count() by app'],
                ['Errors by app and machine', 'table', 6, 5, 'logs | show errors(), count(), error_rate() by app, machine | top 25'],
            ]],
            'sites' => ['name' => 'Sites and uptime', 'about' => 'Traffic to every site, what it was answered with, and your monitors.', 'back' => '24h', 'tiles' => [
                ['Visitors', 'number', 3, 2, 'sites | show visitors()'],
                ['Requests', 'number', 3, 2, 'sites | show count()'],
                ['Failure rate', 'number', 3, 2, 'sites | show error_rate()'],
                ['Uptime', 'number', 3, 2, 'checks | show uptime()'],
                ['Requests by site', 'area', 6, 4, 'sites | show count() by app | top 8'],
                ['How they were answered', 'bars', 6, 4, 'sites | show ok(), redirects(), not_found(), errors()'],
                ['Response time by monitor', 'line', 6, 4, 'checks | show avg(duration) by monitor | top 8'],
                ['Every monitor', 'table', 6, 4, 'checks | show uptime(), avg(duration), errors() by monitor | bottom 50'],
            ]],
            'work' => ['name' => 'Deploys and jobs', 'about' => 'What ran on your machines, how long it took and who started it.', 'back' => '7d', 'tiles' => [
                ['Jobs', 'number', 4, 2, 'jobs | show count()'],
                ['Failure rate', 'number', 4, 2, 'jobs | show error_rate()'],
                ['Average time', 'number', 4, 2, 'jobs | show avg(duration)'],
                ['Jobs by kind', 'bars', 6, 4, 'jobs | show count() by kind'],
                ['Failed jobs by kind', 'bars', 6, 4, 'jobs | show errors() by kind'],
                ['Slowest', 'table', 6, 5, 'jobs | show avg(duration), max(duration), count() by app, kind | top 25'],
                ['Who did what', 'list', 6, 5, 'activity | where person != "" | show count() by person'],
            ]],
        ];
    }

    /** @return list<array{key: string, name: string, about: string, charts: list<array{0: string, 1: int, 2: int}>, sources: list<string>}> */
    public static function props(): array
    {
        return array_map(fn (string $key, array $one) => ['key' => $key, 'name' => $one['name'], 'about' => $one['about'], 'charts' => array_map(fn (array $tile) => [$tile[1], $tile[2], $tile[3]], $one['tiles']), 'sources' => array_values(array_unique(array_map(fn (array $tile) => strtok($tile[4], ' ') ?: '', $one['tiles'])))], array_keys(self::all()), self::all());
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::all());
    }

    /** @return array{name: string, description: string, looks_back: string, tiles: list<array<string, mixed>>} */
    public static function make(string $key): array
    {
        $one = self::all()[$key];

        return ['name' => $one['name'], 'description' => $one['about'], 'looks_back' => $one['back'],
            'tiles' => array_map(fn (array $tile, int $i) => ['id' => $key.'-'.($i + 1), 'kind' => 'chart', 'title' => __($tile[0]), 'chart' => $tile[1], 'w' => $tile[2], 'h' => $tile[3], 'ask' => $tile[4]], $one['tiles'], array_keys($one['tiles']))];
    }

    /**
     * What would go with these charts on a whole page: from the templates
     * about the same thing, kept to what these are all about.
     *
     * @param  list<Tile>  $tiles
     * @return list<array{title: string, chart: string, query: string}>
     */
    public static function besides(array $tiles, Workspace $workspace): array
    {
        $queries = array_filter(array_column($tiles, 'query'), fn (array $one) => isset($one['source']));
        if ($queries === []) {
            return [];
        }
        $sources = array_count_values(array_column($queries, 'source'));
        arsort($sources);
        $source = (string) array_key_first($sources);
        $about = array_values(array_filter($queries, fn (array $one) => $one['source'] === $source));
        $same = array_values(array_filter($about[0]['where'] ?? [], fn (array $condition) => array_all($about, fn (array $one) => in_array($condition, $one['where'] ?? [], false))));
        $only = array_column(array_filter($same, fn (array $condition) => $condition['op'] === '=='), 'field');

        $says = fn (array $tile) => Layout::says($tile['chart'] ?? 'line');
        $have = array_count_values(array_map($says, array_filter($tiles, fn (array $tile) => $tile['kind'] === 'chart')));
        $short = ['now' => 4 - ($have['now'] ?? 0), 'over' => 2 - ($have['over'] ?? 0), 'where' => 2 - ($have['where'] ?? 0)];
        $shape = fn (string $as, array $query) => json_encode([$as, $query['show'], $query['by']]);
        $there = array_map(fn (array $tile) => $shape($says($tile), $tile['query']), array_values(array_filter($tiles, fn (array $tile) => ($tile['query']['source'] ?? null) === $source)));

        $scope = new Scope($workspace);
        $more = [];
        foreach (array_merge(...array_column(array_values(self::all()), 'tiles')) as [$title, $chart, , , $text]) {
            $as = Layout::says($chart);
            $query = Query::from(Ask::read(['text' => $text])[0], $scope);
            if ($query->source !== $source || $short[$as] < 1 || array_intersect(array_column($query->where, 'field'), array_column($same, 'field')) !== []) {
                continue;
            }
            $by = array_values(array_diff($query->by, $only));
            $query = $query->splitBy($by, $query->limit)->and($same);
            if (($as === 'where' && $by === []) || in_array($key = $shape($as, $query->toArray()), $there, true)) {
                continue;
            }
            $there[] = $key;
            $short[$as]--;
            $title = $by === [] ? (string) preg_replace('/ by '.implode('|', [...array_map(preg_quote(...), $only), '$^']).'$/', '', $title) : $title;
            $more[] = ['title' => $title, 'chart' => $chart, 'query' => str_replace("\n", ' ', QueryText::write($query))];
        }

        return $more;
    }
}
