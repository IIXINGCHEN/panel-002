<?php

namespace App\Support\Explore;

use App\Models\OtelSeries;
use App\Models\Workspace;

/** How a query is written and what it can ask about, in as few words as an AI needs. */
final class QueryHelp
{
    public const string EXAMPLE = 'requests | where app == "checkout" and status >= 500 | show p95(duration), count() by request | top 10';

    /** Names offered for each kind of thing: enough to pick from without filling the model's memory. */
    private const int NAMES = 40;

    /** Finding the names mustn't hold up the answer. */
    private const int SECONDS = 4;

    public static function text(Scope $scope, ?string $only = null): string
    {
        $lines = [
            'A query is steps with | between them: a source, then where (optional), then show, then top (optional). Like: '.self::EXAMPLE,
            '- where: field == "value", joined with and. Text fields take '.implode(' ', Query::OPS['text']).' or field in ("one", "two"). Number fields take '.implode(' ', Query::OPS['number']).'. Yes or no fields take == true or == false.',
            '- show: 1 to '.Query::FIGURES.' figures exactly as they’re listed below, with commas between them, then by and up to '.Query::SPLITS.' fields to split it by. No sums, units or names of your own: “show error_rate()” and nothing after it. The first figure decides the order.',
            '- top 10 (or bottom 10): how many of the split to keep, up to '.Query::MOST.'.',
            '- How far back is separate (range, like 15m, 24h or 7d), or last: … | last 24h.',
            'Durations are in ms, sizes in bytes, percentages from 0 to 100.',
            '',
            'Sources:',
        ];
        $unit = fn (string $unit) => match ($unit) {
            'count', 'number' => '', 'per_minute' => ' (how many a minute)', 'bytes_per_second' => ' (bytes a second)', default => " ({$unit})"
        };
        foreach (Sources::catalogue($scope) as $source) {
            if ($only !== null && $source['key'] !== $only) {
                continue;
            }
            $figures = array_map(fn (array $one) => $one['key'].$unit($one['unit']), $source['figures']);
            $fields = array_map(fn (array $one) => $one['key'].match ($one['kind']) {
                'number' => ' (number)', 'flag' => ' (yes or no)', default => ''
            }.($one['filterOnly'] ? ' (where only)' : ''), $source['fields']);
            $lines[] = "- {$source['key']}, up to ".($source['days'] === 1 ? 'a day' : $source['days'].' days')." back: {$source['about']}\n  Figures: ".implode(', ', $figures)."\n  Fields: ".implode(', ', $fields);
        }
        $own = self::own($scope);
        if ($own !== '' && ($only === null || $only === 'metrics')) {
            $lines[] = '';
            $lines[] = 'Their own metrics (a metrics query needs where metric == "name", or by metric): '.$own;
        }

        return implode("\n", $lines);
    }

    private static function own(Scope $scope): string
    {
        return $scope->series()->groupBy('name')->take(self::NAMES)->map(function ($all, string $name): string {
            /** @var OtelSeries $first */
            $first = $all->first();
            $labels = $all->flatMap(fn (OtelSeries $one) => array_keys($one->labels ?? []))->unique()->take(8)->map(fn (string $label) => 'label.'.$label)->implode(', ');

            return $name.' ('.implode('; ', array_filter([$first->kind === 'counter' ? 'counts up: use sum or rate' : 'a level: use avg or max', $first->unit, $labels === '' ? null : "labels {$labels}", $first->description])).')';
        })->values()->implode(', ');
    }

    /** What things here are called, so a question about one can be matched to it. */
    public static function names(Workspace $workspace, Ask $ask): string
    {
        $started = hrtime(true);
        $lines = [];
        foreach ([
            ['machines', 'machine', 'Machines'], ['requests', 'app', 'Apps with requests'], ['requests', 'request', 'Their busiest requests'], ['calls', 'target', 'What they call (target)'], ['calls', 'kind', 'Kinds of call'],
            ['apps', 'app', 'Apps and services running'], ['sites', 'app', 'Sites'], ['checks', 'monitor', 'Monitors'],
        ] as [$source, $field, $label]) {
            if ((hrtime(true) - $started) / 1e9 > self::SECONDS) {
                break;
            }
            $names = array_slice(rescue(fn () => $ask->values($source, $field), [], false), 0, $field === 'request' ? self::NAMES / 2 : self::NAMES);
            $names !== [] && $lines[] = "- {$label}: ".implode(', ', $names);
        }

        return implode("\n", $lines);
    }
}
