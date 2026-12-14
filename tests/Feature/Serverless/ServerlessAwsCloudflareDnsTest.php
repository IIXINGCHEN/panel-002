<?php

use App\Models\Integration;
use App\Models\Machine;
use App\Models\ServerlessApp;
use App\Models\ServerlessDomain;
use App\Models\Workspace;
use App\Support\Integrations\Cloudflare\CloudflareDns;
use App\Support\Serverless\Aws\CloudFrontConfig;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

beforeEach(function () {
    config()->set('serverless.enabled', true);
    Sleep::fake();
});

/** @return array{0: Workspace, 1: ServerlessApp} an app on AWS with a distribution, in a workspace with Cloudflare connected */
function awsDnsApp(): array
{
    $workspace = Workspace::factory()->create();
    $aws = Integration::query()->create([
        'workspace_id' => $workspace->id, 'provider' => 'aws', 'label' => 'AWS', 'fingerprint' => Str::random(32),
        'credentials' => ['access_key_id' => 'AKIADNSTEST000000001', 'secret_access_key' => 'dns-test-secret-key-00000000000000000000', 'region' => 'eu-west-2'],
        'meta' => ['account' => '123456789012', 'region' => 'eu-west-2'], 'status' => 'connected',
    ]);
    Integration::query()->create([
        'workspace_id' => $workspace->id, 'provider' => 'cloudflare', 'label' => 'Acme', 'credentials' => ['token' => 'cf-dns-token-1234567890abcdef'],
        'fingerprint' => Str::random(32), 'meta' => ['account_id' => 'acc1'], 'status' => 'connected',
    ]);
    $app = ServerlessApp::query()->create([
        'workspace_id' => $workspace->id, 'name' => 'Shop', 'slug' => 'shop', 'framework' => 'static', 'provider' => 'aws',
        'integration_id' => $aws->id, 'region' => 'eu-west-2', 'builder_machine_id' => Machine::factory()->for($workspace)->create()->id,
        'repo' => 'https://github.com/acme/shop', 'branch' => 'main', 'spa' => false,
        'resources' => ['bucket' => 'serveros-shop-abc123', 'region' => 'eu-west-2', 'distribution_id' => 'EDIST1', 'distribution_domain' => 'd111.cloudfront.net'],
        'created_by' => $workspace->owner_id,
    ]);

    return [$workspace, $app];
}

/**
 * ACM, which asks for a validation record per name, and Cloudflare with example.com and the
 * records already in it (by name); records ServerOS makes are added to them.
 *
 * @param  array<string, list<array<string, mixed>>>  $records
 */
function fakeAwsAndCloudflare(array $records = [], string $host = 'shop.example.com'): void
{
    $made = 0;
    Http::fake(function (HttpRequest $r) use (&$records, &$made, $host) {
        $url = $r->url();
        if (str_starts_with($url, 'https://acm.us-east-1.amazonaws.com/')) {
            return match ($r->header('X-Amz-Target')[0]) {
                'CertificateManager.RequestCertificate' => Http::response(['CertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/c1']),
                'CertificateManager.DescribeCertificate' => Http::response(['Certificate' => ['Status' => 'PENDING_VALIDATION', 'DomainValidationOptions' => [[
                    'DomainName' => $host,
                    'ResourceRecord' => ['Name' => '_abc.'.$host.'.', 'Type' => 'CNAME', 'Value' => '_def.acm-validations.aws.'],
                ]]]]),
                default => Http::response([]),
            };
        }
        if (str_contains($url, '/EDIST1/config')) {
            return $r->method() === 'GET'
                ? Http::response(CloudFrontConfig::staticSite('ref', 'ServerOS: Shop', 'serveros-shop-abc123', 'eu-west-2', '/releases/1/site', 'EOAC1', false, false), 200, ['ETag' => 'ETAG-A', 'Content-Type' => 'text/xml'])
                : Http::response('<Distribution/>', 200, ['Content-Type' => 'text/xml']);
        }
        if (! str_starts_with($url, 'https://api.cloudflare.com/client/v4/')) {
            return Http::response('unexpected', 500);
        }
        $path = (string) parse_url(substr($url, strlen('https://api.cloudflare.com/client/v4/')), PHP_URL_PATH);
        if ($path === 'zones') {
            return Http::response(['success' => true, 'result' => [['id' => 'zone-1', 'name' => 'example.com', 'status' => 'active']], 'result_info' => ['total_pages' => 1]]);
        }
        if ($path === 'zones/zone-1/dns_records' && $r->method() === 'GET') {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

            return Http::response(['success' => true, 'result' => $records[$query['name_exact'] ?? $query['name.exact'] ?? ''] ?? [], 'result_info' => ['total_pages' => 1]]);
        }
        if ($path === 'zones/zone-1/dns_records' && $r->method() === 'POST') {
            $id = 'rec-'.(++$made);
            $records[$r['name']][] = ['id' => $id, 'type' => $r['type'], 'name' => $r['name'], 'content' => $r['content']];

            return Http::response(['success' => true, 'result' => ['id' => $id]]);
        }
        if (str_starts_with($path, 'zones/zone-1/dns_records/')) {
            return Http::response(['success' => true, 'result' => ['id' => basename($path)]]);
        }

        return Http::response(['success' => false], 404);
    });
}

/** @return list<HttpRequest> the requests that changed records at Cloudflare */
function dnsWrites(): array
{
    return collect(Http::recorded())->map(fn (array $pair) => $pair[0])
        ->filter(fn (HttpRequest $r) => str_contains($r->url(), '/dns_records') && $r->method() !== 'GET')
        ->values()->all();
}

test('a domain on AWS in a connected Cloudflare zone gets its validation and traffic records put in, DNS only', function () {
    [$workspace, $app] = awsDnsApp();
    fakeAwsAndCloudflare();

    $this->actingAs($workspace->owner)->post($workspace->url().'/serverless/'.$app->id.'/domains', ['hostname' => 'shop.example.com'])->assertSessionHasNoErrors();

    $posts = collect(dnsWrites())->filter(fn (HttpRequest $r) => $r->method() === 'POST');
    expect($posts->map(fn (HttpRequest $r) => [$r['type'], $r['name'], $r['content'], $r['proxied'], $r['comment']])->values()->all())->toBe([
        ['CNAME', '_abc.shop.example.com', '_def.acm-validations.aws', false, CloudflareDns::COMMENT],
        ['CNAME', 'shop.example.com', 'd111.cloudfront.net', false, CloudflareDns::COMMENT],
    ]);
    expect(collect(ServerlessDomain::query()->sole()->dns)->map(fn (array $e) => [$e['name'], $e['status'], $e['created']])->all())->toBe([
        ['_abc.shop.example.com', 'set', true],
        ['shop.example.com', 'set', true],
    ]);

    // Checking again doesn't touch them.
    $this->actingAs($workspace->owner)->post($workspace->url().'/serverless/'.$app->id.'/domains/'.ServerlessDomain::query()->sole()->id.'/check');
    expect(dnsWrites())->toHaveCount(2);
});

test('a record already there is kept, and one pointing elsewhere is left alone and said so', function () {
    [$workspace, $app] = awsDnsApp();
    fakeAwsAndCloudflare([
        '_abc.shop.example.com' => [['id' => 'theirs-1', 'type' => 'CNAME', 'name' => '_abc.shop.example.com', 'content' => '_def.acm-validations.aws']],
        'shop.example.com' => [['id' => 'theirs-2', 'type' => 'A', 'name' => 'shop.example.com', 'content' => '203.0.113.9']],
    ]);

    $this->actingAs($workspace->owner)->post($workspace->url().'/serverless/'.$app->id.'/domains', ['hostname' => 'shop.example.com'])->assertSessionHasNoErrors();

    expect(dnsWrites())->toBe([]);
    $dns = ServerlessDomain::query()->sole()->dns;
    expect([$dns[0]['status'], $dns[0]['created'], $dns[0]['recordId']])->toBe(['set', false, 'theirs-1'])
        ->and($dns[1]['status'])->toBe('clash')
        ->and($dns[1]['error'])->toContain('a record for shop.example.com (A)');
});

test('removing the domain deletes only the records ServerOS made', function () {
    [$workspace, $app] = awsDnsApp();
    fakeAwsAndCloudflare([
        '_abc.shop.example.com' => [['id' => 'theirs-1', 'type' => 'CNAME', 'name' => '_abc.shop.example.com', 'content' => '_def.acm-validations.aws']],
    ]);
    $this->actingAs($workspace->owner)->post($workspace->url().'/serverless/'.$app->id.'/domains', ['hostname' => 'shop.example.com']);
    $domain = ServerlessDomain::query()->sole();
    $made = collect($domain->dns)->firstWhere('name', 'shop.example.com')['recordId'];

    $this->actingAs($workspace->owner)->delete($workspace->url().'/serverless/'.$app->id.'/domains/'.$domain->id)->assertSessionHasNoErrors();

    $deletes = collect(dnsWrites())->filter(fn (HttpRequest $r) => $r->method() === 'DELETE')->map(fn (HttpRequest $r) => basename($r->url()))->values()->all();
    expect($deletes)->toBe([$made])
        ->and(ServerlessDomain::query()->count())->toBe(0);
});

test('a name in no connected zone is left for the person to point', function () {
    [$workspace, $app] = awsDnsApp();
    fakeAwsAndCloudflare(host: 'shop.other.org');

    $this->actingAs($workspace->owner)->post($workspace->url().'/serverless/'.$app->id.'/domains', ['hostname' => 'shop.other.org'])->assertSessionHasNoErrors();

    expect(dnsWrites())->toBe([])
        ->and(ServerlessDomain::query()->sole()->dns)->toBeNull()
        ->and(ServerlessDomain::query()->sole()->records)->toHaveCount(2);
});
