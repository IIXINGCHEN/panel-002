<?php

namespace App\Mcp\Tools\Explore;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\ToolError;
use App\Models\ChartAlert;
use App\Models\ChartDashboard;
use App\Models\Workspace;
use App\Support\Assistant\AgentChat;
use App\Support\Explore\Ask;
use App\Support\Explore\ExploreError;
use App\Support\Explore\Query;
use App\Support\Explore\QueryHelp;
use App\Support\Explore\Scope;
use App\Support\Explore\Tiles;
use App\Support\Explore\Window;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/** What the monitoring tools have in common: charts as an AI writes them, and what's wrong with a query. */
final class Asking
{
    public const string EXAMPLE = QueryHelp::EXAMPLE;

    /** Columns and rows each kind of chart looks right at, when nobody said. */
    private const array SIZES = ['number' => [3, 2], 'list' => [4, 5], 'table' => [12, 5]];

    /** What other tools call the ways to draw a chart. */
    private const array KNOWN_AS = [
        'pie' => 'list', 'donut' => 'list', 'doughnut' => 'list', 'bar' => 'list', 'bar_list' => 'list', 'ranking' => 'list', 'toplist' => 'list',
        'column' => 'bars', 'columns' => 'bars', 'histogram' => 'bars', 'stat' => 'number', 'gauge' => 'number', 'single' => 'number', 'value' => 'number', 'metric' => 'number', 'counter' => 'number',
        'timeseries' => 'line', 'time_series' => 'line', 'lines' => 'line', 'graph' => 'line', 'stacked' => 'area', 'heatmap' => 'heat',
    ];

    /**
     * Charts named the way other tools name them, and words with ordinary
     * spaces between them.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public static function named(array $arguments, string ...$lists): array
    {
        array_walk_recursive($arguments, function (mixed &$value): void {
            $value = is_string($value) ? AgentChat::plain($value) : $value;
        });
        foreach ($lists as $list) {
            if (is_array($arguments[$list] ?? null)) {
                $arguments[$list] = array_map(fn (mixed $one) => is_array($one) && is_string($one['chart'] ?? null)
                    ? [...$one, 'chart' => self::KNOWN_AS[mb_strtolower($one['chart'])] ?? mb_strtolower($one['chart'])] : $one, $arguments[$list]);
            }
        }

        return $arguments;
    }

    /**
     * What's wrong with a query, said to whoever wrote it.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function told(Closure $work): mixed
    {
        try {
            return $work();
        } catch (ExploreError $e) {
            throw new ToolError($e->getMessage().($e->at === null ? '' : ' (at character '.($e->at + 1).')').' get_query_reference lists everything a query can use.');
        } catch (ValidationException $e) {
            throw new ToolError(implode(' ', array_merge(...array_values($e->errors()))));
        }
    }

    /**
     * A chart as it's written for the tools that make dashboards.
     *
     * @param  array<string, array<string, mixed>>  $more
     * @param  list<string>  $required
     * @return array<string, mixed>
     */
    public static function chart(array $more = [], array $required = ['title']): array
    {
        return Schema::object([
            ...$more,
            'title' => Schema::string('What it shows, in a few plain words.', null, 100),
            'query' => Schema::string('The query, as text.', null, 4000),
            'chart' => Schema::string('How to draw it (default line).', Tiles::CHARTS),
            'about' => Schema::string('A line under the title’s info button for someone who has never seen it: what it means and when to worry.', null, Tiles::ABOUT),
            'note' => Schema::string('Words instead of a chart: a heading or how to read the charts under it. Leave query out.', null, 2000),
            'range' => Schema::string('Its own time, like 7d, when it shouldn’t follow the dashboard’s.', null, 6),
            'width' => Schema::integer('Columns out of 12. Leave it out for what suits the chart: 3 for a number, 6 for a line, 4 for a list, 12 for a table.', 2, Tiles::COLUMNS),
            'height' => Schema::integer('Rows. Leave it out for what suits the chart.', 1, 12),
        ], $required);
    }

    /** @return array<string, list<mixed>> */
    public static function rules(string $at, bool $new): array
    {
        return [
            $at => ['nullable', 'array', 'max:'.Tiles::MOST],
            "{$at}.*.title" => [$new ? 'required' : 'nullable', 'string', 'max:100'],
            "{$at}.*.query" => ['nullable', ...($new ? ["required_without:{$at}.*.note"] : []), 'string', 'max:4000'],
            "{$at}.*.note" => ['nullable', 'string', 'max:2000'],
            "{$at}.*.chart" => ['nullable', 'string', Rule::in(Tiles::CHARTS)],
            "{$at}.*.about" => ['nullable', 'string', 'max:'.Tiles::ABOUT],
            "{$at}.*.range" => ['nullable', 'string', 'max:6'],
            "{$at}.*.width" => ['nullable', 'integer', 'between:2,'.Tiles::COLUMNS],
            "{$at}.*.height" => ['nullable', 'integer', 'between:1,12'],
        ];
    }

    /**
     * What Tiles checks, from a chart as it was written.
     *
     * @param  array<string, mixed>  $one
     * @return array<string, mixed>
     */
    private static function tile(array $one): array
    {
        $chart = filled($one['query'] ?? null);
        [$w, $h] = $chart ? self::SIZES[$one['chart'] ?? 'line'] ?? [6, 4] : [Tiles::COLUMNS, 2];
        $size = ['title' => $one['title'], 'w' => $one['width'] ?? $w, 'h' => $one['height'] ?? $h];

        return $chart
            ? ['kind' => 'chart', ...$size, 'ask' => $one['query'], 'chart' => $one['chart'] ?? 'line', 'range' => $one['range'] ?? null, 'about' => $one['about'] ?? null]
            : ['kind' => 'note', ...$size, 'text' => $one['note'] ?? ''];
    }

    /**
     * What Tiles checks, with everything that's wrong said at once: one
     * mistake at a time is a round trip for each.
     *
     * @param  list<array<string, mixed>>  $charts
     * @return list<array<string, mixed>>
     */
    public static function tiles(array $charts, Workspace $workspace): array
    {
        $scope = new Scope($workspace);
        $wrong = [];
        foreach ($charts as $one) {
            $query = $one['query'] ?? null;
            if (! is_string($query) || $query === '') {
                continue;
            }
            try {
                Query::from(Ask::read(['text' => $query])[0], $scope);
            } catch (ExploreError $e) {
                $wrong[] = '“'.($one['title'] ?? $query).'”: '.$e->getMessage().($e->at === null ? '' : ' It goes wrong at “'.mb_substr($query, $e->at, 24).'”.');
            }
        }
        if ($wrong !== []) {
            throw new ToolError('These queries don’t work. '.implode(' ', $wrong).' The other charts are fine: send them again as they are.');
        }

        return array_map(self::tile(...), $charts);
    }

    public static function dashboard(McpContext $context, mixed $reference): ChartDashboard
    {
        return self::pick($context->workspace->chartDashboards()->orderBy('name')->get(), $reference, 'dashboard', 'list_dashboards');
    }

    public static function alert(McpContext $context, mixed $reference): ChartAlert
    {
        return self::pick($context->workspace->chartAlerts()->orderBy('name')->get(), $reference, 'chart alert', 'list_chart_alerts');
    }

    /**
     * @template T of Model
     *
     * @param  Collection<int, T>  $all
     * @return T
     */
    private static function pick(Collection $all, mixed $reference, string $what, string $list): Model
    {
        $reference = is_scalar($reference) ? trim((string) $reference) : '';
        $named = [];
        foreach ($all as $one) {
            if ((string) $one->getKey() === $reference) {
                return $one;
            }
            if (mb_strtolower((string) $one->getAttribute('name')) === mb_strtolower($reference)) {
                $named[] = $one;
            }
        }
        if (count($named) > 1) {
            throw new ToolError("There’s more than one {$what} called “{$reference}”: use its id, one of ".implode(', ', array_map(fn (Model $one) => $one->getKey(), $named)).'.');
        }

        return $named[0] ?? throw new ToolError("There’s no {$what} “{$reference}”. {$list} shows them.");
    }

    public static function looksBack(?string $range): ?string
    {
        if ($range !== null && Window::seconds($range) === null) {
            throw new ToolError('looks_back has to be from 5 minutes to 90 days, like 6h, 24h or 7d.');
        }

        return $range;
    }

    /** A time as an AI writes it: 2026-01-31T14:05:00Z, or seconds since 1970. */
    public static function time(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_numeric($value)) {
            return (int) $value;
        }
        try {
            return CarbonImmutable::parse((string) $value, 'UTC')->getTimestamp();
        } catch (Throwable) {
            throw new ToolError("“{$value}” isn’t a time. Write it like 2026-01-31T14:05:00Z.");
        }
    }

    public static function iso(int $at): string
    {
        return CarbonImmutable::createFromTimestampUTC($at)->toIso8601ZuluString();
    }
}
