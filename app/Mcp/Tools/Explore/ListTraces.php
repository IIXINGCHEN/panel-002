<?php

namespace App\Mcp\Tools\Explore;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Tool;
use App\Support\Explore\Window;
use App\Support\Otel\TraceReport;
use Carbon\CarbonImmutable;

final class ListTraces extends Tool
{
    public function name(): string
    {
        return 'list_traces';
    }

    public function title(): string
    {
        return 'List traces';
    }

    public function description(): string
    {
        return 'The newest traces kept from the apps: one request each, with how long it took and why it failed. All failed and slow ones are kept, and a share of the rest, so use query_data on requests to count. get_trace shows one step by step.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'app' => Schema::string('Only this app’s.', null, 200),
            'show' => Schema::string('Only failed or slow ones (default all).', ['all', 'errors', 'slow']),
            'search' => Schema::string('Words in its name or its error.', null, 200),
            'range' => Schema::string('How far back, like 1h, 24h or 7d (default 24h).', null, 6),
            'limit' => Schema::integer('How many (default 20).', 1, TraceReport::LISTED),
        ]);
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, ['app' => ['nullable', 'string', 'max:200'], 'show' => ['nullable', 'in:all,errors,slow'], 'search' => ['nullable', 'string', 'max:200'], 'range' => ['nullable', 'string', 'max:6'], 'limit' => ['nullable', 'integer', 'between:1,'.TraceReport::LISTED]]);
        $window = Asking::told(fn () => Window::last($data['range'] ?? '24h', TraceReport::EVERY));
        $found = (new TraceReport($context->workspace, $window))->traces($data['app'] ?? null, $data['show'] ?? 'all', $data['search'] ?? '');

        return ['traces' => array_map(fn (array $one) => array_filter([
            'trace' => $one['id'], 'app' => $one['service'], 'name' => $one['name'], 'at' => CarbonImmutable::createFromTimestampMs($one['at'])->toIso8601ZuluString(), 'ms' => $one['ms'],
            'failed' => $one['error'], 'failure' => $one['failure'], 'steps' => $one['spans'], 'machine' => $one['machine']['name'],
        ], fn (mixed $value) => $value !== null), array_slice($found, 0, $data['limit'] ?? 20)), 'url' => $context->workspace->url('/monitors/traces')];
    }
}
