<?php

namespace App\Mcp\Tools\Explore;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Tool;
use App\Models\OtelSeries;
use App\Support\Explore\Query;
use App\Support\Explore\Scope;
use App\Support\Explore\Sources;
use App\Support\Explore\Tiles;
use Illuminate\Validation\Rule;

final class GetQueryReference extends Tool
{
    public function name(): string
    {
        return 'get_query_reference';
    }

    public function title(): string
    {
        return 'What queries can ask about';
    }

    public function description(): string
    {
        return 'Everything query_data, create_dashboard and create_chart_alert can ask about: each source (app requests, database queries and calls out, traces, your own metrics, machines, apps, logs, sites, monitor checks, jobs, activity) with its figures, its fields and how many days it goes back, how a query is written, and the names of the workspace’s own metrics. Read it before writing a query.';
    }

    public function inputSchema(): array
    {
        return Schema::object(['source' => Schema::string('Only this source, like requests or machines.', Sources::keys())]);
    }

    public function readable(): int
    {
        return 10_000;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $only = $this->validate($arguments, ['source' => ['nullable', 'string', Rule::in(Sources::keys())]])['source'] ?? null;
        $scope = new Scope($context->workspace);

        return [
            'howToWrite' => [
                'example' => Asking::EXAMPLE,
                'steps' => [
                    'where' => 'field == "value", joined with and. Text: '.implode(' ', Query::OPS['text']).', or field in ("one", "two"). Numbers: '.implode(' ', Query::OPS['number']).'.',
                    'show' => 'one to '.Query::FIGURES.' figures, then by and up to '.Query::SPLITS.' fields to split by. The first figure decides the order.',
                    'top' => 'how many groups: top 10, or bottom 10 for the lowest. Up to '.Query::MOST.'.',
                    'last' => 'how far back: last 24h. From 5m to 90d.',
                ],
                'charts' => Tiles::CHARTS,
            ],
            'sources' => array_map(fn (array $source) => [
                'name' => $source['key'], 'about' => $source['about'], 'days' => $source['days'],
                'figures' => array_map(fn (array $figure) => $figure['key'].': '.($figure['of'] === null ? '' : $figure['of'].', ').$figure['label'].' ('.$figure['unit'].')', $source['figures']),
                'fields' => array_map(fn (array $field) => $field['key'].($field['filterOnly'] ? ' (where only)' : ''), $source['fields']),
            ], array_values(array_filter(Sources::catalogue($scope), fn (array $source) => $only === null || $source['key'] === $only))),
            'ownMetrics' => $scope->series()->groupBy('name')->take(100)->map(fn ($all, string $name) => [
                'metric' => $name, 'apps' => $all->pluck('service')->unique()->values()->all(), 'unit' => $all->first()->unit, 'about' => $all->first()->description,
                'labels' => $all->flatMap(fn (OtelSeries $one) => array_keys($one->labels ?? []))->unique()->values()->all(),
            ])->values()->all(),
        ];
    }
}
