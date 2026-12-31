<?php

namespace App\Mcp\Tools;

use App\Mcp\ToolGroup;
use App\Mcp\Tools\Explore\CreateChartAlert;
use App\Mcp\Tools\Explore\CreateDashboard;
use App\Mcp\Tools\Explore\ExplainChange;
use App\Mcp\Tools\Explore\GetDashboard;
use App\Mcp\Tools\Explore\GetQueryReference;
use App\Mcp\Tools\Explore\GetTrace;
use App\Mcp\Tools\Explore\ListChartAlerts;
use App\Mcp\Tools\Explore\ListDashboards;
use App\Mcp\Tools\Explore\ListTraces;
use App\Mcp\Tools\Explore\QueryData;
use App\Mcp\Tools\Explore\SendMetrics;
use App\Mcp\Tools\Explore\UpdateChartAlert;
use App\Mcp\Tools\Explore\UpdateDashboard;

final class ExploreTools implements ToolGroup
{
    public static function tools(): array
    {
        return [
            GetQueryReference::class,
            QueryData::class,
            ExplainChange::class,
            ListDashboards::class,
            GetDashboard::class,
            CreateDashboard::class,
            UpdateDashboard::class,
            ListChartAlerts::class,
            CreateChartAlert::class,
            UpdateChartAlert::class,
            ListTraces::class,
            GetTrace::class,
            SendMetrics::class,
        ];
    }
}
