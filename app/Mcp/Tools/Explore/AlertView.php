<?php

namespace App\Mcp\Tools\Explore;

use App\Models\ChartAlert;
use App\Models\ChartAlertEvent;
use App\Models\Workspace;
use App\Support\Explore\Query;
use App\Support\Explore\QueryText;
use App\Support\Explore\Scope;
use App\Support\Explore\Sources;
use App\Support\Explore\Units;
use Throwable;

/** An alert on a chart, as the tools say it. */
final class AlertView
{
    /** @return array<string, mixed> */
    public static function of(ChartAlert $alert, Workspace $workspace, Scope $scope, int $events = 3): array
    {
        try {
            $query = Query::from($alert->query, $scope);
            $text = str_replace("\n", ' ', QueryText::write($query));
            $unit = Sources::make($query->source, $scope)->measure($query->show[0], $query)->unit ?? 'number';
        } catch (Throwable) {
            [$text, $unit] = [null, 'number'];
        }

        return array_filter([
            'id' => $alert->id, 'name' => $alert->name,
            'state' => $alert->paused ? 'paused' : match ($alert->state) {
                'over' => 'past its limit', 'ok' => 'within its limit', default => 'not checked yet'
            },
            'query' => $text, 'side' => $alert->limit_side, 'limit' => $alert->limit_value, 'unit' => $unit,
            'now' => $alert->value, 'nowFor' => $alert->detail, 'problem' => $alert->error,
            'looksBack' => $alert->looks_back, 'every' => $alert->every, 'checkedAt' => $alert->checked_at?->toIso8601ZuluString(),
            'lastTimes' => $events === 0 ? [] : $alert->events()->latest('started_at')->limit($events)->get()->map(fn (ChartAlertEvent $one) => array_filter([
                'from' => $one->started_at->toIso8601ZuluString(), 'to' => $one->ended_at?->toIso8601ZuluString() ?? 'still going',
                'furthest' => Units::show($one->value, $unit), 'for' => $one->detail, 'stoodOut' => $one->why,
            ], fn (mixed $value) => $value !== null))->all(),
            'url' => $workspace->url('/monitors/alerts/'.$alert->id),
        ], fn (mixed $value) => $value !== null && $value !== []);
    }
}
