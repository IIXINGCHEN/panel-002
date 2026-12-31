<?php

namespace App\Support\Otel;

use App\Models\LogEntry;
use App\Models\OtelTrace;
use App\Models\Workspace;
use Illuminate\Support\Collection;

/** The trace each log line was written in, when the app says so in the line and we have it. */
final class LogTraces
{
    /**
     * @param  Collection<int, LogEntry>  $lines
     * @return array<int, string> trace ids by line
     */
    public static function of(Workspace $workspace, Collection $lines): array
    {
        $said = [];
        foreach ($lines as $line) {
            $trace = LogBatches::trace($line->message)['traceId'] ?? null;
            if ($trace !== null) {
                $said[$line->id] = $trace;
            }
        }
        if ($said === []) {
            return [];
        }
        $kept = OtelTrace::query()->where('workspace_id', $workspace->id)->whereIn('trace_id', array_values(array_unique($said)))->pluck('trace_id')->all();

        return array_filter($said, fn (string $trace) => in_array($trace, $kept, true));
    }
}
