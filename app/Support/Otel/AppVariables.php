<?php

namespace App\Support\Otel;

use App\Models\Machine;
use App\Models\OtelCollector;
use App\Support\Deploys\AppDeploys;

/**
 * What an app's OpenTelemetry reads to find the machine's collector, added
 * to a deploy as it's sent. They're never saved with the app's settings, so
 * an app deployed after the collector is turned off goes without them, and
 * an app that sets its own address keeps every one of its own.
 */
final class AppVariables
{
    /**
     * @param  array<string, mixed>  $job  a deploy's spec
     * @return array<string, string>
     */
    public static function for(Machine $machine, array $job): array
    {
        $app = $job['service'] ?? null;
        if (! is_string($app) || $app === Collectors::SERVICE || ! AppDeploys::isApp($job)) {
            return [];
        }
        $env = (array) ($job['env'] ?? []);
        foreach (array_keys($env) as $name) {
            if (str_starts_with((string) $name, 'OTEL_EXPORTER_OTLP_') || $name === 'OTEL_SDK_DISABLED') {
                return [];
            }
        }
        // Before its first deploy is done there's nothing listening yet.
        $collector = OtelCollector::query()->with('job')->where('machine_id', $machine->id)->first();
        if ($collector === null || ($collector->seen_at === null && $collector->job?->state !== 'succeeded')) {
            return [];
        }
        $commit = is_string($job['commit'] ?? null) ? $job['commit'] : '';
        $about = array_filter([
            'serveros.app' => $app,
            'service.version' => $commit,
            'deployment.environment.name' => $machine->environment->value,
        ], fn (string $value) => $value !== '');
        $own = $env['OTEL_RESOURCE_ATTRIBUTES'] ?? null;

        return array_diff_key([
            'OTEL_EXPORTER_OTLP_ENDPOINT' => CollectorConfig::address($machine),
            'OTEL_EXPORTER_OTLP_PROTOCOL' => 'http/protobuf',
            'OTEL_SERVICE_NAME' => $app,
            'OTEL_RESOURCE_ATTRIBUTES' => implode(',', array_map(fn (string $key, string $value) => $key.'='.rawurlencode($value), array_keys($about), $about)).(is_string($own) && $own !== '' ? ','.$own : ''),
        ], array_diff_key($env, ['OTEL_RESOURCE_ATTRIBUTES' => true]));
    }
}
