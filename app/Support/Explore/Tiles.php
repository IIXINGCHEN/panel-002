<?php

namespace App\Support\Explore;

use App\Models\ChartDashboard;
use App\Models\Workspace;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * What's on a dashboard: charts and notes, checked before they're kept.
 *
 * @phpstan-import-type Tile from ChartDashboard
 */
final class Tiles
{
    public const int MOST = 40;

    /** @var list<string> */
    public const array CHARTS = ['line', 'area', 'bars', 'list', 'number', 'table', 'heat'];

    public const int COLUMNS = 12;

    /** A line saying what a chart shows. */
    public const int ABOUT = 240;

    /**
     * @param  array<mixed>  $input
     * @param  list<Tile>  $was  what's kept now: a chart nobody touched is left alone, even when what it's about is gone
     * @return list<Tile>
     *
     * @throws ValidationException
     */
    public static function check(array $input, Workspace $workspace, array $was = []): array
    {
        if (count($input) > self::MOST) {
            throw ValidationException::withMessages(['tiles' => 'A dashboard can have up to '.self::MOST.' charts.']);
        }
        $scope = new Scope($workspace);
        $was = array_column($was, null, 'id');
        $tiles = [];
        foreach (array_values($input) as $i => $one) {
            $one = is_array($one) ? $one : [];
            $id = is_string($one['id'] ?? null) && preg_match('/^[\w-]{1,40}$/', $one['id']) === 1 && ! isset($tiles[$one['id']]) ? $one['id'] : Str::lower(Str::random(12));
            $title = mb_substr(trim(is_string($one['title'] ?? null) ? $one['title'] : ''), 0, 100);
            $size = ['w' => self::between($one['w'] ?? null, 2, self::COLUMNS, 6), 'h' => self::between($one['h'] ?? null, 1, 12, 4)];
            if (($one['kind'] ?? null) === 'note') {
                $tiles[$id] = ['id' => $id, 'kind' => 'note', 'title' => $title, ...$size, 'text' => mb_substr(is_string($one['text'] ?? null) ? $one['text'] : '', 0, 2000)];

                continue;
            }
            $range = is_string($one['range'] ?? null) && Window::seconds($one['range']) !== null ? $one['range'] : null;
            $chart = in_array($one['chart'] ?? null, self::CHARTS, true) ? $one['chart'] : 'line';
            $old = $was[$id] ?? null;
            if ($old !== null && ($old['query'] ?? null) == ($one['query'] ?? null) && ! isset($one['ask'])) {
                $query = $old['query'] ?? [];
            } else {
                try {
                    [$asked, $written] = Ask::read(['query' => $one['query'] ?? null, 'text' => $one['ask'] ?? null]);
                    $read = Query::from($asked, $scope);
                    $query = $read->toArray();
                    $chart = isset($one['ask']) ? self::suited($chart, $read, $scope) : $chart;
                    $range = $written ?? $range;
                } catch (ExploreError $e) {
                    throw ValidationException::withMessages(["tiles.{$i}" => ($title === '' ? '' : "{$title}: ").$e->getMessage()]);
                }
            }
            $tiles[$id] = ['id' => $id, 'kind' => 'chart', 'title' => $title, ...$size, 'chart' => $chart, 'query' => $query, 'range' => $range,
                ...(is_string($one['about'] ?? null) && trim($one['about']) !== '' ? ['about' => mb_substr(trim($one['about']), 0, self::ABOUT)] : [])];
        }

        return array_values($tiles);
    }

    /** How a written query is drawn when what was asked for can't show it: averages don't stack, and one figure is no list. */
    private static function suited(string $chart, Query $query, Scope $scope): string
    {
        $source = Sources::make($query->source, $scope);
        $figures = array_filter(array_map(fn (string $key) => $source->measure($key, $query), $query->show));
        if (array_any($figures, fn (Measure $one) => $one->spread !== null)) {
            return 'heat';
        }
        $stacks = array_all($figures, fn (Measure $one) => $one->adds);

        return match (true) {
            $query->by === [] => match ($chart) {
                'list', 'table' => 'number',
                'heat' => 'line',
                'bars' => $stacks ? 'bars' : 'line',
                default => $chart,
            },
            $chart === 'number' => 'list',
            $chart === 'heat', $chart === 'area' && ! $stacks => 'line',
            $chart === 'bars' && ! $stacks => 'list',
            default => $chart,
        };
    }

    private static function between(mixed $value, int $least, int $most, int $otherwise): int
    {
        return is_numeric($value) ? max($least, min($most, (int) $value)) : $otherwise;
    }

    /**
     * A dashboard's filters, which go on every chart that has the field.
     *
     * @param  array<mixed>  $input
     * @return list<array{field: string, op: string, value: mixed}>
     */
    public static function filters(array $input): array
    {
        $filters = [];
        foreach (array_slice(array_values($input), 0, Query::CONDITIONS) as $one) {
            $value = is_array($one) ? ($one['value'] ?? null) : null;
            $value = is_array($value) ? array_values(array_map(fn (mixed $v) => mb_substr((string) $v, 0, 300), array_filter(array_slice($value, 0, 50), is_scalar(...)))) : $value;
            if (! is_array($one) || preg_match('/^[\w.\-\/]{1,100}$/', (string) ($one['field'] ?? '')) !== 1 || ! in_array($one['op'] ?? null, ['==', '!=', 'contains', '!contains'], true) || (! is_scalar($value) && ! is_array($value)) || $value === []) {
                continue;
            }
            $filters[] = ['field' => (string) $one['field'], 'op' => (string) $one['op'], 'value' => is_string($value) ? mb_substr($value, 0, 300) : $value];
        }

        return $filters;
    }
}
