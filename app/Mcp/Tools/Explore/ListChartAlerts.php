<?php

namespace App\Mcp\Tools\Explore;

use App\Mcp\McpContext;
use App\Mcp\Tool;
use App\Models\ChartAlert;
use App\Support\Explore\Scope;

final class ListChartAlerts extends Tool
{
    public function name(): string
    {
        return 'list_chart_alerts';
    }

    public function title(): string
    {
        return 'List alerts on charts';
    }

    public function description(): string
    {
        return 'The alerts people put on charts: what each one watches, its limit, whether it’s past it now, and the last few times it was, with what stood out then. Ones past their limit come first.';
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $scope = new Scope($context->workspace);

        return ['alerts' => $context->workspace->chartAlerts()->orderByRaw("case state when 'over' then 0 else 1 end")->orderBy('name')->get()
            ->map(fn (ChartAlert $alert) => AlertView::of($alert, $context->workspace, $scope))->all()];
    }
}
