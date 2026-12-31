<?php

namespace App\Support\Otel;

use App\Models\Machine;
use App\Models\OtelCollector;
use App\Models\OtelDestination;
use App\Models\OtelRequest;
use App\Support\DaemonFacts;
use Illuminate\Support\Collection;
use Symfony\Component\Yaml\Yaml;

/**
 * The collector a machine runs, as a Compose app like any other: apps on the
 * machine send it OTLP, and it sends everything to the workspace's
 * destinations, and to this panel a count of every request, query and call,
 * the metrics apps send themselves, and the traces of requests that failed,
 * were slow, and a few of the rest.
 *
 * The destinations' headers are in its settings, never in the files or in
 * the apps, so changing where traces go needs no redeploy of anything else.
 *
 * The tracer is a second container that watches the machine's containers
 * and app servers from the kernel (eBPF), for apps with no OpenTelemetry in
 * them. It needs
 * full access to the machine, so it's only there when it was asked for.
 */
final class CollectorConfig
{
    /** What the collector calls its counts of requests answered and calls made. */
    public const string REQUESTS = 'serveros.requests';

    public const string CALLS = 'serveros.calls';

    /** Programs that answer requests on the machine itself, outside Docker. PHP-FPM is on its own below: it often listens on a socket, not a port. */
    private const string PROGRAMS = '{*/node,*/bun,*/deno,*/python3*,*/ruby*,*/java,*/dotnet}';

    /** Where Node's debugger listens. The tracer talks to it as it attaches, which isn't a request to the app. */
    private const int NODE_DEBUGGER = 9229;

    /**
     * The deploy job for a machine's collector.
     *
     * @param  Collection<int, OtelDestination>  $destinations  the ones that cover it and aren't paused
     * @return array<string, mixed>
     */
    public static function job(OtelCollector $collector, Machine $machine, Collection $destinations): array
    {
        $env = [
            'DOCKER_BRIDGE' => DaemonFacts::dockerBridge($machine->facts ?? []),
            'MACHINE_NAME' => $machine->name,
            'MACHINE_ID' => (string) $machine->id,
            'WORKSPACE' => $collector->workspace->slug,
            'PANEL_ENDPOINT' => self::panelUrl(),
            'PANEL_TOKEN' => $collector->token,
        ];
        foreach ($destinations as $destination) {
            foreach (array_values($destination->headers ?? []) as $i => $value) {
                $env[self::variable($destination, $i)] = $value;
            }
        }
        $files = ['collector.yaml' => self::yaml(self::collector($destinations))];
        if ($collector->tracer) {
            $files['tracer.yaml'] = self::yaml(self::tracer());
        }
        $files['compose.yaml'] = self::compose($files, array_keys($env));

        return [
            'type' => 'deploy',
            'service' => Collectors::SERVICE,
            'repo' => '',
            'commit' => substr(hash('sha256', serialize([$files, $env])), 0, 40),
            'files' => (object) $files,
            'compose_file' => 'compose.yaml',
            'dockerfile' => null,
            'env' => (object) $env,
            'health' => null,
            'domains' => [],
            'port' => (int) config('otel.http_port'),
            'snapshot_before' => false,
            'snapshot_also' => [],
        ];
    }

    /** What an app on the machine sends to. */
    public static function address(Machine $machine): string
    {
        return 'http://'.DaemonFacts::dockerBridge($machine->facts ?? []).':'.(int) config('otel.http_port');
    }

    private static function panelUrl(): string
    {
        $url = config('otel.ingest_url');

        return rtrim(is_string($url) && $url !== '' ? $url : (string) config('app.url'), '/').'/api/otel';
    }

    private static function variable(OtelDestination $destination, int $header): string
    {
        return 'DESTINATION_'.$destination->id.'_HEADER_'.($header + 1);
    }

    /**
     * @param  array<string, string>  $files  the settings each container reads
     * @param  list<string>  $env
     */
    private static function compose(array $files, array $env): string
    {
        // Compose leaves a container running when only a file it mounts has changed, on the old settings. A label that changes with the file has it replaced.
        $label = fn (string $file) => ['serveros.settings' => substr(hash('sha256', $files[$file]), 0, 16)];
        $http = (int) config('otel.http_port');
        $grpc = (int) config('otel.grpc_port');
        $services = ['collector' => [
            'image' => (string) config('otel.collector_image'),
            'restart' => 'unless-stopped',
            'command' => ['--config=/etc/otelcol/config.yaml'],
            'environment' => array_combine($env, array_map(fn (string $name) => '${'.$name.'}', $env)),
            'ports' => ["127.0.0.1:{$http}:4318", '${DOCKER_BRIDGE}:'.$http.':4318', "127.0.0.1:{$grpc}:4317", '${DOCKER_BRIDGE}:'.$grpc.':4317'],
            'volumes' => ['./collector.yaml:/etc/otelcol/config.yaml:ro'],
            'labels' => $label('collector.yaml'),
            'mem_limit' => '256m',
        ]];
        if (isset($files['tracer.yaml'])) {
            $services['tracer'] = [
                'image' => (string) config('otel.tracer_image'),
                'restart' => 'unless-stopped',
                'depends_on' => ['collector'],
                'pid' => 'host',
                'privileged' => true,
                'environment' => [
                    'OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://collector:4318',
                    'OTEL_EXPORTER_OTLP_PROTOCOL' => 'http/protobuf',
                    'OTEL_EBPF_CONFIG_PATH' => '/tracer.yaml',
                ],
                // The Docker socket is only read, for the containers' names.
                'volumes' => ['./tracer.yaml:/tracer.yaml:ro', '/sys/kernel/tracing:/sys/kernel/tracing', '/sys/fs/cgroup:/sys/fs/cgroup', '/var/run/docker.sock:/var/run/docker.sock:ro'],
                'labels' => $label('tracer.yaml'),
                'mem_limit' => '512m',
            ];
        }

        return self::yaml(['services' => $services]);
    }

    /** @return array<string, mixed> */
    private static function tracer(): array
    {
        return [
            'discovery' => [
                // Every container, whoever deployed it, and the usual app servers outside Docker. Not Caddy or nginx there: the app behind them is what's asked, and counting both would count each request twice.
                'instrument' => [
                    ['container_name' => '*'],
                    ['exe_path' => '*/php-fpm*'],
                    ['exe_path' => self::PROGRAMS, 'open_ports' => '1-65535'],
                ],
                'exclude_instrument' => [
                    ['container_name' => 'serveros-'.Collectors::SERVICE.'*'],
                    // The proxies Coolify and Dokploy put in front of every app.
                    ['exe_path' => '*/traefik'],
                    ['container_name' => 'coolify-proxy'],
                ],
                // An app with OpenTelemetry in it sends its own, so it isn't counted twice.
                'exclude_otel_instrumented_services' => true,
            ],
            // Makes one name of /products/1 and /products/2.
            'routes' => ['unmatched' => 'heuristic'],
            // Passes the trace on in each request's headers, so a call to another app is part of the same trace.
            // PHP-FPM's requests come with Caddy's variables in any order, and the path can be past the 256 bytes it reads otherwise.
            'ebpf' => ['context_propagation' => 'headers', 'buffer_sizes' => ['tcp' => 8192]],
        ];
    }

    /**
     * @param  Collection<int, OtelDestination>  $destinations
     * @return array<string, mixed>
     */
    private static function collector(Collection $destinations): array
    {
        $queue = fn (int $seconds) => ['batch' => ['flush_timeout' => $seconds.'s', 'min_size' => 1000, 'max_size' => 2000, 'sizer' => 'items'], 'sizer' => 'items', 'queue_size' => 50000];
        $exporters = [
            'nop' => null,
            'otlp_http/panel' => [
                'endpoint' => '${env:PANEL_ENDPOINT}',
                'encoding' => 'json',
                'compression' => 'gzip',
                'headers' => ['authorization' => 'Bearer ${env:PANEL_TOKEN}'],
                'sending_queue' => $queue(5),
                'retry_on_failure' => ['max_elapsed_time' => '10m'],
            ],
        ];
        $to = ['traces' => [], 'metrics' => [], 'logs' => []];
        foreach ($destinations as $destination) {
            $name = 'otlp_http/'.self::exporter($destination);
            $headers = [];
            foreach (array_keys($destination->headers ?? []) as $i => $header) {
                $headers[$header] = '${env:'.self::variable($destination, $i).'}';
            }
            $exporters[$name] = [
                'endpoint' => str_replace('$', '$$', $destination->endpoint),
                'compression' => 'gzip',
                ...($headers === [] ? [] : ['headers' => $headers]),
                'sending_queue' => $queue(2),
                'retry_on_failure' => ['max_elapsed_time' => '30m'],
            ];
            foreach (OtelDestination::SIGNALS as $signal) {
                if ($destination->getAttribute($signal)) {
                    $to[$signal][] = $name;
                }
            }
        }

        $counts = fn (string $name, array $by) => [
            'namespace' => $name,
            'dimensions' => array_map(fn (string $attribute) => ['name' => $attribute], $by),
            'aggregation_temporality' => 'AGGREGATION_TEMPORALITY_DELTA',
            'metrics_flush_interval' => '60s',
            'aggregation_cardinality_limit' => 500,
            'histogram' => ['unit' => 'ms', 'explicit' => ['buckets' => array_map(fn (int $ms) => $ms.'ms', OtelRequest::LIMITS_MS)]],
        ];

        return [
            'receivers' => [
                'otlp' => ['protocols' => ['grpc' => ['endpoint' => '0.0.0.0:4317'], 'http' => ['endpoint' => '0.0.0.0:4318']]],
                'otlp/self' => ['protocols' => ['http' => ['endpoint' => '127.0.0.1:4319']]],
            ],
            'processors' => [
                'memory_limiter' => ['check_interval' => '1s', 'limit_mib' => 180, 'spike_limit_mib' => 40],
                'resource/machine' => ['attributes' => [
                    ['key' => 'host.name', 'value' => '${env:MACHINE_NAME}', 'action' => 'upsert'],
                    ['key' => 'serveros.machine.id', 'value' => '${env:MACHINE_ID}', 'action' => 'upsert'],
                    ['key' => 'service.namespace', 'value' => '${env:WORKSPACE}', 'action' => 'insert'],
                ]],
                // What the tracer finds is named after the app it was deployed as, not the program in it.
                'transform/names' => ['error_mode' => 'ignore', 'trace_statements' => [
                    ['context' => 'resource', 'conditions' => ['resource.attributes["telemetry.distro.name"] == "opentelemetry-ebpf-instrumentation" and resource.attributes["container.name"] != nil'], 'statements' => [
                        'set(resource.attributes["serveros.app"], resource.attributes["container.name"])',
                        'replace_pattern(resource.attributes["serveros.app"], "^/?serveros-", "")',
                        'replace_pattern(resource.attributes["serveros.app"], "-[0-9a-f]{12}(-b)?(-c[0-9]+)?$$", "")',
                        'replace_pattern(resource.attributes["serveros.app"], "-[0-9]+$$", "") where IsMatch(resource.attributes["container.name"], "-[a-zA-Z][^-]*-[0-9]{1,3}$$")',
                        'set(resource.attributes["service.name"], resource.attributes["serveros.app"])',
                    ]],
                ]],
                // An app sending its telemetry here is a call the tracer sees too, and nobody asked about.
                'filter/exports' => ['error_mode' => 'ignore', 'traces' => ['span' => [
                    'span.kind == SPAN_KIND_CLIENT and (span.attributes["server.port"] == '.(int) config('otel.http_port').' or span.attributes["server.port"] == '.(int) config('otel.grpc_port').')',
                    'span.kind == SPAN_KIND_SERVER and span.attributes["server.port"] == '.self::NODE_DEBUGGER,
                ]]],
                'filter/answered' => ['error_mode' => 'ignore', 'traces' => ['span' => [
                    'span.kind != SPAN_KIND_SERVER and span.kind != SPAN_KIND_CONSUMER',
                    'span.attributes["db.system.name"] != nil',
                ]]],
                'filter/called' => ['error_mode' => 'ignore', 'traces' => ['span' => ['span.kind != SPAN_KIND_CLIENT and span.kind != SPAN_KIND_PRODUCER']]],
                // The tracer sees each query from both ends. The app's end is the one that says who asked.
                'filter/databases' => ['error_mode' => 'ignore', 'traces' => ['span' => ['span.kind == SPAN_KIND_SERVER and span.attributes["db.system.name"] != nil']]],
                // The uptime is there from the start, so the panel hears from a collector that has had nothing to send yet.
                'filter/self' => ['error_mode' => 'ignore', 'metrics' => ['metric' => ['not IsMatch(metric.name, "^otelcol_(process_uptime|exporter_(sent|send_failed)_(spans|metric_points|log_records))")']]],
                // It counts calls on their own as well, which the panel has already from how long each took.
                'filter/counted' => ['error_mode' => 'ignore', 'metrics' => ['metric' => ['metric.name == "'.self::REQUESTS.'.calls" or metric.name == "'.self::CALLS.'.calls"']]],
                'cumulative_to_delta' => null,
                'tail_sampling' => [
                    'decision_wait' => '10s',
                    'num_traces' => 5000,
                    'policies' => [
                        ['name' => 'errors', 'type' => 'status_code', 'status_code' => ['status_codes' => ['ERROR']]],
                        ['name' => 'slow', 'type' => 'latency', 'latency' => ['threshold_ms' => (int) config('otel.slow_ms')]],
                        ['name' => 'some', 'type' => 'probabilistic', 'probabilistic' => ['sampling_percentage' => (int) config('otel.sample_percent')]],
                    ],
                ],
            ],
            'connectors' => [
                'forward/panel' => null,
                'forward/answered' => null,
                'forward/called' => null,
                'span_metrics/requests' => $counts(self::REQUESTS, ['http.response.status_code', 'http.status_code']),
                'span_metrics/calls' => $counts(self::CALLS, ['db.system.name', 'db.system', 'messaging.system', 'rpc.system', 'server.address', 'net.peer.name', 'http.host']),
            ],
            'exporters' => $exporters,
            'service' => [
                'telemetry' => [
                    'logs' => ['level' => 'warn'],
                    'metrics' => ['level' => 'basic', 'readers' => [['periodic' => ['interval' => 60000, 'exporter' => ['otlp' => ['protocol' => 'http/protobuf', 'endpoint' => 'http://127.0.0.1:4319']]]]]],
                ],
                'pipelines' => [
                    'traces' => ['receivers' => ['otlp'], 'processors' => ['memory_limiter', 'filter/exports', 'resource/machine', 'transform/names'], 'exporters' => [...$to['traces'], 'forward/panel', 'forward/answered', 'forward/called']],
                    'traces/panel' => ['receivers' => ['forward/panel'], 'processors' => ['filter/databases', 'tail_sampling'], 'exporters' => ['otlp_http/panel']],
                    'traces/answered' => ['receivers' => ['forward/answered'], 'processors' => ['filter/answered'], 'exporters' => ['span_metrics/requests']],
                    'traces/called' => ['receivers' => ['forward/called'], 'processors' => ['filter/called'], 'exporters' => ['span_metrics/calls']],
                    'metrics/panel' => ['receivers' => ['span_metrics/requests', 'span_metrics/calls'], 'processors' => ['filter/counted'], 'exporters' => ['otlp_http/panel']],
                    // The apps' own, with counters turned from where they've got to into what's new, which is what can be added up.
                    'metrics/own' => ['receivers' => ['otlp'], 'processors' => ['memory_limiter', 'resource/machine', 'cumulative_to_delta'], 'exporters' => ['otlp_http/panel']],
                    'metrics/self' => ['receivers' => ['otlp/self'], 'processors' => ['filter/self'], 'exporters' => ['otlp_http/panel']],
                    'metrics' => ['receivers' => ['otlp'], 'processors' => ['memory_limiter', 'resource/machine'], 'exporters' => $to['metrics'] ?: ['nop']],
                    'logs' => ['receivers' => ['otlp'], 'processors' => ['memory_limiter', 'resource/machine'], 'exporters' => $to['logs'] ?: ['nop']],
                ],
            ],
        ];
    }

    /** A destination's exporter in the collector, which its own counts name it by. */
    public static function exporter(OtelDestination $destination): string
    {
        return 'd'.$destination->id;
    }

    /** @param  array<string, mixed>  $value */
    private static function yaml(array $value): string
    {
        return Yaml::dump($value, 8, 2, Yaml::DUMP_NULL_AS_TILDE);
    }
}
