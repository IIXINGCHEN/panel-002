<?php

namespace App\Support\Otel;

use App\Models\OtelDestination;
use App\Support\Edition;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * A self-hosted panel's own traces and logs, on their way to a destination
 * its admin turned them on for. They wait in a table for the minute's send,
 * so a slow or broken service never holds up the panel. The hosted panel
 * has none of this: its traces aren't any one workspace's.
 */
final class PanelEvents
{
    private const string ON = 'otel-panel-on';

    /** The most that wait. With nothing taking them, the oldest go. */
    private const int KEEP = 20000;

    private const int KEEP_MS = 3_600_000;

    public static function allowed(): bool
    {
        return Edition::selfHosted();
    }

    /** Whether anything takes them, asked at the end of every request, so it's remembered. */
    public static function on(): bool
    {
        return self::allowed() && (bool) Cache::remember(self::ON, 60, fn () => OtelDestination::query()->where('panel', true)->where('paused', false)->exists());
    }

    public static function changed(): void
    {
        Cache::forget(self::ON);
    }

    /**
     * @param  list<array<string, mixed>>  $spans
     * @param  list<array<string, mixed>>  $logs
     */
    public static function add(array $spans, array $logs): void
    {
        $at = (int) now()->valueOf();
        $rows = [];
        foreach (['traces' => $spans, 'logs' => $logs] as $signal => $items) {
            if ($items !== []) {
                $rows[] = ['signal' => $signal, 'payload' => (string) json_encode($items, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 'at' => $at];
            }
        }
        if ($rows !== []) {
            DB::table('otel_panel_events')->insert($rows);
        }
    }

    /** Sends what came in since this destination's last send. */
    public static function send(OtelDestination $destination, string $signal): int
    {
        $key = 'panel_'.$signal;
        $after = $destination->cursors[$key] ?? null;
        // Turned on just now: from here on, not what another destination was sent.
        $after = is_int($after) ? $after : (int) DB::table('otel_panel_events')->where('signal', $signal)->where('at', '<', (int) now()->subMinute()->valueOf())->max('id');
        $count = 0;
        do {
            $rows = DB::table('otel_panel_events')->where('signal', $signal)->where('id', '>', $after)
                // A second back: a request finishing as this reads could have an earlier number and not be saved yet.
                ->where('at', '<=', (int) now()->subSecond()->valueOf())->orderBy('id')->limit(200)->get(['id', 'payload']);
            $items = [];
            foreach ($rows as $row) {
                array_push($items, ...array_values(array_filter((array) json_decode((string) $row->payload, true), is_array(...))));
            }
            if ($items !== []) {
                Otlp::send($destination, $signal, self::payload($signal, $items));
                $count += count($items);
            }
            $after = (int) ($rows->last()->id ?? $after);
            $cursors = [...(OtelDestination::query()->whereKey($destination->id)->first(['cursors'])->cursors ?? []), $key => $after];
            $destination->cursors = $cursors;
            OtelDestination::query()->whereKey($destination->id)->toBase()->update(['cursors' => json_encode($cursors)]);
        } while ($rows->count() === 200 && $count < 20000);

        return $count;
    }

    public static function prune(): void
    {
        $table = DB::table('otel_panel_events');
        (clone $table)->where('at', '<', (int) now()->valueOf() - self::KEEP_MS)->delete();
        $newest = (int) (clone $table)->max('id');
        (clone $table)->where('id', '<=', $newest - self::KEEP)->delete();
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private static function payload(string $signal, array $items): array
    {
        $resource = ['attributes' => Otlp::attributes([
            'service.name' => 'serveros-panel',
            'service.version' => (string) config('serveros.version'),
            'service.instance.id' => (string) parse_url((string) config('app.url'), PHP_URL_HOST),
            'deployment.environment.name' => (string) config('app.env'),
        ])];
        $scope = ['name' => 'serveros.panel', 'version' => '1'];

        return $signal === 'traces'
            ? ['resourceSpans' => [['resource' => $resource, 'scopeSpans' => [['scope' => $scope, 'spans' => $items]]]]]
            : ['resourceLogs' => [['resource' => $resource, 'scopeLogs' => [['scope' => $scope, 'logRecords' => $items]]]]];
    }
}
