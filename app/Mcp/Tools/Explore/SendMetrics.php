<?php

namespace App\Mcp\Tools\Explore;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Support\Audit\NotAudited;
use App\Support\Otel\Metrics;

final class SendMetrics extends Tool
{
    private const int MOST = 200;

    public function name(): string
    {
        return 'send_metrics';
    }

    public function title(): string
    {
        return 'Send your own metrics';
    }

    public function description(): string
    {
        return 'Records figures of your own, to chart in Monitoring › Explore, put on a dashboard or set an alert on: orders taken, sign-ups, the length of a queue. Each has a name and a value, and may say which app it’s from, its unit (ms, s, By for bytes, %) and labels to split it by. '
            .'Readings are kept for each minute: several in one minute are added up, and Explore can show their total, average, highest or lowest. at is when it’s from, in unix seconds, up to an hour ago (default now). Keep labels to things with few values, like plan or country, not ids: a workspace can have '.config('otel.metric_series').' combinations of metric and labels.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'metrics' => Schema::array(Schema::object([
                'name' => Schema::string('The metric, like orders.placed.', null, 160),
                'value' => ['type' => 'number', 'description' => 'The figure.'],
                'app' => Schema::string('The app or script it’s from (default “api”).', null, 120),
                'unit' => Schema::string('Its unit, like ms, s, By or %.', null, 40),
                'labels' => ['type' => 'object', 'description' => 'Up to 10 labels, each a short text.', 'additionalProperties' => ['type' => 'string']],
                'at' => Schema::integer('When it’s from, in unix seconds (default now).'),
            ], ['name', 'value']), 'The readings.', self::MOST),
        ], ['metrics']);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    #[NotAudited('Readings a script sends, every minute maybe; Explore shows them')]
    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, [
            'metrics' => ['required', 'array', 'min:1', 'max:'.self::MOST],
            'metrics.*.name' => ['required', 'string', 'max:160', 'regex:/^[A-Za-z_][\w.\-\/]*$/'],
            'metrics.*.value' => ['required', 'numeric', 'between:-1e15,1e15'],
            'metrics.*.app' => ['nullable', 'string', 'max:120'],
            'metrics.*.unit' => ['nullable', 'string', 'max:40'],
            'metrics.*.labels' => ['nullable', 'array', 'max:10'],
            'metrics.*.labels.*' => ['nullable', 'max:120'],
            'metrics.*.at' => ['nullable', 'integer'],
        ], ['metrics.*.name.regex' => 'A metric’s name is letters, numbers, dots, dashes and underscores, like orders.placed.']);

        $now = now()->getTimestamp();
        $readings = [];
        foreach ($data['metrics'] as $one) {
            $labels = [];
            foreach ($one['labels'] ?? [] as $label => $value) {
                if (is_scalar($value) && preg_match('/^[\w.\-\/]{1,100}$/', (string) $label) === 1) {
                    $labels[(string) $label] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
                }
            }
            $value = (float) $one['value'];
            $at = (int) ($one['at'] ?? $now);
            $readings[] = [
                'service' => trim((string) ($one['app'] ?? '')) ?: 'api', 'name' => $one['name'], 'kind' => 'gauge', 'unit' => (string) ($one['unit'] ?? ''), 'description' => '', 'labels' => $labels,
                'at' => $at > $now || $at < $now - 3600 ? $now : $at, 'n' => 1, 'total' => $value, 'lowest' => $value, 'highest' => $value,
            ];
        }
        $left = Metrics::keep($context->workspace->id, null, $readings);

        return array_filter([
            'kept' => count($readings),
            'left' => $left ?: null,
            'note' => $left > 0 ? "{$left} combinations of metric and labels weren’t kept: the workspace has as many as it can. Use fewer labels, or fewer values for each." : null,
        ], fn (mixed $value) => $value !== null);
    }
}
