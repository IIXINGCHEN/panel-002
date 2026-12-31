<?php

namespace App\Mcp\Tools\Explore;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Tool;
use App\Support\Explore\Readout;

final class GetDashboard extends Tool
{
    public function name(): string
    {
        return 'get_dashboard';
    }

    public function title(): string
    {
        return 'Read a dashboard';
    }

    public function description(): string
    {
        return 'One dashboard from Monitoring: every chart’s id, title and query, and what it shows right now: its figures, the same time before, and its biggest groups. Read it to explain a dashboard to someone, or before update_dashboard.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'dashboard' => Schema::string('The dashboard: its id or its name.', null, 80),
            'range' => Schema::string('Read it for this long back instead of its own, like 1h or 7d.', null, 6),
        ], ['dashboard']);
    }

    public function readable(): int
    {
        return 10_000;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, ['dashboard' => ['required', 'max:80'], 'range' => ['nullable', 'string', 'max:6']]);
        $one = Asking::dashboard($context, $data['dashboard']);
        $back = Asking::looksBack($data['range'] ?? null) ?? $one->looks_back;

        return [
            'id' => $one->id, 'name' => $one->name, 'description' => $one->description, 'looksBack' => $back, 'filters' => $one->filters ?? [],
            'charts' => Readout::of($context->workspace, $one->tiles, $back, $one->filters ?? []),
            'url' => $context->workspace->url('/monitors/dashboards/'.$one->id),
        ];
    }
}
