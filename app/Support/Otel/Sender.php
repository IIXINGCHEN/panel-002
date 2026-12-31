<?php

namespace App\Support\Otel;

use App\Models\OtelDestination;
use App\Support\Integrations\IntegrationFailed;
use App\Support\Metrics\WorkspaceMetrics;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * What the panel itself sends to a destination every minute: the metrics it
 * keeps, new log lines, and the deploys and backups that finished. Traces of
 * the apps go straight from their machines (CollectorConfig).
 *
 * @phpstan-import-type SignalStatus from OtelDestination
 */
final class Sender
{
    /** A key that was turned down is tried again this often, not every minute. */
    private const int REFUSED_MINUTES = 10;

    public function __construct(private readonly WorkspaceMetrics $metrics) {}

    public function run(OtelDestination $destination): void
    {
        if ($destination->paused || ! $destination->workspace->isActive()) {
            return;
        }
        $machines = $destination->machines();
        $now = CarbonImmutable::now();

        $this->signal($destination, 'metrics', function () use ($destination, $now): int {
            $workspace = $destination->workspace;
            $series = $this->metrics->collect($workspace, $destination->coversEverything() ? null : $destination->covers(...));
            if ($series !== []) {
                Otlp::send($destination, 'metrics', WorkspaceMetrics::otlp($workspace, $series, $now->getTimestamp()));
            }

            return WorkspaceMetrics::count($series);
        });

        $this->signal($destination, 'logs', function () use ($destination, $machines): int {
            $sent = LogBatches::send($destination, $machines, $destination->cursors['logs'] ?? [],
                fn (array $payload) => Otlp::send($destination, 'logs', $payload),
                fn (array $cursor) => $this->keep($destination, 'logs', $cursor));
            $this->keep($destination, 'logs', $sent['cursor']);

            return $sent['count'] + $this->panel($destination, 'logs');
        });

        $this->signal($destination, 'traces', function () use ($destination, $machines, $now): int {
            // A minute back, so a job saved as this runs is picked up by the next.
            $until = $now->subMinute();
            $after = is_string($destination->cursors['jobs'] ?? null) ? CarbonImmutable::parse($destination->cursors['jobs']) : $until;
            $found = JobTraces::between($destination, $machines, $after, $until);
            foreach (array_chunk($found['spans'], 1000) as $spans) {
                Otlp::send($destination, 'traces', JobTraces::payload($destination->workspace, $spans));
            }
            $this->keep($destination, 'jobs', $found['until']->toIso8601String());

            return $found['count'] + $this->panel($destination, 'traces');
        });
    }

    /**
     * One of each signal that's on, so a wrong address or key is said
     * before anything is saved.
     *
     * @throws IntegrationFailed
     */
    public function test(OtelDestination $destination): void
    {
        $workspace = $destination->workspace;
        $now = (int) now()->valueOf();
        if ($destination->traces) {
            Otlp::send($destination, 'traces', JobTraces::payload($workspace, [Otlp::span([
                'trace' => Otlp::id('test:'.$workspace->id.':'.$now, 32), 'id' => Otlp::id('test:'.$now), 'name' => 'ServerOS connected', 'start' => $now, 'end' => $now + 1,
            ])]));
        }
        if ($destination->metrics) {
            Otlp::send($destination, 'metrics', WorkspaceMetrics::otlp($workspace, [[
                'name' => 'serveros_connected', 'help' => 'Sent once, when ServerOS was connected.', 'unit' => '', 'points' => [['labels' => ['workspace' => $workspace->slug], 'value' => 1]],
            ]], intdiv($now, 1000)));
        }
        if ($destination->logs) {
            Otlp::send($destination, 'logs', ['resourceLogs' => [[
                'resource' => ['attributes' => Otlp::attributes(JobTraces::resource($workspace))],
                'scopeLogs' => [['scope' => ['name' => 'serveros.logs', 'version' => '1'], 'logRecords' => [[
                    'timeUnixNano' => Otlp::nanos($now), 'observedTimeUnixNano' => Otlp::nanos($now), 'severityNumber' => 9, 'severityText' => 'INFO', 'body' => ['stringValue' => 'ServerOS connected'],
                ]]]],
            ]]]);
        }
    }

    /** The self-hosted panel's own, when this destination takes it. */
    private function panel(OtelDestination $destination, string $signal): int
    {
        return $destination->panel && PanelEvents::allowed() ? PanelEvents::send($destination, $signal) : 0;
    }

    /** @param  callable(): int  $send */
    private function signal(OtelDestination $destination, string $signal, callable $send): void
    {
        if (! $destination->getAttribute($signal)) {
            return;
        }
        $was = $destination->signal($signal);
        if ($was['refused'] && $was['tried'] !== null && CarbonImmutable::parse($was['tried'])->gt(now()->subMinutes(self::REFUSED_MINUTES))) {
            return;
        }
        $at = now()->toIso8601String();
        try {
            $count = $send();
            // Nothing to send isn't a send: the last one stays the last one.
            $status = $count === 0 && $was['error'] === null ? [...$was, 'tried' => $at] : ['at' => $count === 0 ? $was['at'] : $at, 'count' => $count === 0 ? $was['count'] : $count, 'error' => null, 'refused' => false, 'tried' => $at];
        } catch (IntegrationFailed $e) {
            $status = [...$was, 'error' => $e->getMessage(), 'refused' => $e->reason === IntegrationFailed::CREDENTIALS, 'tried' => $at];
        } catch (Throwable $e) {
            report($e);
            $status = [...$was, 'error' => Otlp::t('ServerOS couldn’t put this together. It tries again in a minute.'), 'refused' => false, 'tried' => $at];
        }
        $this->save($destination, 'status', $signal, $status);
    }

    private function keep(OtelDestination $destination, string $key, mixed $value): void
    {
        $this->save($destination, 'cursors', $key, $value);
    }

    // Someone may have changed or removed the destination while this ran: only this column is written, and only if it's still there.
    private function save(OtelDestination $destination, string $column, string $key, mixed $value): void
    {
        $all = [...($destination->getAttribute($column) ?? []), $key => $value];
        $destination->setAttribute($column, $all);
        OtelDestination::query()->whereKey($destination->id)->toBase()->update([$column => json_encode($all)]);
        $destination->syncOriginalAttribute($column);
    }
}
