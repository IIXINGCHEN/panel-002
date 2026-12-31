<?php

namespace App\Support\Otel;

use App\Models\OtelDestination;
use App\Support\Integrations\IntegrationFailed;
use App\Support\Integrations\PinnedAddress;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * OTLP over HTTP as JSON: the shapes OpenTelemetry services take, and
 * sending them to one with its headers.
 *
 * @phpstan-type Attributes array<string, string|int|float|bool|null>
 * @phpstan-type SpanInput array{trace: string, id: string, parent?: string|null, name: string, kind?: int, start: int, end: int, attributes?: Attributes, error?: string|null, failed?: bool, events?: list<array{name: string, at: int, attributes: Attributes}>}
 */
final class Otlp
{
    public const int TIMEOUT = 15;

    public const int INTERNAL = 1;

    public const int SERVER = 2;

    public const int CLIENT = 3;

    public const int CONSUMER = 5;

    /** Header names a destination can't set: they're the request's own. */
    public const array OWN_HEADERS = ['host', 'content-type', 'content-length', 'content-encoding', 'transfer-encoding', 'connection'];

    /**
     * Values as OTLP writes them. Nulls and empty strings are left out.
     *
     * @param  Attributes  $values
     * @return list<array{key: string, value: array<string, string|float|bool>}>
     */
    public static function attributes(array $values): array
    {
        $out = [];
        foreach ($values as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $out[] = ['key' => $key, 'value' => match (true) {
                is_bool($value) => ['boolValue' => $value],
                is_int($value) => ['intValue' => (string) $value],
                is_float($value) => ['doubleValue' => $value],
                default => ['stringValue' => mb_scrub($value)],
            }];
        }

        return $out;
    }

    /** A trace or span id made from a name, so sending the same thing twice is the same trace. */
    public static function id(string $from, int $length = 16): string
    {
        return substr(hash('sha256', $from), 0, $length);
    }

    /**
     * @param  SpanInput  $span
     * @return array<string, mixed>
     */
    public static function span(array $span): array
    {
        $failed = ($span['failed'] ?? false) || ($span['error'] ?? null) !== null;

        return array_filter([
            'traceId' => $span['trace'],
            'spanId' => $span['id'],
            'parentSpanId' => $span['parent'] ?? '',
            'name' => mb_scrub($span['name']),
            'kind' => $span['kind'] ?? self::INTERNAL,
            'startTimeUnixNano' => self::nanos($span['start']),
            'endTimeUnixNano' => self::nanos(max($span['start'], $span['end'])),
            'attributes' => self::attributes($span['attributes'] ?? []),
            'events' => array_map(fn (array $event) => ['name' => $event['name'], 'timeUnixNano' => self::nanos($event['at']), 'attributes' => self::attributes($event['attributes'])], $span['events'] ?? []),
            'status' => $failed ? array_filter(['code' => 2, 'message' => mb_scrub(mb_substr((string) ($span['error'] ?? ''), 0, 1000))]) : [],
        ], fn ($value) => $value !== '' && $value !== []);
    }

    /** Milliseconds as OTLP's nanoseconds, which are too big for a JSON number. */
    public static function nanos(int $ms): string
    {
        return $ms.'000000';
    }

    /**
     * Sends one request of a signal (traces, metrics or logs).
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws IntegrationFailed
     */
    public static function send(OtelDestination $destination, string $signal, array $payload): void
    {
        $url = $destination->endpoint.'/v1/'.$signal;
        $host = PinnedAddress::host($destination->endpoint);
        try {
            $options = PinnedAddress::options($url, 'endpoint');
        } catch (IntegrationFailed $e) {
            // Nothing was sent yet, so its words can be shown as they are.
            throw IntegrationFailed::hint($e->getMessage(), $e->reason, null, 'endpoint');
        }
        $headers = $destination->headers ?? [];
        $body = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $packed = strlen($body) > 2048 ? gzencode($body, 5) : false;

        try {
            $response = Http::timeout(self::TIMEOUT)->connectTimeout(5)
                ->withOptions($options)
                ->withHeaders([...$headers, 'User-Agent' => 'ServerOS', ...($packed === false ? [] : ['Content-Encoding' => 'gzip'])])
                ->acceptJson()
                ->withBody($packed === false ? $body : $packed, 'application/json')
                ->post($url);
        } catch (ConnectionException) {
            throw IntegrationFailed::hint(self::t(':host couldn’t be reached. Check the address.', ['host' => $host]), IntegrationFailed::UNAVAILABLE, null, 'endpoint');
        }

        $status = $response->status();
        if ($status === 401 || $status === 403) {
            throw IntegrationFailed::hint(self::t(':host turned the headers down (:status). Check the key, and that it may write :signal.', ['host' => $host, 'status' => $status, 'signal' => self::signal($signal)]), IntegrationFailed::CREDENTIALS, $status, 'headers');
        }
        if ($status === 404 || $status === 405) {
            throw IntegrationFailed::hint(self::t('Nothing takes :signal at :url. Use the OTLP HTTP address without /v1/:path, or turn :signal off.', ['signal' => self::signal($signal), 'url' => $url, 'path' => $signal]), IntegrationFailed::NOT_FOUND, $status, 'endpoint');
        }
        if (! $response->successful()) {
            $said = self::said($response, $headers);

            throw new IntegrationFailed($said === ''
                ? self::t(':host answered :status.', ['host' => $host, 'status' => $status])
                : self::t(':host answered :status: :message', ['host' => $host, 'status' => $status, 'message' => $said]), $status >= 500 || $status === 429 ? IntegrationFailed::UNAVAILABLE : IntegrationFailed::INVALID, $status);
        }

        $partial = $response->json('partialSuccess');
        $rejected = is_array($partial) ? (int) ($partial['rejectedSpans'] ?? $partial['rejectedDataPoints'] ?? $partial['rejectedLogRecords'] ?? 0) : 0;
        if ($rejected > 0) {
            throw new IntegrationFailed(self::t(':host turned :count away: :message', ['host' => $host, 'count' => $rejected, 'message' => self::hide((string) ($partial['errorMessage'] ?? ''), $headers)]), IntegrationFailed::INVALID, 200, 'endpoint',
                self::t(':host answered, but turned the :signal away. Its own settings may limit what it takes.', ['host' => $host, 'signal' => self::signal($signal)]));
        }
    }

    /**
     * What a service said about a request it turned down, with the headers
     * taken out in case it echoes them back.
     *
     * @param  array<string, string>  $headers
     */
    private static function said(Response $response, array $headers): string
    {
        $message = $response->json('message') ?? $response->json('error');
        if (! is_string($message) || trim($message) === '') {
            $message = trim(strip_tags($response->body()));
        }

        return trim(mb_substr(self::hide(mb_scrub($message), $headers), 0, 200));
    }

    /** @param  array<string, string>  $headers */
    private static function hide(string $text, array $headers): string
    {
        $secrets = [];
        foreach ($headers as $value) {
            foreach ([$value, (string) preg_replace('/^\S+\s+/', '', $value)] as $secret) {
                if (strlen($secret) >= 4) {
                    array_push($secrets, $secret, rawurlencode($secret));
                }
            }
        }

        return str_replace($secrets, '…', $text);
    }

    public static function signal(string $signal): string
    {
        return self::t(match ($signal) {
            'traces' => 'traces',
            'metrics' => 'metrics',
            default => 'logs',
        });
    }

    /** @param  array<string, string|int>  $replace */
    public static function t(string $text, array $replace = []): string
    {
        return is_string($line = __($text, $replace)) ? $line : $text;
    }
}
