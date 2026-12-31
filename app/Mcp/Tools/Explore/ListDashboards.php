<?php

namespace App\Mcp\Tools\Explore;

use App\Mcp\McpContext;
use App\Mcp\Tool;
use App\Models\ChartDashboard;
use App\Support\Explore\DashboardTemplates;
use App\Support\Explore\Query;
use App\Support\Explore\QueryText;
use App\Support\Explore\Scope;
use Throwable;

final class ListDashboards extends Tool
{
    public function name(): string
    {
        return 'list_dashboards';
    }

    public function title(): string
    {
        return 'List dashboards';
    }

    public function description(): string
    {
        return 'The dashboards people made in Monitoring, with each chart’s title and query, and the templates create_dashboard can start from.';
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $scope = new Scope($context->workspace);

        return [
            'dashboards' => $context->workspace->chartDashboards()->orderBy('name')->get()->map(fn (ChartDashboard $one) => [
                'id' => $one->id, 'name' => $one->name, 'description' => $one->description, 'url' => $context->workspace->url('/monitors/dashboards/'.$one->id),
                'charts' => array_values(array_map(fn (array $tile) => ['title' => $tile['title'], 'chart' => $tile['chart'] ?? 'line', 'query' => self::text($tile['query'] ?? [], $scope)], array_filter($one->tiles, fn (array $tile) => $tile['kind'] === 'chart'))),
            ])->all(),
            'templates' => array_map(fn (array $one) => ['template' => $one['key'], 'name' => $one['name'], 'about' => $one['about']], DashboardTemplates::props()),
        ];
    }

    /** @param  array<string, mixed>  $query */
    private static function text(array $query, Scope $scope): ?string
    {
        try {
            return QueryText::write(Query::from($query, $scope));
        } catch (Throwable) {
            return null;
        }
    }
}
