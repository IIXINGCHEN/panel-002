<?php

namespace App\Mcp\Tools\Explore;

use App\Models\ChartDashboard;
use App\Support\Explore\Readout;

/**
 * What a dashboard would look like, for whoever is asked to approve it.
 *
 * @phpstan-import-type Tile from ChartDashboard
 * @phpstan-import-type Read from Readout
 */
final class Shown
{
    /**
     * @param  list<Tile>  $tiles
     * @param  list<Read>  $read
     * @param  array<string, 'new'|'changed'>  $marks  by chart id
     * @param  list<string>  $gone  titles of the charts that go
     * @return array<string, mixed>
     */
    public static function dashboard(string $name, array $tiles, array $read, array $marks = [], array $gone = []): array
    {
        $read = array_column($read, null, 'id');
        $new = array_values(array_filter($tiles, fn (array $tile) => $marks === [] || isset($marks[$tile['id']])));
        $empty = array_values(array_filter($new, fn (array $tile) => $read[$tile['id']]['empty'] ?? false));
        $always = array_values(array_filter($new, fn (array $tile) => in_array('error_rate()', $tile['query']['show'] ?? [], true) && array_any($tile['query']['where'] ?? [], fn (array $one) => $one['field'] === 'status')));
        $named = fn (array $some) => implode(', ', array_map(fn (array $tile) => '“'.$tile['title'].'”', array_slice($some, 0, 8)));

        return array_filter([
            'kind' => 'dashboard',
            'name' => $name,
            'charts' => array_map(fn (array $tile) => array_filter([
                'title' => $tile['title'], 'kind' => $tile['kind'], 'chart' => $tile['chart'] ?? null, 'w' => $tile['w'], 'h' => $tile['h'],
                'shows' => $read[$tile['id']]['shows'] ?? $read[$tile['id']]['error'] ?? null, 'mark' => $marks[$tile['id']] ?? null,
            ], fn (mixed $value) => $value !== null), $tiles),
            'gone' => $gone,
            // Sent back to whoever wrote it, once: a chart of nothing is most often a wrong name.
            'check' => [
                ...($empty === [] ? [] : ['These charts have nothing to show: '.$named($empty).'. Check the names and fields they filter by, or take them out if there’s no data for them. If they’re meant to be empty for now, call this again as it is.']),
                ...($always === [] ? [] : ['error_rate() is how many of all requests failed, so filtering by status first makes it wrong: '.$named($always).'. Take the status filter out of it, or show errors() or count() instead.']),
            ],
        ], fn (mixed $value) => $value !== []);
    }
}
