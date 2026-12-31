<?php

namespace App\Support\Otel;

use App\Models\OtelCall;
use App\Models\OtelCollector;
use App\Models\OtelRequest;
use App\Models\OtelTrace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * What a machine's collector sends the panel: the traces worth keeping, a
 * count of every request, query and call, the apps' own metrics, and how its
 * sends to the workspace's destinations are going.
 *
 * Headers, query strings and anything that names a person are left out of
 * what's kept. The copy that goes to a workspace's own service isn't
 * touched.
 *
 * @phpstan-import-type Span from OtelTrace
 *
 * @phpstan-type Count array{columns: array<string, string|int>, n: int, errors: int, ms: float, buckets: list<int>}
 */
final class TraceIngest
{
    private const int SPANS = 300;

    /** How many traces are read and written at once. */
    private const int TOGETHER = 200;

    /** Two sends with the same traces can still stop each other, and then one of them goes again. */
    private const int TRIES = 5;

    private const string REST = 'everything else';

    private const int ATTRIBUTES = 24;

    /** @var array<int, string> */
    private const array KINDS = [1 => 'internal', 2 => 'server', 3 => 'client', 4 => 'producer', 5 => 'consumer'];

    /** Spans the tracer adds round a request for the time it spent waiting; they say nothing on their own. */
    private const array WRAPPERS = ['in queue', 'processing'];

    /** @param  array<string, mixed>  $payload  an ExportTraceServiceRequest */
    public static function traces(OtelCollector $collector, array $payload): int
    {
        $traces = [];
        foreach (self::list($payload['resourceSpans'] ?? null) as $resource) {
            $about = self::values($resource['resource']['attributes'] ?? null);
            $service = self::name($about['serveros.app'] ?? $about['service.name'] ?? 'unknown', 120);
            foreach (self::list($resource['scopeSpans'] ?? null) as $scope) {
                foreach (self::list($scope['spans'] ?? null) as $raw) {
                    $trace = strtolower((string) (is_string($raw['traceId'] ?? null) ? $raw['traceId'] : ''));
                    if (preg_match('/^[0-9a-f]{32}$/', $trace) === 1 && ($span = self::span($raw, $service)) !== null) {
                        $traces[$trace][$span['id']] = $span;
                    }
                }
            }
        }

        // Always in the same order, so two sends with the same traces in them wait for each other instead of locking each other out.
        ksort($traces, SORT_STRING);
        $kept = 0;
        foreach (array_chunk($traces, self::TOGETHER, true) as $some) {
            $kept += self::keep($collector, $some);
        }

        return $kept;
    }

    /**
     * Adds the traces, and joins what's new of the ones already here to them.
     *
     * New ones go in without a lock: MySQL locks the gaps round rows that
     * aren't there, and two sends at once would stop each other.
     *
     * @param  array<string, array<string, Span>>  $traces  their spans, by trace
     * @return int how many were kept
     */
    private static function keep(OtelCollector $collector, array $traces): int
    {
        $here = $traces === [] ? [] : self::rows($collector, array_keys($traces))->pluck('trace_id')->flip()->all();
        $new = array_filter(array_map(fn (array $spans) => self::row($collector, $spans), array_diff_key($traces, $here)));
        $new = $new === [] ? [] : array_slice($new, 0, self::room($collector->workspace_id, count($new)), true);
        $add = array_map(fn (string|int $trace) => [...$new[$trace], 'trace_id' => (string) $trace], array_keys($new));
        $added = $add === [] ? 0 : DB::transaction(fn () => OtelTrace::query()->insertOrIgnore($add), self::TRIES);
        // Fewer went in than were sent: another send had part of one of these at the same moment and got there first.
        $grow = array_intersect_key($traces, $added < count($new) ? $here + $new : $here);
        if ($grow !== []) {
            DB::transaction(fn () => self::grow($collector, $grow), self::TRIES);
        }

        return count($new + $grow);
    }

    /** @param  array<string, array<string, Span>>  $traces  what's new of traces that are here already */
    private static function grow(OtelCollector $collector, array $traces): void
    {
        $save = [];
        foreach (self::rows($collector, array_keys($traces))->orderBy('trace_id')->lockForUpdate()->get(['trace_id', 'spans']) as $was) {
            $row = self::row($collector, $traces[$was->trace_id] + array_column($was->spans, null, 'id'));
            if ($row !== null) {
                $save[] = [...$row, 'trace_id' => $was->trace_id];
            }
        }
        if ($save !== []) {
            OtelTrace::query()->upsert($save, ['workspace_id', 'trace_id', 'machine_id'], ['service', 'name', 'started_at', 'duration_us', 'error', 'failure', 'entry', 'span_count', 'spans']);
        }
    }

    /**
     * @param  list<string|int>  $traces
     * @return Builder<OtelTrace>
     */
    private static function rows(OtelCollector $collector, array $traces): Builder
    {
        return OtelTrace::query()->where('workspace_id', $collector->workspace_id)->where('machine_id', $collector->machine_id)->whereIn('trace_id', array_map(strval(...), $traces));
    }

    /**
     * A trace as its row, all but its id, or null when there's nothing in it to keep.
     *
     * @param  array<string, Span>  $spans
     * @return array<string, mixed>|null
     */
    private static function row(OtelCollector $collector, array $spans): ?array
    {
        $spans = self::unwrap($spans);
        if ($spans === []) {
            return null;
        }
        usort($spans, fn (array $a, array $b) => [$a['at'], -$a['us']] <=> [$b['at'], -$b['us']]);
        $spans = array_slice($spans, 0, self::SPANS);
        $ids = array_column($spans, null, 'id');
        // Where it came in: the span nothing here called, a request rather than a call out of one.
        $tops = array_values(array_filter($spans, fn (array $span) => $span['parent'] === null || ! isset($ids[$span['parent']])));
        // Spans that only point at each other have no top, so the first will do.
        $top = $tops[0] ?? $spans[0];
        $asked = array_values(array_filter($spans, fn (array $span) => in_array($span['kind'], ['server', 'consumer'], true)));
        $main = $top['kind'] === 'client' && $asked !== [] ? $asked[0] : $top;
        $start = $spans[0]['at'];

        return (new OtelTrace)->forceFill([
            'workspace_id' => $collector->workspace_id,
            'machine_id' => $collector->machine_id,
            'service' => $main['service'],
            'name' => $main['name'],
            'started_at' => intdiv($start, 1000),
            'duration_us' => max(array_map(fn (array $span) => $span['at'] + $span['us'], $spans)) - $start,
            'error' => array_filter($spans, fn (array $span) => $span['error']) !== [],
            'failure' => self::failure($spans),
            'entry' => $top['parent'] === null,
            'span_count' => count($spans),
            'spans' => $spans,
        ])->getAttributes();
    }

    /**
     * What went wrong in a trace, in one line, the same for each time it
     * happens: long numbers and IDs are left out of it.
     *
     * @param  list<Span>  $spans  in the order they started
     */
    private static function failure(array $spans): ?string
    {
        // The last to start is the deepest: what the ones above it failed because of.
        $failed = array_reverse(array_values(array_filter($spans, fn (array $span) => $span['error'])));
        if ($failed === []) {
            return null;
        }
        $said = null;
        foreach ($failed as $span) {
            if (($thrown = $span['exceptions'][0] ?? null) !== null) {
                $said = class_basename($thrown['type']).($thrown['message'] === '' ? '' : ': '.$thrown['message']);
                break;
            }
            $said ??= $span['message'] ?? null;
        }
        $status = $failed[count($failed) - 1]['attributes']['http.response.status_code'] ?? $failed[count($failed) - 1]['attributes']['http.status_code'] ?? null;
        $said ??= $status !== null ? 'Answered with '.$status : $failed[0]['name'].' failed';
        $said = trim((string) strtok($said, "\r\n"));
        // An address's query goes too, since that's where the secrets are.
        $said = (string) preg_replace(['/(?<=\S)\?\S+/', '/\b[0-9a-f]{8}-[0-9a-f-]{27}\b/i', '/\b(?=[a-z]*\d)[0-9a-f]{12,}\b/i', '/(?<![\w\[$.])\d{4,}(?![\w\]])/'], ['', '…', '…', '…'], $said);

        return mb_substr($said, 0, 160);
    }

    /** How many of these new traces fit in what a workspace keeps in a day. */
    private static function room(int $workspaceId, int $new): int
    {
        $key = 'otel-traces:'.$workspaceId.':'.now()->format('Ymd');
        Cache::add($key, 0, 90000);
        $before = (int) Cache::increment($key, $new) - $new;

        return max(0, min($new, (int) config('otel.traces_per_day') - $before));
    }

    /**
     * Takes out the tracer's wrappers, joining what they held to their parent.
     *
     * @param  array<string, Span>  $spans
     * @return array<string, Span>
     */
    private static function unwrap(array $spans): array
    {
        $gone = array_filter($spans, fn (array $span) => $span['kind'] === 'internal' && in_array($span['name'], self::WRAPPERS, true));
        $left = array_diff_key($spans, $gone);
        foreach ($left as $id => $span) {
            for ($i = 0; $i < 10 && $span['parent'] !== null && isset($gone[$span['parent']]); $i++) {
                $span['parent'] = $gone[$span['parent']]['parent'];
            }
            $left[$id] = $span;
        }

        return $left;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return Span|null
     */
    private static function span(array $raw, string $service): ?array
    {
        $id = strtolower(is_string($raw['spanId'] ?? null) ? $raw['spanId'] : '');
        $start = self::micros($raw['startTimeUnixNano'] ?? null);
        $end = self::micros($raw['endTimeUnixNano'] ?? null);
        if (preg_match('/^[0-9a-f]{16}$/', $id) !== 1 || $start === 0) {
            return null;
        }
        $parent = strtolower(is_string($raw['parentSpanId'] ?? null) ? $raw['parentSpanId'] : '');
        $status = is_array($raw['status'] ?? null) ? $raw['status'] : [];
        $exceptions = [];
        foreach (self::list($raw['events'] ?? null) as $event) {
            if (($event['name'] ?? null) === 'exception' && count($exceptions) < 3) {
                $about = self::values($event['attributes'] ?? null);
                $exceptions[] = [
                    'type' => self::name($about['exception.type'] ?? 'Exception', 200),
                    'message' => mb_substr($about['exception.message'] ?? '', 0, 1000),
                    'stack' => mb_substr($about['exception.stacktrace'] ?? '', 0, 6000),
                ];
            }
        }

        return [
            'id' => $id,
            'parent' => preg_match('/^[0-9a-f]{16}$/', $parent) === 1 && trim($parent, '0') !== '' ? $parent : null,
            'service' => $service,
            'name' => self::name(is_string($raw['name'] ?? null) ? $raw['name'] : '', 160),
            'kind' => self::KINDS[(int) ($raw['kind'] ?? 1)] ?? 'internal',
            'at' => $start,
            'us' => max(0, $end - $start),
            'error' => in_array($status['code'] ?? null, [2, 'STATUS_CODE_ERROR'], true),
            ...array_filter([
                'message' => is_string($status['message'] ?? null) ? mb_substr($status['message'], 0, 500) : '',
                'attributes' => self::shown(self::values($raw['attributes'] ?? null)),
                'exceptions' => $exceptions,
            ], fn ($value) => $value !== '' && $value !== []),
        ];
    }

    /**
     * @param  array<string, string>  $values
     * @return array<string, string>
     */
    private static function shown(array $values): array
    {
        $shown = [];
        foreach ($values as $key => $value) {
            if (preg_match('/^(http\.request\.header|http\.response\.header|url\.query|user\.|enduser\.|client\.|session\.|db\.query\.parameter|messaging\.message\.body)/', $key) === 1
                || preg_match('/(password|secret|token|authorization|cookie|api[_-]?key)/i', $key) === 1) {
                continue;
            }
            if (str_starts_with($key, 'url.') || $key === 'http.url' || $key === 'http.target') {
                // Without its query or a sign-in in it: those are where the secrets are.
                $value = (string) preg_replace('#^([a-z][a-z0-9+.-]*://)[^/@]*@#i', '$1', explode('#', explode('?', $value, 2)[0], 2)[0]);
            }
            if ($key === 'db.query.text' || $key === 'db.statement') {
                // Most instrumentation has a ? for each value already. What doesn't gets one here.
                $value = (string) preg_replace(["/'(?:[^'\\\\]|''|\\\\.)*+(?:'|$)/s", '/(?<![\w$.])\d+(?:\.\d+)?\b/'], '?', $value);
            }
            $shown[mb_substr($key, 0, 100)] = mb_substr($value, 0, 500);
            if (count($shown) >= self::ATTRIBUTES) {
                break;
            }
        }

        return $shown;
    }

    /** @param  array<string, mixed>  $payload  an ExportMetricsServiceRequest */
    public static function metrics(OtelCollector $collector, array $payload): void
    {
        $requests = [];
        $calls = [];
        $delivery = [];
        $own = [];
        foreach (self::list($payload['resourceMetrics'] ?? null) as $resource) {
            $about = self::values($resource['resource']['attributes'] ?? null);
            foreach (self::list($resource['scopeMetrics'] ?? null) as $scope) {
                foreach (self::list($scope['metrics'] ?? null) as $metric) {
                    $name = is_string($metric['name'] ?? null) ? $metric['name'] : '';
                    if ($name === CollectorConfig::REQUESTS.'.duration') {
                        foreach (self::list($metric['histogram']['dataPoints'] ?? null) as $point) {
                            self::count($requests, $point, fn (array $values) => [
                                'service' => self::name($about['serveros.app'] ?? $values['service.name'] ?? $about['service.name'] ?? 'unknown', 120),
                                'route' => self::name($values['span.name'], 160),
                                'status' => self::status($values),
                            ]);
                        }
                    } elseif ($name === CollectorConfig::CALLS.'.duration') {
                        foreach (self::list($metric['histogram']['dataPoints'] ?? null) as $point) {
                            self::count($calls, $point, function (array $values) use ($about): array {
                                $service = self::name($about['serveros.app'] ?? $values['service.name'] ?? $about['service.name'] ?? 'unknown', 120);
                                [$kind, $target] = self::called($values);
                                $name = self::name($values['span.name'], 160);

                                return ['service' => $service, 'kind' => $kind, 'target' => $target, 'name' => $name, 'hash' => hash('xxh128', "{$service}\0{$kind}\0{$target}\0{$name}")];
                            });
                        }
                    } elseif (preg_match('/^otelcol_exporter_(sent|send_failed)_/', $name, $m) === 1) {
                        foreach (self::list($metric['sum']['dataPoints'] ?? null) as $point) {
                            $exporter = self::values($point['attributes'] ?? null)['exporter'] ?? '';
                            if (preg_match('#^otlp_http/d(\d+)$#', $exporter, $id) === 1) {
                                $delivery[$id[1]][$m[1]] = ($delivery[$id[1]][$m[1]] ?? 0) + (int) ($point['asInt'] ?? $point['asDouble'] ?? 0);
                            }
                        }
                    } elseif ($name !== '' && ! str_starts_with($name, 'otelcol_') && ! str_starts_with($name, 'serveros.')) {
                        array_push($own, ...self::readings($metric, $about));
                    }
                }
            }
        }
        self::save($collector, OtelRequest::class, $requests, 'requests', ['service', 'route', 'status']);
        self::save($collector, OtelCall::class, $calls, 'calls', ['hash']);
        if ($own !== []) {
            Metrics::keep($collector->workspace_id, $collector->machine_id, $own);
        }
        if ($delivery !== []) {
            self::delivery($collector, $delivery);
        }
    }

    /** @param  array<string, string>  $values */
    private static function status(array $values): int
    {
        $status = (int) ($values['http.response.status_code'] ?? $values['http.status_code'] ?? 0);

        return $status >= 100 && $status <= 599 ? $status : 0;
    }

    /**
     * What a call out of an app was to: a kind of database, a queue, or an address.
     *
     * @param  array<string, string>  $values
     * @return array{0: string, 1: string}
     */
    private static function called(array $values): array
    {
        $address = $values['server.address'] ?? $values['net.peer.name'] ?? $values['http.host'] ?? '';
        $database = $values['db.system.name'] ?? $values['db.system'] ?? '';
        $queue = $values['messaging.system'] ?? '';
        $rpc = $values['rpc.system'] ?? '';

        return match (true) {
            isset($values['otel.metric.overflow']) => ['other', self::REST],
            $database !== '' => ['database', self::name($database, 120)],
            $queue !== '' => ['queue', self::name($queue, 120)],
            $rpc !== '' => ['rpc', self::name($address ?: $rpc, 120)],
            default => ['http', self::name($address, 120)],
        };
    }

    /**
     * A metric an app sends itself, as readings to keep.
     *
     * @param  array<string, mixed>  $metric
     * @param  array<string, string>  $about
     * @return list<array{service: string, name: string, kind: string, unit: string, description: string, labels: array<string, string>, at: int, n: int, total: float, lowest: float|null, highest: float|null}>
     */
    private static function readings(array $metric, array $about): array
    {
        $kind = match (true) {
            is_array($metric['sum'] ?? null) => ($metric['sum']['isMonotonic'] ?? false) ? 'counter' : 'gauge',
            is_array($metric['gauge'] ?? null) => 'gauge',
            is_array($metric['histogram'] ?? null) => 'histogram',
            is_array($metric['exponentialHistogram'] ?? null) => 'histogram',
            default => null,
        };
        if ($kind === null) {
            return [];
        }
        $body = $metric['sum'] ?? $metric['gauge'] ?? $metric['histogram'] ?? $metric['exponentialHistogram'];
        // A counter that only says where it's got to can't be added up. The collector has turned those into what's new since last time.
        if ($kind !== 'gauge' && ! in_array($body['aggregationTemporality'] ?? null, [1, 'AGGREGATION_TEMPORALITY_DELTA'], true)) {
            return [];
        }
        $readings = [];
        foreach (self::list($body['dataPoints'] ?? null) as $point) {
            $value = $kind === 'histogram' ? ($point['sum'] ?? 0) : ($point['asDouble'] ?? $point['asInt'] ?? null);
            $n = $kind === 'histogram' ? (int) ($point['count'] ?? 0) : 1;
            if (! is_numeric($value) || $n < 1 || ! is_finite((float) $value)) {
                continue;
            }
            $value = (float) $value;
            $readings[] = [
                'service' => self::name($about['serveros.app'] ?? $about['service.name'] ?? 'unknown', 120),
                'name' => self::name((string) $metric['name'], 160),
                'kind' => $kind,
                'unit' => is_string($metric['unit'] ?? null) ? mb_substr($metric['unit'], 0, 40) : '',
                'description' => is_string($metric['description'] ?? null) ? mb_substr($metric['description'], 0, 300) : '',
                'labels' => self::shown(self::values($point['attributes'] ?? null)),
                'at' => self::when($point),
                'n' => $n,
                'total' => $value,
                'lowest' => $kind === 'histogram' ? (is_numeric($point['min'] ?? null) ? (float) $point['min'] : null) : $value,
                'highest' => $kind === 'histogram' ? (is_numeric($point['max'] ?? null) ? (float) $point['max'] : null) : $value,
            ];
        }

        return $readings;
    }

    /** @param  array<string, mixed>  $point  when it's from, in unix seconds */
    private static function when(array $point): int
    {
        $at = intdiv(self::micros($point['timeUnixNano'] ?? null), 1_000_000) ?: now()->getTimestamp();

        // A machine whose clock is out still counts as now.
        return abs($at - now()->getTimestamp()) > 3600 ? now()->getTimestamp() : $at;
    }

    /**
     * @param  array<string, Count>  $counts
     * @param  array<string, mixed>  $point
     * @param  \Closure(array<string, string>): array<string, string|int>  $what  the columns that say what was counted
     *
     * @param-out array<string, Count>  $counts
     */
    private static function count(array &$counts, array $point, \Closure $what): void
    {
        $values = self::values($point['attributes'] ?? null);
        if (($values['otel.metric.overflow'] ?? '') === 'true') {
            // An app with more kinds of request than the collector keeps apart: the rest come as one.
            $values['span.name'] = self::REST;
        }
        $n = (int) ($point['count'] ?? 0);
        $buckets = array_map(intval(...), array_values(is_array($point['bucketCounts'] ?? null) ? $point['bucketCounts'] : []));
        if ($n < 1 || count($buckets) !== OtelRequest::BUCKETS || ! isset($values['span.name'])) {
            return;
        }
        $columns = $what($values);
        $at = self::when($point);
        $columns['at'] = $at - $at % OtelRequest::SECONDS;

        $key = implode("\0", $columns);
        $row = $counts[$key] ?? ['columns' => $columns, 'n' => 0, 'errors' => 0, 'ms' => 0.0, 'buckets' => array_fill(0, OtelRequest::BUCKETS, 0)];
        $counts[$key] = [
            'columns' => $columns,
            'n' => $row['n'] + $n,
            'errors' => $row['errors'] + (($values['status.code'] ?? '') === 'STATUS_CODE_ERROR' ? $n : 0),
            'ms' => $row['ms'] + (float) ($point['sum'] ?? 0),
            'buckets' => array_map(fn (int $was, int $more) => $was + $more, $row['buckets'], $buckets),
        ];
    }

    /**
     * Adds the counts to what's there for the same five minutes.
     *
     * @param  class-string<OtelRequest>|class-string<OtelCall>  $model
     * @param  array<string, Count>  $counts
     * @param  string  $number  the column with how many
     * @param  list<string>  $by  the columns that tell its rows apart, besides the machine and the time
     */
    private static function save(OtelCollector $collector, string $model, array $counts, string $number, array $by): void
    {
        if ($counts === []) {
            return;
        }
        DB::transaction(function () use ($collector, $model, $counts, $number, $by): void {
            $columns = array_column($counts, 'columns');
            $rows = $model::query()->where('machine_id', $collector->machine_id)->whereIn('at', array_values(array_unique(array_column($columns, 'at'))))
                ->whereIn($by[0], array_values(array_unique(array_column($columns, $by[0]))))->lockForUpdate()->get();
            $was = $rows->keyBy(fn (OtelRequest|OtelCall $row) => implode("\0", array_map(fn (string $column) => $row->getAttribute($column), [...$by, 'at'])));
            $save = [];
            foreach ($counts as $count) {
                $old = $was->get(implode("\0", array_map(fn (string $column) => $count['columns'][$column], [...$by, 'at'])));
                $one = [
                    'workspace_id' => $collector->workspace_id, 'machine_id' => $collector->machine_id, ...$count['columns'],
                    $number => $count['n'] + (int) $old?->getAttribute($number),
                    'errors' => $count['errors'] + ($old->errors ?? 0),
                    'total_ms' => $count['ms'] + ($old->total_ms ?? 0),
                ];
                foreach (self::buckets() as $i => $column) {
                    $one[$column] = $count['buckets'][$i] + (int) $old?->getAttribute($column);
                }
                $save[] = $one;
            }
            foreach (array_chunk($save, 200) as $chunk) {
                $model::query()->upsert($chunk, ['machine_id', ...$by, 'at'], [$number, 'errors', 'total_ms', ...self::buckets()]);
            }
        });
    }

    /** @return list<string> */
    public static function buckets(): array
    {
        return array_map(fn (int $i) => 'b'.$i, range(1, OtelRequest::BUCKETS));
    }

    /**
     * The collector counts from when it started, so a count that grew is what
     * was sent (or failed) since the last one.
     *
     * @param  array<int|string, array<string, int>>  $delivery
     */
    private static function delivery(OtelCollector $collector, array $delivery): void
    {
        $was = $collector->delivery ?? [];
        $now = now()->toIso8601String();
        $next = [];
        foreach ($delivery as $id => $counts) {
            $old = $was[$id] ?? ['sent' => 0, 'failed' => 0, 'sentAt' => null, 'failedAt' => null];
            $sent = $counts['sent'] ?? 0;
            $failed = $counts['send_failed'] ?? 0;
            $next[$id] = [
                'sent' => $sent,
                'failed' => $failed,
                'sentAt' => $sent > ($sent < $old['sent'] ? 0 : $old['sent']) ? $now : $old['sentAt'],
                'failedAt' => $failed > ($failed < $old['failed'] ? 0 : $old['failed']) ? $now : $old['failedAt'],
            ];
        }
        $collector->forceFill(['delivery' => $next + $was])->save();
    }

    /** @return list<array<string, mixed>> */
    private static function list(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_array(...))) : [];
    }

    /** @return array<string, string> attributes by name, as text */
    private static function values(mixed $attributes): array
    {
        $values = [];
        foreach (self::list($attributes) as $one) {
            $value = is_array($one['value'] ?? null) ? (array_values($one['value'])[0] ?? null) : null;
            if (! is_string($one['key'] ?? null) || $value === null) {
                continue;
            }
            $values[$one['key']] = match (true) {
                is_bool($value) => $value ? 'true' : 'false',
                is_scalar($value) => mb_scrub((string) $value),
                default => (string) json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE),
            };
        }

        return $values;
    }

    private static function name(string $value, int $most): string
    {
        $value = trim((string) preg_replace('/\s+/', ' ', $value));
        // A route some apps name by its whole address: the part before ? is enough.
        $value = explode('?', $value, 2)[0];

        return $value === '' ? 'unknown' : mb_substr($value, 0, $most);
    }

    /** OTLP's nanoseconds, a string or a number, as microseconds. */
    private static function micros(mixed $nanos): int
    {
        return is_numeric($nanos) ? (is_string($nanos) && ctype_digit($nanos) ? (int) substr($nanos, 0, -3) : intdiv((int) $nanos, 1000)) : 0;
    }
}
