<?php

namespace App\Support\Otel;

use App\Models\LogEntry;
use App\Models\Machine;
use App\Models\OtelDestination;
use App\Models\Workspace;
use App\Support\Deploys\AppReleases;
use App\Support\Deploys\ServiceLabels;
use App\Support\Logs\LogStore;
use Illuminate\Database\Eloquent\Collection as Machines;
use Illuminate\Support\Collection;

/**
 * Log lines on their way to a destination, read from where the workspace
 * keeps its logs, so what's masked or muted there stays that way.
 *
 * Each machine has a place it has been sent up to. Lines are sent up to the
 * newest one seen a run earlier, not the newest now: a batch still being
 * saved takes its numbers first, so going right up to the end could step
 * over it. A line arrives a minute or two late, but none is missed, and an
 * outage at the other end is caught up from where it stopped.
 */
final class LogBatches
{
    public const int LINES = 1000;

    /** The most lines one run sends, and for how long. What's left goes with the next. */
    public const int MOST = 20000;

    private const int SECONDS = 30;

    /**
     * Sends what's new, and says how many lines went and where each machine
     * is up to now. $keep saves the places after every batch, so a failure
     * halfway doesn't send the first half again.
     *
     * @param  Machines<int, Machine>  $machines
     * @param  array{seen?: array<int, int>, sent?: array<int, int>}  $cursor
     * @param  callable(array<string, mixed>): void  $send
     * @param  callable(array{seen: array<int, int>, sent: array<int, int>}): void  $keep
     * @return array{count: int, cursor: array{seen: array<int, int>, sent: array<int, int>}}
     */
    public static function send(OtelDestination $destination, Machines $machines, array $cursor, callable $send, callable $keep): array
    {
        $workspace = $destination->workspace;
        $seen = $cursor['seen'] ?? [];
        $sent = $cursor['sent'] ?? [];
        $newest = [];
        foreach ($machines->modelKeys() as $id) {
            $newest[$id] = (int) LogStore::entries($workspace)->where('machine_id', $id)->max('id');
        }

        $kept = fn (array $places): array => array_intersect_key($places, $newest);
        $count = 0;
        $waiting = [];
        foreach ($machines as $machine) {
            $id = $machine->id;
            // The first run only takes the place: sending starts from now, not from a month ago.
            // A place past the newest line is from other storage, so it's taken again.
            if (! isset($seen[$id]) || ($sent[$id] ?? 0) > $newest[$id]) {
                $sent[$id] = $newest[$id];
            } elseif (($sent[$id] ?? 0) < min($seen[$id], $newest[$id])) {
                $waiting[$id] = $machine;
            }
        }

        // A batch from each machine in turn, so a noisy one doesn't hold up the others.
        $deadline = microtime(true) + self::SECONDS;
        while ($waiting !== [] && $count < self::MOST && microtime(true) < $deadline) {
            foreach ($waiting as $id => $machine) {
                $until = min($seen[$id], $newest[$id]);
                $lines = LogStore::entries($workspace)->where('machine_id', $id)->where('id', '>', $sent[$id] ?? 0)->where('id', '<=', $until)
                    ->orderBy('id')->limit(self::LINES)->get();
                if ($lines->isNotEmpty()) {
                    $send(self::payload($workspace, $machine, $lines));
                    $count += $lines->count();
                }
                $sent[$id] = $lines->count() < self::LINES ? $until : (int) $lines->last()?->id;
                $keep(['seen' => $kept($seen), 'sent' => $kept($sent)]);
                if ($sent[$id] >= $until) {
                    unset($waiting[$id]);
                }
            }
        }

        return ['count' => $count, 'cursor' => ['seen' => $newest, 'sent' => $kept($sent)]];
    }

    /**
     * @param  Collection<int, LogEntry>  $lines
     * @return array<string, mixed>
     */
    public static function payload(Workspace $workspace, Machine $machine, Collection $lines): array
    {
        $services = [];
        foreach ((array) ($machine->inventory['services'] ?? []) as $service) {
            if (is_array($service) && is_string($service['key'] ?? null)) {
                $services[$service['key']] = $service;
            }
        }
        $resources = [];
        foreach ($lines->groupBy('service_key') as $key => $group) {
            $first = $group->first();
            $name = ltrim((string) $first?->service, '/');
            $app = AppReleases::parse($name)['app'] ?? null;
            $resources[] = [
                'resource' => ['attributes' => Otlp::attributes([
                    // The app's own name, which is what its traces are under too.
                    'service.name' => $app ?? (isset($services[$key]) ? ServiceLabels::for($machine, $services[$key]) : null) ?? $name,
                    'service.namespace' => $workspace->slug,
                    'host.name' => $machine->name,
                    'serveros.machine.id' => (string) $machine->id,
                    'serveros.app' => $app,
                    'container.name' => str_starts_with((string) $key, 'docker:') ? $name : null,
                    'systemd.unit' => str_starts_with((string) $key, 'systemd:') ? substr((string) $key, 8) : null,
                ])],
                'scopeLogs' => [['scope' => ['name' => 'serveros.logs', 'version' => '1'], 'logRecords' => $group->map(fn (LogEntry $line) => self::record($line))->values()->all()]],
            ];
        }

        return ['resourceLogs' => $resources];
    }

    /** @return array<string, mixed> */
    private static function record(LogEntry $line): array
    {
        [$number, $text] = match ($line->level) {
            'error' => [17, 'ERROR'],
            'warn' => [13, 'WARN'],
            'debug' => [5, 'DEBUG'],
            default => [9, 'INFO'],
        };

        return [
            'timeUnixNano' => Otlp::nanos($line->logged_at),
            'observedTimeUnixNano' => Otlp::nanos($line->logged_at),
            'severityNumber' => $number,
            'severityText' => $text,
            'body' => ['stringValue' => mb_scrub($line->message)],
            'attributes' => Otlp::attributes(['log.iostream' => $line->stream]),
            ...self::trace($line->message),
        ];
    }

    /**
     * The trace a line was written in, when the app says so in it.
     *
     * @return array<string, string>
     */
    public static function trace(string $message): array
    {
        if (preg_match('/trace[_-]?id["\']?\s*[=:]\s*["\']?([0-9a-f]{32})\b/i', $message, $m) !== 1 || trim($m[1], '0') === '') {
            return [];
        }
        $found = ['traceId' => strtolower($m[1])];
        if (preg_match('/span[_-]?id["\']?\s*[=:]\s*["\']?([0-9a-f]{16})\b/i', $message, $m) === 1) {
            $found['spanId'] = strtolower($m[1]);
        }

        return $found;
    }
}
