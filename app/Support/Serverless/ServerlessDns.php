<?php

namespace App\Support\Serverless;

use App\Models\Integration;
use App\Models\ServerlessDomain;
use App\Support\Integrations\Cloudflare\CloudflareClient;
use App\Support\Integrations\Cloudflare\CloudflareDns;
use App\Support\Integrations\Cloudflare\CloudflareProvider;
use App\Support\Integrations\IntegrationFailed;

/**
 * The DNS records an AWS app's custom domain needs (ACM's validation record,
 * and the name pointed at CloudFront), put in for the person when the name is
 * in a zone of a connected Cloudflare account. The same rules as the rest of
 * ServerOS's Cloudflare DNS: a record already there with the right value is
 * left as it is, one pointing elsewhere is left alone and said so, and only
 * records ServerOS made are ever changed or deleted. They're DNS only (not
 * proxied): ACM can't validate through the proxy, and CloudFront is the CDN.
 *
 * @phpstan-type Entry array{type: string, name: string, content: string, zone: string, zoneId: string, integration: int, recordId: string|null, created: bool, status: string, error: string|null}
 */
final class ServerlessDns
{
    public const string SET = 'set';

    public const string CLASH = 'clash';

    public const string FAILED = 'failed';

    private const array KINDS = ['A', 'AAAA', 'CNAME'];

    public function __construct(private readonly CloudflareDns $dns, private readonly CloudflareProvider $provider) {}

    /** Puts the domain's records in its Cloudflare zone, and takes out ones ServerOS made that it no longer needs. */
    public function sync(ServerlessDomain $domain, int $workspaceId): void
    {
        $before = collect($domain->dns ?? [])->keyBy(fn (array $entry) => self::key($entry['type'], $entry['name']));
        $after = [];
        foreach ($domain->records ?? [] as $record) {
            $key = self::key($record['type'], $record['name']);
            $previous = $before->get($key);
            if ($previous !== null && $previous['status'] === self::SET && self::same($previous['content'], $record['value'])) {
                $after[$key] = $previous;

                continue;
            }
            $match = $this->dns->zoneFor($workspaceId, $record['name']);
            if ($match !== null) {
                $after[$key] = $this->put($match['integration'], $match['zone']['id'], $match['zone']['name'], $record, $previous);
            }
        }
        foreach ($before->diffKeys($after) as $gone) {
            $this->delete($gone);
        }

        $entries = array_values($after);
        if ($entries !== ($domain->dns ?? [])) {
            $domain->forceFill(['dns' => $entries === [] ? null : $entries])->save();
        }
    }

    /** Takes out the records ServerOS made for a domain that's going. Ones it found there stay. */
    public function forget(ServerlessDomain $domain): void
    {
        foreach ($domain->dns ?? [] as $entry) {
            $this->delete($entry);
        }
        if ($domain->exists && $domain->dns !== null) {
            $domain->forceFill(['dns' => null])->save();
        }
    }

    /**
     * @param  array{type: string, name: string, value: string, purpose: string}  $record
     * @param  Entry|null  $previous
     * @return Entry
     */
    private function put(Integration $integration, string $zoneId, string $zoneName, array $record, ?array $previous): array
    {
        $entry = [
            'type' => $record['type'], 'name' => strtolower($record['name']), 'content' => $record['value'],
            'zone' => $zoneName, 'zoneId' => $zoneId, 'integration' => $integration->id,
            'recordId' => null, 'created' => false, 'status' => self::SET, 'error' => null,
        ];
        try {
            $client = $this->provider->client($integration);
            $there = array_values(array_filter(
                $client->all('zones/'.rawurlencode($zoneId).'/dns_records', ['name.exact' => $entry['name']]),
                fn (array $r) => in_array($r['type'] ?? null, self::KINDS, true) && strtolower((string) ($r['name'] ?? '')) === $entry['name'],
            ));

            foreach ($there as $existing) {
                if ($existing['type'] === $entry['type'] && self::same((string) ($existing['content'] ?? ''), $entry['content'])) {
                    return [...$entry, 'recordId' => (string) $existing['id'], 'created' => ($previous['recordId'] ?? null) === $existing['id'] && ($previous['created'] ?? false)];
                }
            }
            // One ServerOS made before, for a value that's changed since: it's ours to change.
            $ours = $previous !== null && $previous['created'] && $previous['recordId'] !== null
                ? collect($there)->firstWhere('id', $previous['recordId'])
                : null;
            if (is_array($ours) && $ours['type'] === $entry['type']) {
                $client->patch(self::path($zoneId, $previous['recordId']), ['content' => $entry['content'], 'proxied' => false]);

                return [...$entry, 'recordId' => $previous['recordId'], 'created' => true];
            }
            if ($there !== []) {
                return [...$entry, 'status' => self::CLASH, 'error' => __('Cloudflare already has a record for :name (:type) that points somewhere else. ServerOS left it: change it to this value, or delete it, then check again.', ['type' => (string) $there[0]['type'], 'name' => $entry['name']])];
            }

            $made = $client->post('zones/'.rawurlencode($zoneId).'/dns_records', [
                'type' => $entry['type'],
                'name' => $entry['name'],
                'content' => $entry['content'],
                'ttl' => 1,
                'proxied' => false,
                'comment' => CloudflareDns::COMMENT,
            ])['result']['id'] ?? null;

            return [...$entry, 'recordId' => is_string($made) ? $made : null, 'created' => true];
        } catch (IntegrationFailed $e) {
            return [...$entry, 'status' => self::FAILED, 'error' => $e->getMessage()];
        }
    }

    /** @param  Entry  $entry */
    private function delete(array $entry): void
    {
        if (! $entry['created'] || $entry['recordId'] === null) {
            return;
        }
        $integration = Integration::query()->find($entry['integration']);
        if ($integration === null) {
            return;
        }
        try {
            $this->client($integration)->delete(self::path($entry['zoneId'], $entry['recordId']));
        } catch (IntegrationFailed) {
            // Gone already, or the token can't any more: either way there's nothing left to do here.
        }
    }

    private function client(Integration $integration): CloudflareClient
    {
        return $this->provider->client($integration);
    }

    private static function path(string $zoneId, string $recordId): string
    {
        return 'zones/'.rawurlencode($zoneId).'/dns_records/'.rawurlencode($recordId);
    }

    private static function key(string $type, string $name): string
    {
        return strtoupper($type).' '.strtolower(rtrim($name, '.'));
    }

    /** Record values compare without case or a trailing dot, as DNS does. */
    private static function same(string $a, string $b): bool
    {
        return strtolower(rtrim($a, '.')) === strtolower(rtrim($b, '.'));
    }
}
