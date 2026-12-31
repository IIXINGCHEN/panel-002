<?php

namespace App\Support\Explore;

use App\Models\ChartDashboard;

/**
 * Where charts go when nobody gave them a size: what says how things are
 * across the top, then how that moved, then where it happens, with every
 * row filled.
 *
 * @phpstan-import-type Tile from ChartDashboard
 */
final class Layout
{
    /** What each kind of chart is there to say. */
    private const array SAYS = ['number' => 'now', 'line' => 'over', 'area' => 'over', 'bars' => 'over', 'heat' => 'over', 'list' => 'where', 'table' => 'where'];

    /** @return 'now'|'over'|'where' */
    public static function says(string $chart): string
    {
        return self::SAYS[$chart] ?? 'over';
    }

    /**
     * A note starts a part of the page, and what's under it stays there.
     *
     * @param  list<Tile>  $tiles
     * @return list<Tile>
     */
    public static function of(array $tiles): array
    {
        $laid = $part = [];
        foreach ($tiles as $tile) {
            if ($tile['kind'] === 'note') {
                $laid = [...$laid, ...self::part($part), [...$tile, 'w' => Tiles::COLUMNS]];
                $part = [];
            } else {
                $part[] = $tile;
            }
        }

        return [...$laid, ...self::part($part)];
    }

    /**
     * @param  list<Tile>  $tiles
     * @return list<Tile>
     */
    private static function part(array $tiles): array
    {
        $of = fn (string $says) => array_values(array_filter($tiles, fn (array $tile) => self::says($tile['chart'] ?? 'line') === $says));
        [$now, $over, $where] = [$of('now'), $of('over'), $of('where')];
        $laid = [];
        if (count($now) === 1) {
            // One number has a chart beside it, not a row to itself.
            $height = $over === [] ? 5 : 4;
            $beside = $over === [] ? array_shift($where) : array_shift($over);
            if ($beside !== null) {
                $laid = [[...$now[0], 'w' => 3, 'h' => $height], [...$beside, 'w' => 9, 'h' => $height]];
                $now = [];
            }
        }
        // A table of three columns or fewer is no wider than a list.
        $wide = fn (array $tile) => ($tile['chart'] ?? null) === 'table' && count($tile['query']['show'] ?? []) + count($tile['query']['by'] ?? []) > 3;
        $lists = array_values(array_filter($where, fn (array $tile) => ! $wide($tile)));
        $tables = array_values(array_filter($where, $wide));
        $laid = [...$laid, ...self::rows($now, 4, 2), ...self::rows($over, 2, 4)];
        if (count($lists) === 1 && $tables !== []) {
            $laid = [...$laid, [...$lists[0], 'w' => 4, 'h' => 5], [...array_shift($tables), 'w' => 8, 'h' => 5]];
            $lists = [];
        }

        return [...$laid, ...self::rows($lists, 3, 5), ...self::rows($tables, 1, 5)];
    }

    /**
     * As even as they go, with no gap at the end of a row.
     *
     * @param  list<Tile>  $tiles
     * @param  int<1, 4>  $most  in a row
     * @return list<Tile>
     */
    private static function rows(array $tiles, int $most, int $height): array
    {
        $rows = (int) ceil(count($tiles) / $most);
        $laid = [];
        for ($row = 0; $row < $rows; $row++) {
            $here = array_splice($tiles, 0, (int) ceil(count($tiles) / ($rows - $row)));
            foreach ($here as $tile) {
                $laid[] = [...$tile, 'w' => intdiv(Tiles::COLUMNS, count($here)), 'h' => $height];
            }
        }

        return $laid;
    }
}
