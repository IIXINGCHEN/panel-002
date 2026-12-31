<?php

namespace App\Support\Otel;

use App\Support\Sentry\Scrub;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Records what a self-hosted panel does as traces and logs: each request and
 * queued job with its database queries, and every line it logs, errors with
 * where they came from. Queries never carry their values, and error text
 * goes through the same scrubbing as crash reports do.
 *
 * Machines reporting in and pages asking for news make most of a panel's
 * requests, so those are kept only when they're slow or fail.
 */
final class PanelRecorder
{
    private const int QUERIES = 100;

    private const int LINES = 200;

    /** Requests that come all day long. */
    private const string ROUTINE = '#^(api/(gateway|otel|daemon|metrics)|up$|livewire|broadcasting|_debugbar)#';

    private const int SLOW_MS = 500;

    private ?string $trace = null;

    private string $root = '';

    private int $start = 0;

    private int $dropped = 0;

    /** @var list<array<string, mixed>> */
    private array $spans = [];

    /** @var list<array<string, mixed>> */
    private array $logs = [];

    /** @var list<array{name: string, at: int, attributes: array<string, string>}> */
    private array $exceptions = [];

    private bool $busy = false;

    public function listen(): void
    {
        Event::listen(QueryExecuted::class, $this->query(...));
        Event::listen(MessageLogged::class, $this->logged(...));
        Event::listen(RequestHandled::class, $this->requested(...));
        Event::listen(JobProcessing::class, fn () => $this->begin(self::now()));
        Event::listen(JobProcessed::class, fn (JobProcessed $event) => $this->worked($event->job->resolveName(), $event->job->getQueue(), null));
        Event::listen(JobFailed::class, fn (JobFailed $event) => $this->worked($event->job->resolveName(), $event->job->getQueue(), $event->exception));
    }

    private function begin(int $start): void
    {
        $this->trace = bin2hex(random_bytes(16));
        $this->root = bin2hex(random_bytes(8));
        $this->start = $start;
        $this->dropped = 0;
        $this->spans = $this->logs = $this->exceptions = [];
    }

    private function query(QueryExecuted $event): void
    {
        if ($this->busy) {
            return;
        }
        $this->started();
        if (count($this->spans) >= self::QUERIES) {
            $this->dropped++;

            return;
        }
        $end = self::now();
        $sql = trim((string) preg_replace('/\s+/', ' ', $event->sql));
        $what = strtoupper(strtok($sql, ' ') ?: 'QUERY');
        $table = preg_match('/\b(?:from|into|update|table)\s+["`]?([\w.]+)/i', $sql, $m) === 1 ? $m[1] : null;
        $this->spans[] = Otlp::span([
            'trace' => (string) $this->trace, 'id' => bin2hex(random_bytes(8)), 'parent' => $this->root,
            'name' => trim($what.' '.$table), 'kind' => Otlp::CLIENT, 'start' => $end - (int) round($event->time), 'end' => $end,
            'attributes' => [
                'db.system.name' => match ($event->connection->getDriverName()) {
                    'pgsql' => 'postgresql',
                    default => $event->connection->getDriverName(),
                },
                'db.operation.name' => $what,
                'db.collection.name' => $table,
                // As it was written, with a ? for each value.
                'db.query.text' => mb_substr($sql, 0, 2000),
            ],
        ]);
    }

    private function logged(MessageLogged $event): void
    {
        if ($this->busy) {
            return;
        }
        $this->started();
        $at = self::now();
        $exception = $event->context['exception'] ?? null;
        $about = $exception instanceof Throwable ? self::exception($exception) : [];
        if ($about !== [] && count($this->exceptions) < 5) {
            $this->exceptions[] = ['name' => 'exception', 'at' => $at, 'attributes' => $about];
        }
        if (count($this->logs) >= self::LINES) {
            return;
        }
        [$number, $text] = match ($event->level) {
            'debug' => [5, 'DEBUG'],
            'info' => [9, 'INFO'],
            'notice' => [10, 'INFO'],
            'warning' => [13, 'WARN'],
            'error' => [17, 'ERROR'],
            default => [21, 'FATAL'],
        };
        $this->logs[] = [
            'timeUnixNano' => Otlp::nanos($at),
            'observedTimeUnixNano' => Otlp::nanos($at),
            'severityNumber' => $number,
            'severityText' => $text,
            'body' => ['stringValue' => mb_substr(Scrub::text(mb_scrub((string) $event->message)), 0, 8000)],
            'attributes' => Otlp::attributes($about),
            'traceId' => $this->trace,
            'spanId' => $this->root,
        ];
    }

    private function requested(RequestHandled $event): void
    {
        $this->started();
        $request = $event->request;
        $status = $event->response->getStatusCode();
        $uri = $request->route()?->uri();
        $failed = $status >= Response::HTTP_INTERNAL_SERVER_ERROR;
        $slow = self::now() - $this->start >= self::SLOW_MS;
        $routine = preg_match(self::ROUTINE, $request->path()) === 1 || ($request->isMethod('GET') && $request->headers->has('X-Inertia-Partial-Data'));

        $this->finish($request->method().' '.($uri === null ? '(no page)' : '/'.ltrim($uri, '/')), Otlp::SERVER, [
            'http.request.method' => $request->method(),
            'http.route' => $uri === null ? null : '/'.ltrim($uri, '/'),
            'http.response.status_code' => $status,
        ], $failed, ! $routine || $failed || $slow);
    }

    private function worked(string $job, string $queue, ?Throwable $failure): void
    {
        $this->started();
        if ($failure !== null && $this->exceptions === []) {
            $this->exceptions[] = ['name' => 'exception', 'at' => self::now(), 'attributes' => self::exception($failure)];
        }
        // Its own sends would be about nothing but themselves.
        $this->finish('job '.class_basename($job), Otlp::CONSUMER, ['messaging.destination.name' => $queue, 'code.function.name' => $job], $failure !== null, ! str_starts_with(class_basename($job), 'SendTelemetry'));
    }

    /** @param  array<string, string|int|float|bool|null>  $attributes */
    private function finish(string $name, int $kind, array $attributes, bool $failed, bool $keep): void
    {
        [$spans, $logs, $this->busy] = [$this->spans, $this->logs, true];
        try {
            if (PanelEvents::on()) {
                $root = Otlp::span([
                    'trace' => (string) $this->trace, 'id' => $this->root, 'name' => $name, 'kind' => $kind, 'start' => $this->start, 'end' => self::now(),
                    'attributes' => [...$attributes, 'serveros.queries' => count($spans) + $this->dropped],
                    'failed' => $failed, 'events' => $this->exceptions,
                ]);
                PanelEvents::add($keep || $this->exceptions !== [] ? [$root, ...$spans] : [], $logs);
            }
        } catch (Throwable) {
            // The panel works the same whether or not this could be kept.
        } finally {
            $this->busy = false;
            $this->trace = null;
        }
    }

    // The first query or line of a request comes before anything says one started.
    private function started(): void
    {
        if ($this->trace === null) {
            $came = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
            $this->begin(! app()->runningInConsole() && is_numeric($came) ? (int) ($came * 1000) : self::now());
        }
    }

    /** @return array<string, string> */
    private static function exception(Throwable $e): array
    {
        return [
            'exception.type' => $e::class,
            'exception.message' => mb_substr(Scrub::text(mb_scrub($e->getMessage())), 0, 2000),
            'exception.stacktrace' => mb_substr(self::stack($e), 0, 12000),
        ];
    }

    /** Files, lines and names. PHP's own text of a trace can have the start of each argument in it. */
    private static function stack(Throwable $e): string
    {
        $lines = [$e->getFile().':'.$e->getLine()];
        foreach ($e->getTrace() as $i => $frame) {
            $lines[] = "#{$i} ".(isset($frame['file']) ? $frame['file'].'('.($frame['line'] ?? 0).')' : '[internal function]').': '.($frame['class'] ?? '').($frame['type'] ?? '').$frame['function'].'()';
        }

        return implode("\n", $lines);
    }

    private static function now(): int
    {
        return (int) (microtime(true) * 1000);
    }
}
