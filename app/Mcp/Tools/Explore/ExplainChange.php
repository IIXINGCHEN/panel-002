<?php

namespace App\Mcp\Tools\Explore;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Tool;
use App\Support\Explore\Why;
use App\Support\Explore\WhyText;

/** @phpstan-import-type Reasons from Why */
final class ExplainChange extends Tool
{
    public function name(): string
    {
        return 'explain_change';
    }

    public function title(): string
    {
        return 'Find out why a figure changed';
    }

    public function description(): string
    {
        return 'Works out why a figure looks the way it does: whether it moved, when that started, how it compares with the same time the day or week before, which app, request, machine or status is behind it, what was deployed or changed just before, which other readings moved with it, new errors in the logs, and traces to open. '
            .'Give the query of the chart they’re asking about, without a split unless the split matters. from and to pick out one part of it. Use it before saying what caused something: its findings are measured, and what it doesn’t list it didn’t find.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'query' => Schema::string('The query, as text, like: requests | where app == "checkout" | show error_rate()', null, 4000),
            'range' => Schema::string('How far back to look, like 6h, 24h or 7d (default 24h).', null, 6),
            'from' => Schema::string('Where the part to explain starts, like 2026-01-31T14:05:00Z. Leave out to have it found.', null, 40),
            'to' => Schema::string('Where it ends.', null, 40),
        ], ['query']);
    }

    public function readable(): int
    {
        return 8_000;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, [
            'query' => ['required', 'string', 'max:4000'], 'range' => ['nullable', 'string', 'max:6'],
            'from' => ['nullable', 'required_with:to', 'max:40'], 'to' => ['nullable', 'required_with:from', 'max:40'],
        ]);
        [$from, $to] = [Asking::time($data['from'] ?? null), Asking::time($data['to'] ?? null)];
        $why = Asking::told(fn () => Why::answer($context->workspace, [
            'text' => $data['query'], 'range' => $data['range'] ?? null,
            ...($from !== null && $to !== null ? ['stretch' => ['from' => $from, 'to' => $to]] : []),
        ]));

        return self::said($why, fn (string $path) => $context->workspace->url($path));
    }

    /**
     * @param  Reasons  $why
     * @param  callable(string): string  $url
     * @return array<string, mixed>
     */
    public static function said(array $why, callable $url): array
    {
        $figure = $why['figure'];
        $iso = Asking::iso(...);
        $page = fn (string $query) => $url('/monitors/explore?q='.rawurlencode(str_replace("\n", ' ', $query))."&from={$why['from']}&to={$why['to']}");
        $relative = function (int $at) use ($why): ?string {
            $minutes = $why['stretch'] === null ? null : (int) round(($why['stretch']['from'] - $at) / 60);

            return $minutes === null ? null : (abs($minutes) < 2 ? 'as it started' : abs($minutes).' minutes '.($minutes > 0 ? 'before' : 'after').' it started');
        };
        $moved = array_values(array_filter($why['related'], fn (array $one) => $one['moved']));
        $still = array_values(array_filter($why['related'], fn (array $one) => ! $one['moved']));

        return array_filter([
            'summary' => implode(' ', WhyText::lines($why)),
            'verdict' => $why['verdict'],
            'query' => str_replace("\n", ' ', $why['text']),
            'figure' => trim(($why['name'] ?? $figure['of'] ?? '').' '.$figure['label']).' ('.$figure['unit'].')',
            'looked' => ['from' => $iso($why['from']), 'to' => $iso($why['to'])],
            'when' => $why['stretch'] === null ? null : ['from' => $why['stretch']['earlier'] ? 'before '.$iso($why['stretch']['from']) : $iso($why['stretch']['from']), 'to' => $why['stretch']['going'] ? 'still going' : $iso($why['stretch']['to'])],
            'value' => $why['value'], 'usual' => $why['usual'],
            'usualIs' => match ($why['against']) {
                'day' => 'the same time the day before', 'week' => 'the same time the week before', 'before' => 'just before it', 'after' => 'just after it', default => null
            },
            'changePercent' => $why['change'],
            'climb' => $why['climb'] === null ? null : [...$why['climb'], 'fullAt' => $why['climb']['fullAt'] === null ? null : $iso($why['climb']['fullAt'])],
            'behindIt' => array_map(fn (array $one) => array_filter([$one['field'] => $one['name'] ?? 'no name', 'value' => $one['value'], 'usual' => $one['usual'], 'wholeWithoutIt' => $one['without'], 'shareOfTheChange' => $one['share']], fn (mixed $value) => $value !== null), $why['causes']),
            'sameAcross' => $why['even'],
            'happenedAround' => array_map(fn (array $one) => array_filter(['at' => $iso($one['at']), 'when' => $relative($one['at']), 'what' => $one['text'], 'machine' => $one['machine'], 'aboutTheSameApp' => $one['same']], fn (mixed $value) => $value !== null), $why['events']),
            'alsoChanged' => array_map(fn (array $one) => ['what' => $one['title'], 'now' => $one['now'], 'usual' => $one['usual'], 'unit' => $one['unit'], 'query' => str_replace("\n", ' ', $one['text'])], $moved),
            'didNotChange' => array_map(fn (array $one) => $one['title'], $still),
            'logLines' => array_map(fn (array $one) => ['app' => $one['app'], 'line' => $one['text'], 'times' => $one['count'], 'notThereUsually' => $one['new']], $why['messages']),
            'traces' => array_map(fn (array $one) => array_filter(['app' => $one['app'], 'name' => $one['name'], 'ms' => $one['ms'], 'failure' => $one['failure'], 'trace' => $one['id'], 'url' => $url('/monitors/traces/'.$one['id'])], fn (mixed $value) => $value !== null), $why['traces']),
            'narrowedQuery' => $why['narrowed'] === $why['text'] ? null : str_replace("\n", ' ', $why['narrowed']),
            'url' => $page($why['narrowed']),
        ], fn (mixed $value) => $value !== null && $value !== []);
    }
}
