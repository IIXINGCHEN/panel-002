<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OtelCollector;
use App\Support\Otel\TraceIngest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Where the collectors on machines send what the Traces page shows: OTLP as JSON, signed in with the collector's own token. */
final class OtelIngestController extends Controller
{
    private const int MOST_BYTES = 8_000_000;

    public function __invoke(Request $request, string $signal): JsonResponse
    {
        $collector = OtelCollector::forToken($request->bearerToken());
        if ($collector === null) {
            return response()->json(['message' => 'This collector isn’t connected any more.'], 401);
        }
        $body = (string) $request->getContent();
        if (strtolower((string) $request->header('Content-Encoding')) === 'gzip') {
            $body = strlen($body) > self::MOST_BYTES ? false : @gzdecode($body, self::MOST_BYTES);
        }
        $payload = is_string($body) && strlen($body) <= self::MOST_BYTES ? json_decode($body, true, 64) : null;
        if (! is_array($payload)) {
            return response()->json(['message' => 'Send OTLP as JSON.'], 400);
        }

        $seen = ['seen_at' => now()];
        if ($signal === 'traces') {
            TraceIngest::traces($collector, $payload);
            $seen['trace_at'] = now();
        } else {
            TraceIngest::metrics($collector, $payload);
        }
        if ($collector->seen_at === null || $collector->seen_at->lt(now()->subSeconds(20)) || ($signal === 'traces' && $collector->trace_at?->gt(now()->subSeconds(20)) !== true)) {
            $collector->forceFill($seen)->save();
        }

        return response()->json((object) []);
    }
}
