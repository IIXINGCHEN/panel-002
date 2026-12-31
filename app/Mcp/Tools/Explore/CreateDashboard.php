<?php

namespace App\Mcp\Tools\Explore;

use App\Http\Controllers\ChartDashboardController;
use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\ChartDashboard;
use App\Support\Assistant\AgentChat;
use App\Support\Explore\DashboardTemplates;
use App\Support\Explore\Layout;
use App\Support\Explore\Readout;
use App\Support\Explore\Tiles;
use Illuminate\Validation\Rule;

/** @phpstan-import-type Tile from ChartDashboard */
final class CreateDashboard extends Tool
{
    public function name(): string
    {
        return 'create_dashboard';
    }

    public function title(): string
    {
        return 'Make a dashboard';
    }

    public function description(): string
    {
        return 'Makes a dashboard in Monitoring › Dashboards that everyone in the workspace can open. Give the charts, each with a title and a query written as text (get_query_reference says what can be asked), or a template from list_dashboards. '
            .'chart is how it’s drawn: line (over time), area (over time, adding up), bars (counts over time), list (the groups, biggest first), number (one figure), table (several figures for each group) or heat (only for spread(duration)). '
            .'Leave the sizes out and the page is laid out for you: numbers across the top, then charts over time, then lists and tables, with every row filled. A note starts a new part of the page. '
            .'A good one has six to ten charts: four numbers across the top that say whether things are all right, then how those changed over time, then lists and tables that say where (which request, which machine, which query). The answer has what each chart shows now.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'name' => Schema::string('What to call it.', null, 80),
            'description' => Schema::string('A line about it.', null, 200),
            'looks_back' => Schema::string('How far back its charts go, like 6h, 24h (the default) or 7d.', null, 6),
            'template' => Schema::string('Start from this template instead of giving charts.', DashboardTemplates::keys()),
            'charts' => Schema::array(Asking::chart(), 'The charts, in order.', Tiles::MOST),
        ]);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function callTitle(array $arguments): string
    {
        $name = is_string($arguments['name'] ?? null) ? AgentChat::plain($arguments['name']) : '';

        return $name === '' ? $this->title() : "Make the dashboard “{$name}”";
    }

    public function preview(McpContext $context, array $arguments): array
    {
        $made = $this->made($context, $arguments);
        $shown = Shown::dashboard($made['name'], $made['tiles'], Readout::of($context->workspace, $made['tiles'], $made['looks_back']));
        $says = array_count_values(array_map(fn (array $tile) => $tile['kind'] === 'note' ? 'note' : Layout::says($tile['chart'] ?? 'line'), $made['tiles']));
        if (count($made['tiles']) - ($says['note'] ?? 0) < 6 || ($says['over'] ?? 0) === 0 || ($says['where'] ?? 0) === 0) {
            $more = DashboardTemplates::besides($made['tiles'], $context->workspace);
            $shown['check']['thin'] = 'That’s thin for a whole page: a good one has four numbers across the top, two or more charts over time, and a list or a table of where it happens. '
                .($more === [] ? 'Call this again with what’s missing added.' : 'Call this again with the charts you have and these: '.implode('; ', array_map(fn (array $one) => "{$one['chart']} “{$one['title']}”: {$one['query']}", $more)).'.')
                .' If they asked for just what you have, call it again as it is.';
            // One or two charts may well be all that was asked for.
            if ($more !== [] && count($made['tiles']) > 2) {
                $shown['instead'] = [...$arguments, 'charts' => [...array_values($arguments['charts'] ?? []), ...$more]];
            }
        }

        return $shown;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $dashboard = $context->workspace->chartDashboards()->create([...$this->made($context, $arguments), 'user_id' => $context->user->id]);
        $context->record('chart_dashboard.add', $dashboard->name);

        return [
            'id' => $dashboard->id, 'name' => $dashboard->name, 'url' => $context->workspace->url('/monitors/dashboards/'.$dashboard->id),
            'charts' => Readout::of($context->workspace, $dashboard->tiles, $dashboard->looks_back),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{name: string, description: string|null, looks_back: string, tiles: list<Tile>}
     */
    private function made(McpContext $context, array $arguments): array
    {
        $data = $this->validate(Asking::named($arguments, 'charts'), [
            'name' => ['nullable', 'required_without:template', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:200'],
            'looks_back' => ['nullable', 'string', 'max:6'],
            'template' => ['nullable', 'string', Rule::in(DashboardTemplates::keys())],
            ...Asking::rules('charts', true),
            'charts' => ['nullable', 'required_without:template', 'array', 'max:'.Tiles::MOST],
        ]);
        if ($context->workspace->chartDashboards()->count() >= ChartDashboardController::MOST) {
            throw new ToolError('This workspace has '.ChartDashboardController::MOST.' dashboards, the most it can have. Delete one first.');
        }
        $made = filled($data['template'] ?? null) ? DashboardTemplates::make($data['template'])
            : ['name' => '', 'description' => null, 'looks_back' => '24h', 'tiles' => Asking::tiles(array_values($data['charts'] ?? []), $context->workspace)];

        $tiles = Asking::told(fn () => Tiles::check($made['tiles'], $context->workspace));
        $sized = filled($data['template'] ?? null) || array_any($data['charts'] ?? [], fn (array $one) => isset($one['width']) || isset($one['height']));

        return [
            'name' => filled($data['name'] ?? null) ? trim($data['name']) : $made['name'],
            'description' => $data['description'] ?? $made['description'],
            'looks_back' => Asking::looksBack($data['looks_back'] ?? null) ?? $made['looks_back'],
            'tiles' => $sized ? $tiles : Layout::of($tiles),
        ];
    }
}
