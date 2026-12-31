<?php

namespace App\Mcp\Tools\Explore;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Support\Otel\TraceReport;
use Carbon\CarbonImmutable;

final class GetTrace extends Tool
{
    /** The longest steps, which is where the time went, and every failed one. */
    private const int STEPS = 40;

    private const int LINES = 15;

    public function name(): string
    {
        return 'get_trace';
    }

    public function title(): string
    {
        return 'Read a trace';
    }

    public function description(): string
    {
        return 'One request step by step: each query, call and piece of work with when it started and how long it took, its errors, queries it ran over and over, the log lines written while it ran, and the deploys just before it. ownMs is a step’s time without the steps inside it: the biggest is where the time went.';
    }

    public function inputSchema(): array
    {
        return Schema::object(['trace' => Schema::string('The trace’s id, from list_traces or explain_change.', null, 64)], ['trace']);
    }

    public function readable(): int
    {
        return 9_000;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $id = strtolower($this->validate($arguments, ['trace' => ['required', 'string', 'max:64']])['trace']);
        $trace = TraceReport::trace($context->workspace, $id) ?? throw new ToolError('There’s no trace with that id. They’re kept for a while and then go. list_traces shows the newest.');
        $steps = self::own($trace['spans']);
        $kept = array_flip(array_keys(array_slice(self::byWeight($steps), 0, self::STEPS, true)));
        $shown = array_values(array_intersect_key($steps, $kept));

        return array_filter([
            'summary' => $trace['name'].' took '.$trace['ms'].' ms'.($trace['error'] ? ' and failed' : ''),
            'app' => $trace['service'], 'apps' => $trace['services'], 'machines' => array_column($trace['machines'], 'name'),
            'at' => CarbonImmutable::createFromTimestampMs($trace['at'])->toIso8601ZuluString(), 'ms' => $trace['ms'], 'failed' => $trace['error'],
            'steps' => array_map(fn (array $step) => array_filter([
                'step' => str_repeat('· ', $step['depth']).$step['name'], 'app' => count($trace['services']) > 1 ? $step['service'] : null, 'kind' => $step['kind'], 'startsAtMs' => $step['from'], 'ms' => $step['ms'], 'ownMs' => $step['own'],
                'query' => self::short($step['attributes']->{'db.query.text'} ?? null), 'failed' => $step['error'] ?: null, 'error' => self::short($step['message'] ?? $step['exceptions'][0]['message'] ?? null),
            ], fn (mixed $value) => $value !== null), $shown),
            'stepsLeftOut' => count($steps) - count($shown) ?: null,
            'overAndOver' => $trace['repeats'],
            'logs' => array_map(fn (array $line) => ['app' => $line['service'], 'level' => $line['level'], 'line' => self::short($line['message'])], array_slice(self::worst($trace['logs']), 0, self::LINES)),
            'deployedBefore' => $trace['deploys'],
            'url' => $context->workspace->url('/monitors/traces/'.$trace['id']),
        ], fn (mixed $value) => $value !== null && $value !== []);
    }

    /**
     * Each step with the time that's its own, not its children's.
     *
     * @param  list<array<string, mixed>>  $spans  in the order they read, each after its parent
     * @return list<array<string, mixed>>
     */
    private static function own(array $spans): array
    {
        $inside = [];
        $path = [];
        foreach ($spans as $i => $span) {
            $path = array_slice($path, 0, $span['depth']);
            $parent = $path === [] ? null : end($path);
            $parent !== null && $inside[$parent][] = [$span['from'], $span['from'] + $span['ms']];
            $path[] = $i;
        }

        return array_map(function (array $span, int $i) use ($inside): array {
            // Steps inside it can run at the same time, so overlaps count once.
            $covered = 0.0;
            $to = $span['from'];
            $within = $inside[$i] ?? [];
            sort($within);
            foreach ($within as [$from, $until]) {
                $until = min($until, $span['from'] + $span['ms']);
                $covered += max(0, $until - max($from, $to));
                $to = max($to, $until);
            }

            return [...$span, 'own' => round(max(0, $span['ms'] - $covered), 2)];
        }, $spans, array_keys($spans));
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     * @return array<int, array<string, mixed>>
     */
    private static function byWeight(array $steps): array
    {
        uasort($steps, fn (array $a, array $b) => [$b['depth'] === 0, $b['error'], $b['own']] <=> [$a['depth'] === 0, $a['error'], $a['own']]);

        return $steps;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    private static function worst(array $lines): array
    {
        $rank = ['fatal' => 0, 'error' => 1, 'warn' => 2];
        usort($lines, fn (array $a, array $b) => [$rank[$a['level']] ?? 3, ! $a['exact'], $a['at']] <=> [$rank[$b['level']] ?? 3, ! $b['exact'], $b['at']]);

        return $lines;
    }

    private static function short(mixed $text): ?string
    {
        return is_scalar($text) && (string) $text !== '' ? mb_strimwidth(preg_replace('/\s+/', ' ', (string) $text) ?? '', 0, 300, '…') : null;
    }
}
