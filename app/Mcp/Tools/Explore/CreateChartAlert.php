<?php

namespace App\Mcp\Tools\Explore;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\ChartAlert;
use App\Support\Explore\Ask;
use App\Support\Explore\ChartAlerts;

final class CreateChartAlert extends Tool
{
    public function name(): string
    {
        return 'create_chart_alert';
    }

    public function title(): string
    {
        return 'Add an alert on a chart';
    }

    public function description(): string
    {
        return 'Watches a query’s first figure and tells the workspace when it goes past a limit, the way its other alerts go out (see get_alert_settings). Give the query as text (try it with query_data first), above or below, and the limit in the figure’s unit: ms, bytes, percent from 0 to 100, or a count. '
            .'looks_back is how much time each check covers (5m to 24h, default 15m) and every is how often it’s checked in seconds (default 60). When the query is split with by, the group furthest past the limit counts. It takes two checks in a row to go off, and it says so again when it’s back within the limit.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'name' => Schema::string('What to call it, like “Checkout is slow”.', null, 80),
            'query' => Schema::string('The query, as text.', null, 4000),
            'side' => Schema::string('Which side of the limit is a problem.', ['above', 'below']),
            'limit' => ['type' => 'number', 'description' => 'The limit, in the figure’s unit.'],
            'looks_back' => Schema::string('How much time each check covers, like 15m or 1h.', null, 6),
            'every' => ['type' => 'integer', 'description' => 'Seconds between checks.', 'enum' => ChartAlert::EVERY],
        ], ['name', 'query', 'side', 'limit']);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $workspace = $context->workspace;
        $arguments = Asking::named($arguments);
        $this->validate($arguments, ['name' => ['required', 'string', 'max:80'], 'query' => ['required', 'string', 'max:4000']]);
        if ($workspace->chartAlerts()->count() >= ChartAlerts::MOST) {
            throw new ToolError('This workspace has '.ChartAlerts::MOST.' alerts on charts, the most it can have. Delete one first.');
        }
        $alert = Asking::told(function () use ($arguments, $workspace, $context): ChartAlert {
            [$query, $range] = Ask::read(['text' => $arguments['query']]);

            return $workspace->chartAlerts()->create([...ChartAlerts::validate([
                'name' => $arguments['name'], 'query' => $query, 'looks_back' => $arguments['looks_back'] ?? $range ?? '15m',
                'limit_side' => $arguments['side'] ?? null, 'limit_value' => $arguments['limit'] ?? null, 'every' => $arguments['every'] ?? 60,
            ], $workspace), 'user_id' => $context->user->id, 'next_at' => now()]);
        });
        $context->record('chart_alert.add', $alert->name, meta: ['alert_id' => $alert->id]);

        return ['id' => $alert->id, 'name' => $alert->name, 'url' => $workspace->url('/monitors/alerts/'.$alert->id), 'note' => 'The first check runs within a minute.'];
    }
}
