<?php

/*
|--------------------------------------------------------------------------
| OpenTelemetry
|--------------------------------------------------------------------------
| Monitoring › Telemetry: where a workspace sends its traces, metrics and
| logs, and the collector ServerOS runs on a machine to take in its apps'
| traces. This isn't the install's own daily ping, which is
| SERVEROS_TELEMETRY (docs/self-hosting.md, "What your install sends").
*/

return [
    // The collector and the tracer a machine runs. Pinned, so a machine never changes version by itself.
    'collector_image' => env('OTEL_COLLECTOR_IMAGE', 'otel/opentelemetry-collector-contrib:0.167.0'),
    'tracer_image' => env('OTEL_TRACER_IMAGE', 'otel/ebpf-instrument:v1.0.1'),

    // Where apps on the machine send to, on Docker's own address. Not 4318 and 4317: a collector of your own may have those.
    'http_port' => (int) env('OTEL_COLLECTOR_HTTP_PORT', 14318),
    'grpc_port' => (int) env('OTEL_COLLECTOR_GRPC_PORT', 14317),

    // Where collectors send what the Traces page shows. Null is this panel's own address.
    'ingest_url' => env('OTEL_INGEST_URL'),

    // What the Traces page keeps: every error and slow request, and this share of the rest.
    'slow_ms' => (int) env('OTEL_SLOW_MS', 1000),
    'sample_percent' => (int) env('OTEL_SAMPLE_PERCENT', 5),
    'keep_days' => (int) env('OTEL_KEEP_DAYS', 7),
    'traces_per_day' => (int) env('OTEL_TRACES_PER_DAY', 20000),

    // The counts behind the charts: every request, query and call by the five minutes (by the hour once they're a week old), for this long.
    'count_days' => (int) env('OTEL_COUNT_DAYS', 30),

    // The apps' own metrics, by the minute (by five once they're two days old): how long they're kept, and how many series (a metric with one set of labels) a workspace may send.
    'metric_days' => (int) env('OTEL_METRIC_DAYS', 14),
    'metric_series' => (int) env('OTEL_METRIC_SERIES', 500),

    'destinations' => 10,
];
