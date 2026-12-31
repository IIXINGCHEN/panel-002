<?php

namespace App\Mcp\Tools\Explore;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Tool;
use App\Support\Explore\Ask;
use Carbon\CarbonImmutable;

final class QueryData extends Tool
{
    public function name(): string
    {
        return 'query_data';
    }

    public function title(): string
    {
        return 'Query monitoring data';
    }

    public function description(): string
    {
        return 'Answers a question about anything ServerOS has readings of: app requests and their durations, database queries, machines, apps, logs, sites, monitors, jobs, activity and the workspace’s own metrics. Write it as text, like: '.Asking::EXAMPLE.'. get_query_reference lists the sources, figures and fields. '
            .'Returns the total for each figure, the figures for each group when it’s split with by, and with points the same over time. Durations are in ms, sizes in bytes, percentages from 0 to 100.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'query' => Schema::string('The query, as text.', null, 4000),
            'range' => Schema::string('How far back, like 15m, 24h or 7d (default 24h). A “last” step in the query wins.', null, 6),
            'compare' => Schema::boolean('Also give the totals for the same length of time just before.'),
            'points' => Schema::boolean('Also give each figure over time, for the first groups.'),
        ], ['query']);
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, ['query' => ['required', 'string', 'max:4000'], 'range' => ['nullable', 'string', 'max:6'], 'compare' => ['nullable', 'boolean'], 'points' => ['nullable', 'boolean']]);
        $said = Asking::told(fn () => (new Ask($context->workspace))->answer(['text' => $data['query'], 'range' => $data['range'] ?? null, 'compare' => $data['compare'] ?? false]));
        $answer = $said['answer'];
        $figures = array_column($answer['figures'], 'key');
        $named = fn (?array $values) => $values === null ? null : array_combine($figures, $values);
        $points = (bool) ($data['points'] ?? false);
        $time = fn (int $at) => CarbonImmutable::createFromTimestampUTC($at)->toIso8601String();

        return array_filter([
            'query' => $said['text'],
            'from' => $time($answer['from']),
            'to' => $time($answer['to']),
            'units' => array_combine($figures, array_column($answer['figures'], 'unit')),
            'totals' => $named($answer['totals']),
            'before' => $named($answer['before']),
            'groups' => array_map(fn (array $group) => array_filter([
                ...($answer['by'] === [] ? ['name' => $group['names'][0]] : array_combine($answer['by'], $group['names'])),
                'values' => count($group['values']) === count($figures) ? $named($group['values']) : $group['values'],
                'points' => $points && $group['points'] !== [] ? array_combine($figures, $group['points']) : null,
            ], fn (mixed $value) => $value !== null), $answer['groups']),
            'moreGroups' => $answer['more'] ?: null,
            'every' => $points ? $answer['step'].' seconds' : null,
            'at' => $points ? array_map($time, $answer['at']) : null,
            'points' => $points && $answer['points'] !== null ? array_combine($figures, $answer['points']) : null,
            'url' => $context->workspace->url('/monitors/explore?q='.rawurlencode($said['text']).'&range='.$said['range']),
        ], fn (mixed $value) => $value !== null);
    }
}
