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
use App\Support\Explore\Scope;

final class UpdateChartAlert extends Tool
{
    public function name(): string
    {
        return 'update_chart_alert';
    }

    public function title(): string
    {
        return 'Change an alert on a chart';
    }

    public function description(): string
    {
        return 'Changes an alert on a chart: its limit, which side of it is a problem, its query, how much time each check covers, how often it’s checked or its name, or pauses it and starts it again. Everything you leave out stays as it is. See create_chart_alert for what each means and list_chart_alerts for the ids.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'alert' => Schema::string('The alert: its id or its name.', null, 80),
            'name' => Schema::string('A new name.', null, 80),
            'query' => Schema::string('A new query, as text.', null, 4000),
            'side' => Schema::string('Which side of the limit is a problem.', ['above', 'below']),
            'limit' => ['type' => 'number', 'description' => 'The limit, in the figure’s unit.'],
            'looks_back' => Schema::string('How much time each check covers, like 15m or 1h.', null, 6),
            'every' => ['type' => 'integer', 'description' => 'Seconds between checks.', 'enum' => ChartAlert::EVERY],
            'paused' => Schema::boolean('Pause it, or start it again.'),
        ], ['alert']);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $alert = Asking::alert($context, $arguments['alert'] ?? null);
        $data = $this->validate($arguments, ['name' => ['nullable', 'string', 'max:80'], 'query' => ['nullable', 'string', 'max:4000'], 'paused' => ['nullable', 'boolean']]);
        $asked = array_filter(['name' => $data['name'] ?? null, 'looks_back' => $arguments['looks_back'] ?? null, 'limit_side' => $arguments['side'] ?? null, 'limit_value' => $arguments['limit'] ?? null, 'every' => $arguments['every'] ?? null], fn (mixed $value) => $value !== null && $value !== '');
        $checked = Asking::told(function () use ($data, $asked, $alert, $context): ?array {
            if (filled($data['query'] ?? null)) {
                [$query, $range] = Ask::read(['text' => $data['query']]);
                $asked = ['query' => $query, ...($range === null ? [] : ['looks_back' => $range]), ...$asked];
            }

            return $asked === [] ? null : ChartAlerts::validate([...$alert->only(['name', 'query', 'looks_back', 'limit_side', 'limit_value', 'every']), ...$asked], $context->workspace);
        });
        $paused = isset($data['paused']) && (bool) $data['paused'] !== $alert->paused ? (bool) $data['paused'] : null;
        if ($checked === null && $paused === null) {
            throw new ToolError(isset($data['paused']) ? 'It’s '.($alert->paused ? 'paused' : 'running').' already.' : 'Say what to change: limit, side, query, looks_back, every, name or paused.');
        }
        if ($checked !== null) {
            ChartAlerts::change($alert, $checked);
            $context->record('chart_alert.update', $alert->name, meta: ['alert_id' => $alert->id]);
        }
        if ($paused !== null) {
            ChartAlerts::pause($alert, $paused);
            $context->record($paused ? 'chart_alert.pause' : 'chart_alert.resume', $alert->name, meta: ['alert_id' => $alert->id]);
        }

        return AlertView::of($alert, $context->workspace, new Scope($context->workspace), 0);
    }
}
