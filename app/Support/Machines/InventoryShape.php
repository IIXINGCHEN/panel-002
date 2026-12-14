<?php

namespace App\Support\Machines;

/**
 * An inventory report as the daemon's protocol says it is, whatever the
 * machine sent. A machine is its owner's, so its report is theirs to
 * write: text where a list belongs, or a list where text does, must never
 * reach the code that reads inventories, least of all the jobs that go
 * through every workspace's machines in one run.
 */
final class InventoryShape
{
    private const int MAX_SERVICES = 5000;

    private const int MAX_ROWS = 5000;

    private const int MAX_DETAILS = 200;

    private const array SERVICE_LISTS = ['config_paths', 'capabilities'];

    private const array SERVICE_TEXT = ['key', 'name', 'kind', 'manager', 'status', 'version', 'working_dir', 'user', 'exec', 'data_dir', 'origin'];

    private const array VERDICTS = ['allow', 'limit', 'deny', 'reject'];

    private const array EXPOSURES = ['open', 'restricted', 'blocked', 'docker', 'unknown'];

    /**
     * @param  array<array-key, mixed>  $payload
     * @return array<string, mixed>|null null when it isn't an inventory at all
     */
    public static function clean(array $payload): ?array
    {
        if (! is_array($payload['services'] ?? null) || ! is_array($payload['listeners'] ?? null)) {
            return null;
        }

        $services = [];
        foreach (array_slice($payload['services'], 0, self::MAX_SERVICES) as $service) {
            if (is_array($service) && ($service = self::service($service)) !== null) {
                $services[] = $service;
            }
        }

        $clean = [];
        foreach (['scanned_at', 'duration_ms'] as $number) {
            if (is_numeric($payload[$number] ?? null)) {
                $clean[$number] = max(0, (int) $payload[$number]);
            }
        }
        $clean += [
            'complete' => ($payload['complete'] ?? false) === true,
            'services' => $services,
            'listeners' => self::rows($payload['listeners'], ['port', 'pid']),
        ];
        foreach (['certificates' => ['not_after'], 'scheduled' => [], 'unknown' => ['port', 'pid']] as $field => $numbers) {
            if (array_key_exists($field, $payload)) {
                $clean[$field] = self::rows($payload[$field], $numbers, $field === 'certificates' ? ['names'] : []);
            }
        }
        if (array_key_exists('warnings', $payload)) {
            $clean['warnings'] = self::texts($payload['warnings']);
        }
        if (($firewall = self::firewall($payload['firewall'] ?? null)) !== null) {
            $clean['firewall'] = $firewall;
        }

        return $clean;
    }

    /**
     * What the firewall lets in, as the protocol says it is. It comes in
     * every scan and in the result of a change to a rule.
     *
     * @return array<string, mixed>|null null when it isn't a firewall report
     */
    public static function firewall(mixed $report): ?array
    {
        if (! is_array($report) || ! is_string($report['backend'] ?? null)) {
            return null;
        }

        $rules = [];
        foreach (is_array($report['rules'] ?? null) ? array_slice($report['rules'], 0, self::MAX_ROWS) : [] as $rule) {
            if (! is_array($rule) || ! in_array($rule['verdict'] ?? null, self::VERDICTS, true)) {
                continue;
            }
            $rules[] = [
                'verdict' => $rule['verdict'],
                'ports' => self::ranges($rule['ports'] ?? null),
                'proto' => self::text($rule['proto'] ?? null),
                'source' => self::text($rule['source'] ?? null),
                'ipv6' => ($rule['ipv6'] ?? false) === true,
                'managed' => ($rule['managed'] ?? false) === true,
                'opaque' => ($rule['opaque'] ?? false) === true,
                'text' => self::text($rule['text'] ?? null) ?? '',
            ];
        }

        $ports = [];
        foreach (is_array($report['ports'] ?? null) ? array_slice($report['ports'], 0, self::MAX_ROWS) : [] as $port) {
            if (! is_array($port) || ! is_numeric($port['port'] ?? null) || ! is_string($port['proto'] ?? null)) {
                continue;
            }
            $ports[] = [
                'port' => (int) $port['port'],
                'proto' => $port['proto'],
                'exposure' => in_array($port['exposure'] ?? null, self::EXPOSURES, true) ? $port['exposure'] : 'unknown',
                'because' => self::text($port['because'] ?? null),
            ];
        }

        return [
            'backend' => $report['backend'],
            'installed' => ($report['installed'] ?? false) === true,
            'active' => ($report['active'] ?? false) === true,
            'default_incoming' => in_array($report['default_incoming'] ?? null, self::VERDICTS, true) ? $report['default_incoming'] : null,
            'rules' => $rules,
            'ports' => $ports,
            'unreadable' => is_numeric($report['unreadable'] ?? null) ? max(0, (int) $report['unreadable']) : 0,
            'notes' => self::texts($report['notes'] ?? null),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $service
     * @return array<string, mixed>|null
     */
    private static function service(array $service): ?array
    {
        if (! is_string($service['key'] ?? null) || $service['key'] === '' || ! is_string($service['name'] ?? null)) {
            return null;
        }

        $clean = [];
        foreach ($service as $field => $value) {
            $field = (string) $field;
            $clean[$field] = match (true) {
                in_array($field, self::SERVICE_TEXT, true) => is_string($value) ? $value : null,
                $field === 'ports' => self::numbers($value),
                in_array($field, self::SERVICE_LISTS, true) => self::texts($value),
                $field === 'details' => self::details($value),
                $field === 'confidence' => is_numeric($value) ? (int) $value : 0,
                is_array($value) => self::texts($value),
                is_scalar($value) => $value,
                default => null,
            };
        }
        $clean['ports'] ??= [];
        $clean['details'] ??= [];

        return $clean;
    }

    /**
     * Text by name, as the protocol has it. A number or a yes/no becomes
     * text; anything else isn't a detail.
     *
     * @return array<string, string>
     */
    private static function details(mixed $details): array
    {
        $clean = [];
        foreach (is_array($details) ? array_slice($details, 0, self::MAX_DETAILS, true) : [] as $name => $value) {
            if (is_string($value)) {
                $clean[(string) $name] = $value;
            } elseif (is_int($value) || is_float($value)) {
                $clean[(string) $name] = (string) $value;
            } elseif (is_bool($value)) {
                $clean[(string) $name] = $value ? 'true' : 'false';
            }
        }

        return $clean;
    }

    /**
     * Rows of plain fields: text, numbers, yes/no or nothing, and a list of
     * text only where the protocol has one.
     *
     * @param  list<string>  $numbers  fields that are whole numbers
     * @param  list<string>  $lists  fields that are lists of text
     * @return list<array<string, mixed>>
     */
    private static function rows(mixed $rows, array $numbers, array $lists = []): array
    {
        $clean = [];
        foreach (is_array($rows) ? array_slice($rows, 0, self::MAX_ROWS) : [] as $row) {
            if (! is_array($row)) {
                continue;
            }
            $kept = [];
            foreach ($row as $field => $value) {
                $field = (string) $field;
                $kept[$field] = match (true) {
                    in_array($field, $numbers, true) => is_numeric($value) ? (int) $value : null,
                    in_array($field, $lists, true) => self::texts($value),
                    is_scalar($value) => $value,
                    default => null,
                };
            }
            $clean[] = $kept;
        }

        return $clean;
    }

    /**
     * Port ranges; one with no end is the one port.
     *
     * @return list<array{start: int, end: int}>
     */
    private static function ranges(mixed $ranges): array
    {
        $clean = [];
        foreach (is_array($ranges) ? array_slice($ranges, 0, self::MAX_ROWS) : [] as $range) {
            if (is_array($range) && is_numeric($range['start'] ?? null)) {
                $start = (int) $range['start'];
                $clean[] = ['start' => $start, 'end' => is_numeric($range['end'] ?? null) ? (int) $range['end'] : $start];
            }
        }

        return $clean;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /** @return list<string> */
    private static function texts(mixed $values): array
    {
        return array_values(array_filter(is_array($values) ? $values : [], 'is_string'));
    }

    /** @return list<int> */
    private static function numbers(mixed $values): array
    {
        return array_values(array_map('intval', array_filter(is_array($values) ? $values : [], 'is_numeric')));
    }
}
