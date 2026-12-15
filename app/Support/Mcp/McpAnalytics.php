<?php

namespace App\Support\Mcp;

use App\Mcp\McpServer;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Databuddy MCP analytics, recorded the way @databuddy/sdk's trackMcp records a tool call: which
 * tool, how long it took, how much text it returned and why it failed. Arguments and results never
 * leave the server. Off unless DATABUDDY_API_KEY is set. A request's calls go in one batch after
 * its response is sent.
 */
final class McpAnalytics
{
    public const ENDPOINT = 'https://basket.databuddy.cc/mcp';

    private const BATCH = 100;

    private const ATTEMPTS = 3;

    /** @var list<array<string, mixed>> */
    private array $pending = [];

    public static function enabled(): bool
    {
        $key = config('services.databuddy.api_key');

        return is_string($key) && $key !== '';
    }

    /**
     * Runs a tools/call and records it.
     *
     * @param  array<string, mixed>  $params
     * @param  Closure(): array<string, mixed>  $call
     * @return array<string, mixed>
     */
    public static function track(string $server, array $params, Closure $call, ?string $client = null): array
    {
        $started = hrtime(true);
        try {
            $answer = $call();
        } catch (Throwable $e) {
            self::record($server, $params, ['error' => ['message' => $e->getMessage()]], $started, 'internal_error', $client);

            throw $e;
        }
        self::record($server, $params, $answer, $started, null, $client);

        return $answer;
    }

    /**
     * @param  array<string, mixed>  $params  the tools/call params
     * @param  array<string, mixed>  $answer  the JSON-RPC answer sent back
     * @param  string|null  $code  why it failed, when the server knows better than tool_error
     * @param  string|null  $client  the client's name when the call doesn't carry it
     */
    public static function record(string $server, array $params, array $answer, int|float $started, ?string $code = null, ?string $client = null): void
    {
        if (! self::enabled()) {
            return;
        }

        try {
            app(self::class)->add(self::call($server, $params, $answer, $started, $code, $client));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>
     */
    public static function call(string $server, array $params, array $answer, int|float $started, ?string $code = null, ?string $client = null): array
    {
        $result = is_array($answer['result'] ?? null) ? $answer['result'] : null;
        $error = is_array($answer['error'] ?? null) ? $answer['error'] : null;
        $texts = $result !== null && is_array($result['content'] ?? null)
            ? array_values(array_filter(array_map(fn (mixed $part) => is_array($part) && is_string($part['text'] ?? null) ? $part['text'] : null, $result['content']), 'is_string'))
            : [];
        $failed = $error !== null || ($result['isError'] ?? false) === true;
        $info = $params['_meta']['io.modelcontextprotocol/clientInfo'] ?? null;
        $request = request();

        return array_filter([
            'tool' => is_string($params['name'] ?? null) ? $params['name'] : '',
            'durationMs' => max(0, (int) round((hrtime(true) - $started) / 1e6)),
            'error' => $failed ? self::message($error, $texts) : null,
            'errorCode' => $failed ? ($code ?? (isset($error['code']) && (is_int($error['code']) || is_string($error['code'])) ? (string) $error['code'] : 'tool_error')) : null,
            'outputChars' => array_sum(array_map(mb_strlen(...), $texts)),
            'clientName' => is_array($info) && is_string($info['name'] ?? null) ? $info['name'] : $client,
            'clientVersion' => is_array($info) && is_string($info['version'] ?? null) ? $info['version'] : null,
            'serverName' => $server,
            'serverVersion' => McpServer::VERSION,
            'sessionId' => $request->header('Mcp-Session-Id') ?: null,
            'userAgent' => $request->userAgent() ?: null,
            'timestamp' => (int) floor(microtime(true) * 1000),
            'environment' => app()->environment(),
            'websiteId' => config('services.databuddy.website_id') ?: null,
        ], fn (mixed $value) => $value !== null);
    }

    /**
     * @param  array<mixed>|null  $error
     * @param  list<string>  $texts
     */
    private static function message(?array $error, array $texts): string
    {
        if ($error !== null && is_string($error['message'] ?? null)) {
            return $error['message'];
        }
        $text = array_values(array_filter($texts, fn (string $text) => trim($text) !== ''))[0] ?? null;
        if ($text === null) {
            return 'The tool returned an error without a message';
        }
        $decoded = json_decode($text, true);

        return is_array($decoded) && is_string($decoded['error'] ?? null) ? $decoded['error'] : $text;
    }

    /** @param  array<string, mixed>  $call */
    public function add(array $call): void
    {
        $this->pending[] = $call;
        if (count($this->pending) === 1) {
            defer(fn () => $this->flush());
        }
    }

    public function flush(): void
    {
        $calls = $this->pending;
        $this->pending = [];
        foreach (array_chunk($calls, self::BATCH) as $batch) {
            $this->deliver($batch);
        }
    }

    /** @param  list<array<string, mixed>>  $calls */
    private function deliver(array $calls): void
    {
        try {
            $response = Http::withToken((string) config('services.databuddy.api_key'))
                ->acceptJson()
                ->asJson()
                ->timeout(5)
                ->retry(self::ATTEMPTS, fn (int $attempt) => (int) (500 * 2 ** ($attempt - 1) * (0.5 + mt_rand() / mt_getrandmax())), fn (Throwable $e) => $e instanceof ConnectionException
                    || ($e instanceof RequestException && ($e->response->status() === 429 || $e->response->serverError())), throw: false)
                ->post(self::ENDPOINT, $calls);
        } catch (Throwable $e) {
            Log::warning('Couldn’t send '.count($calls).' MCP calls to Databuddy, so they were dropped.', ['error' => $e->getMessage()]);

            return;
        }

        if ($response->status() === 413 && count($calls) > 1) {
            $half = (int) ceil(count($calls) / 2);
            $this->deliver(array_slice($calls, 0, $half));
            $this->deliver(array_slice($calls, $half));

            return;
        }
        if (! $response->successful()) {
            Log::warning("Databuddy didn’t accept the MCP calls (HTTP {$response->status()}). Check DATABUDDY_API_KEY.", ['body' => mb_substr($response->body(), 0, 500)]);
        }
    }
}
