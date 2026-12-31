<?php

namespace App\Support\Explore;

use App\Models\ChartDashboard;
use App\Models\Workspace;

/**
 * What each chart on a dashboard shows right now, in words, for whoever
 * can't see it: an AI asked to explain it, or to check what it's put together.
 *
 * @phpstan-import-type Tile from ChartDashboard
 *
 * @phpstan-type Read array{id: string, title: string, chart?: string, query?: string, range?: string, shows?: string, about?: string, note?: string, groups?: list<string>, empty?: bool, error?: string}
 */
final class Readout
{
    private const int SECONDS = 3;

    private const float BUDGET = 12.0;

    private const int GROUPS = 6;

    /**
     * @param  list<Tile>  $tiles
     * @param  list<array{field: string, op: string, value: mixed}>  $filters
     * @return list<Read>
     */
    public static function of(Workspace $workspace, array $tiles, string $looksBack, array $filters = []): array
    {
        $started = hrtime(true);
        $ask = new Ask($workspace);
        $ask->explore->seconds = self::SECONDS;
        $read = [];
        foreach ($tiles as $tile) {
            $one = ['id' => $tile['id'], 'title' => $tile['title']];
            if ($tile['kind'] === 'note') {
                $read[] = [...$one, 'note' => (string) ($tile['text'] ?? '')];

                continue;
            }
            $one += ['chart' => $tile['chart'] ?? 'line', 'range' => $tile['range'] ?? $looksBack];
            filled($tile['about'] ?? null) && $one['about'] = (string) $tile['about'];
            if ((hrtime(true) - $started) / 1e9 > self::BUDGET) {
                $read[] = [...$one, 'error' => 'Not worked out: there wasn’t time for them all.'];

                continue;
            }
            try {
                $said = $ask->answer(['query' => $tile['query'] ?? [], 'range' => $one['range'], 'filters' => $filters, 'compare' => true]);
                $read[] = [...$one, 'query' => str_replace("\n", ' ', $said['text']), ...self::figures($said['answer'])];
            } catch (ExploreError $e) {
                $read[] = [...$one, 'error' => $e->getMessage()];
            }
        }

        return $read;
    }

    /**
     * @param  array<string, mixed>  $answer
     * @return array{shows: string, groups?: list<string>, empty?: bool}
     */
    public static function figures(array $answer): array
    {
        $figures = $answer['figures'];
        $name = fn (array $figure) => $figure['of'] === null ? $figure['label'] : $figure['of'].' '.$figure['label'];
        $said = [];
        foreach ($figures as $i => $figure) {
            $was = $answer['before'][$i] ?? null;
            $said[] = $name($figure).' '.Units::show($answer['totals'][$i], $figure['unit']).($was === null ? '' : ' ('.Units::show($was, $figure['unit']).' in the same time before)');
        }
        $groups = [];
        foreach (array_slice($answer['groups'], 0, self::GROUPS) as $group) {
            $values = array_map(fn (?float $value, array $figure) => Units::show($value, $figure['unit']), array_slice($group['values'], 0, count($figures)), $figures);
            $groups[] = implode(', ', array_map(fn (?string $one) => $one ?? 'no name', $group['names'])).': '.implode(', ', $values);
        }
        $nothing = array_filter($answer['totals'], fn (?float $value) => $value !== null && $value !== 0.0) === [];

        return array_filter([
            'shows' => implode('; ', $said),
            'groups' => $groups,
            // No failures is a good answer; no requests at all is a chart of nothing.
            'empty' => $nothing && ! str_starts_with($figures[0]['key'], 'error') && $answer['groups'] === [],
        ], fn (mixed $value) => $value !== [] && $value !== false);
    }
}
