<?php

use App\Actions\Machines\MoveMachines;
use App\Enums\Feature;
use App\Enums\Limit;
use App\Enums\Plan;
use App\Mcp\McpServer;
use App\Models\AppLoadBalancer;
use App\Models\AppRemote;
use App\Models\DaemonJob;
use App\Models\Integration;
use App\Models\IntegrationServer;
use App\Models\Machine;
use App\Models\Project;
use App\Models\ProjectMachine;
use App\Models\ProjectNode;
use App\Models\User;
use App\Models\Workspace;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\AppNodes;
use App\Support\Deploys\AppScaling;
use App\Support\Deploys\LoadBalancing\AppLoadBalancing;
use App\Support\Deploys\LoadBalancing\CloudflareLoadBalancerDriver;
use App\Support\Deploys\LoadBalancing\LoadBalancerDriver;
use App\Support\Deploys\LoadBalancing\LoadBalancerSyncResult;
use App\Support\Entitlements\Entitlements;
use App\Support\Extensions\Extensions;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\FakeAws;
use Tests\Support\FakeCloudflare;
use Tests\Support\FakeDigitalOcean;
use Tests\Support\FakeHetzner;
use Tests\Support\FakeVultr;

/** @return array{workspace: Workspace, web: Machine, b: Machine, edge: Machine, project: Project, url: string, lbUrl: string, syncUrl: string} */
function lbSetup(bool $fakeGateway = true): array
{
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.scaling_since', '0.1.1-pre.54');
    config()->set('daemon.multi_server_since', '0.1.1-pre.55');
    config()->set('daemon.multi_entry_since', '0.1.1-pre.56');
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    if ($fakeGateway) {
        Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    }

    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $mk = function (string $name, string $ip) use ($workspace): Machine {
        $m = Machine::factory()->for($workspace)->create(['name' => $name, 'ip_address' => $ip]);
        $m->forceFill([
            'uid' => (string) Str::uuid(),
            'last_seen_at' => now(),
            'daemon_version' => '0.1.1-pre.56',
            'proxy' => 'caddy',
            'facts' => ['cpu_cores' => 4, 'memory_bytes' => 8 * 1024 ** 3],
            'memory_used_mb' => 1000,
        ])->save();

        return $m;
    };
    $web = $mk('web-1', '203.0.113.10');
    $b = $mk('worker-b', '203.0.113.11');
    $edge = $mk('edge-1', '203.0.113.20');

    $live = DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $web->id,
        'user_id' => $workspace->owner_id,
        'kind' => 'deploy',
        'service' => 'shop',
        'state' => 'succeeded',
        'log' => [],
        'result' => ['replicas' => 2, 'port' => 21000, 'commit' => str_repeat('a', 40)],
        'finished_at' => now()->subHour(),
        'command' => ['job' => [
            'type' => 'deploy',
            'service' => 'shop',
            'repo' => 'https://github.com/acme/shop',
            'commit' => str_repeat('a', 40),
            'port' => 3000,
            'domains' => ['shop.example.com'],
            'health' => ['path' => '/up', 'expected_status' => 200],
        ]],
    ]);
    $live->forceFill(['created_at' => now()->subHour()])->save();

    $project = new Project(['name' => 'Shop']);
    $project->forceFill(['workspace_id' => $workspace->id])->save();
    (new ProjectNode(['machine_id' => $web->id, 'name' => 'shop', 'kind' => 'app']))
        ->forceFill(['project_id' => $project->id])->save();
    foreach ([[$web, 2], [$b, 3], [$edge, 4]] as [$m, $host]) {
        (new ProjectMachine)->forceFill([
            'project_id' => $project->id,
            'machine_id' => $m->id,
            'host' => $host,
            'listen_port' => ProjectMachine::FIRST_PORT + $host,
            'public_key' => base64_encode(str_pad((string) $host, 32, 'k')),
            'state' => 'up',
        ])->save();
    }

    AppRemote::query()->create([
        'machine_id' => $web->id,
        'service' => 'shop',
        'node_machine_id' => $b->id,
        'release_id' => $live->id,
        'replicas' => 2,
        'target' => 2,
        'ports' => [21001, 21002],
        'state' => 'serving',
    ]);

    $url = $workspace->url("/machines/{$web->id}/apps/shop/scaling");

    return [
        'workspace' => $workspace,
        'web' => $web,
        'b' => $b,
        'edge' => $edge,
        'project' => $project,
        'url' => $url,
        'lbUrl' => $url.'/load-balancer',
        'syncUrl' => $url.'/load-balancer/sync',
    ];
}

function lbIntegration(Workspace $workspace, string $provider, array $credentials, array $meta = []): Integration
{
    return Integration::query()->create([
        'workspace_id' => $workspace->id,
        'provider' => $provider,
        'label' => ucfirst($provider).' Prod',
        'credentials' => $credentials,
        'fingerprint' => Integration::fingerprintOf($provider, $credentials),
        'meta' => $meta,
        'status' => Integration::CONNECTED,
        'last_checked_at' => now(),
        'created_by' => $workspace->owner_id,
    ]);
}

test('Cloudflare load balancing creates monitor, weighted pool, and zone load balancer, and cleans up on removal', function () {
    $env = lbSetup(fakeGateway: false);
    $cf = new FakeCloudflare;
    $zoneId = $cf->zone('example.com');
    Http::preventStrayRequests();
    Http::fake([
        'api.cloudflare.com/*' => fn (HttpRequest $r) => $cf->handle($r),
        '127.0.0.1:8090/*' => Http::response(['queued' => true], 202),
    ]);
    $integration = lbIntegration($env['workspace'], 'cloudflare', ['token' => FakeCloudflare::TOKEN], ['zones' => 1]);

    $res = $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], [
        'driver' => 'cloudflare',
        'steering' => 'dynamic_latency',
        'session_affinity' => 'cookie',
        'tls_mode' => 'dns01',
    ]);

    $res->assertOk()
        ->assertJsonPath('loadBalancer.setting.driver', 'cloudflare')
        ->assertJsonPath('loadBalancer.mode', CloudflareLoadBalancerDriver::MODE_LB)
        ->assertJsonPath('loadBalancer.state', AppLoadBalancer::ACTIVE)
        ->assertJsonPath('loadBalancer.hostname', 'shop.example.com');

    expect($cf->lbMonitors)->toHaveCount(1)
        ->and(array_values($cf->lbMonitors)[0]['path'])->toBe('/up')
        ->and($cf->lbPools)->toHaveCount(1)
        ->and(array_values($cf->lbPools)[0]['origins'])->toHaveCount(2)
        ->and(array_values($cf->lbPools)[0]['origins'][0]['weight'])->toBe(0.5)
        ->and($cf->loadBalancers[$zoneId])->toHaveCount(1)
        ->and(array_values($cf->loadBalancers[$zoneId])[0]['steering_policy'])->toBe('dynamic_latency')
        ->and(array_values($cf->loadBalancers[$zoneId])[0]['session_affinity'])->toBe('cookie');

    // Secondary node receives multi-entry upstreams job with DNS-01 secretEnv (never persisted in command).
    $job = DaemonJob::query()->where('machine_id', $env['b']->id)->where('kind', 'upstreams')->latest()->first();
    expect($job)->not->toBeNull()
        ->and($job->command['job']['edge'])->toBeTrue()
        ->and($job->command['job']['tls_mode'])->toBe('dns01')
        ->and($job->command['job']['env'] ?? [])->not->toHaveKey('CLOUDFLARE_API_TOKEN');

    $gatewayCall = Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/commands'))->first();
    $payload = $gatewayCall !== null ? json_decode($gatewayCall[0]->body(), true) : [];
    expect($gatewayCall)->not->toBeNull()
        ->and($payload['command']['job']['env']['CLOUDFLARE_API_TOKEN'] ?? null)->toBe(FakeCloudflare::TOKEN);

    // Removing the load balancer deletes Cloudflare resources cleanly.
    app(AppLoadBalancing::class)->remove($env['web'], 'shop', $env['workspace']->owner);
    expect($cf->lbMonitors)->toBeEmpty()
        ->and($cf->lbPools)->toBeEmpty()
        ->and($cf->loadBalancers[$zoneId])->toBeEmpty()
        ->and(AppLoadBalancer::query()->where('machine_id', $env['web']->id)->exists())->toBeFalse();
});

test('Cloudflare automatically falls back to free proxied multi-origin DNS when load balancing is not enabled', function () {
    $env = lbSetup(fakeGateway: false);
    $cf = new FakeCloudflare;
    $cf->loadBalancingEnabled = false;
    $cf->zone('example.com');
    Http::preventStrayRequests();
    Http::fake([
        'api.cloudflare.com/*' => fn (HttpRequest $r) => $cf->handle($r),
        '127.0.0.1:8090/*' => Http::response(['queued' => true], 202),
    ]);
    lbIntegration($env['workspace'], 'cloudflare', ['token' => FakeCloudflare::TOKEN], ['zones' => 1]);

    $res = $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], [
        'driver' => 'cloudflare',
    ]);

    $res->assertOk()
        ->assertJsonPath('loadBalancer.mode', CloudflareLoadBalancerDriver::MODE_DNS)
        ->assertJsonPath('loadBalancer.state', AppLoadBalancer::ACTIVE);

    $records = $cf->recordsNamed('shop.example.com');
    expect($records)->toHaveCount(2)
        ->and(collect($records)->pluck('content')->sort()->values()->all())->toBe(['203.0.113.10', '203.0.113.11'])
        ->and(collect($records)->every(fn (array $r) => $r['proxied'] === true))->toBeTrue();
});

test('Origin CA cert and key are stored encrypted, hidden from props, and passed transiently to secondary nodes', function () {
    $env = lbSetup(fakeGateway: false);
    $cf = new FakeCloudflare;
    $cf->zone('example.com');
    Http::preventStrayRequests();
    Http::fake([
        'api.cloudflare.com/*' => fn (HttpRequest $r) => $cf->handle($r),
        '127.0.0.1:8090/*' => Http::response(['queued' => true], 202),
    ]);
    lbIntegration($env['workspace'], 'cloudflare', ['token' => FakeCloudflare::TOKEN], ['zones' => 1]);

    $cert = "-----BEGIN CERTIFICATE-----\nTESTCERT\n-----END CERTIFICATE-----";
    $key = "-----BEGIN PRIVATE KEY-----\nTESTKEY\n-----END PRIVATE KEY-----";

    $res = $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], [
        'driver' => 'cloudflare',
        'tls_mode' => 'origin_ca',
        'origin_ca_cert' => $cert,
        'origin_ca_key' => $key,
    ]);

    $res->assertOk()
        ->assertJsonPath('loadBalancer.hasOriginCa', true);
    expect($res->getContent())->not->toContain('TESTCERT')->not->toContain('TESTKEY');

    $gatewayCall = Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/commands'))->first();
    $payload = $gatewayCall !== null ? json_decode($gatewayCall[0]->body(), true) : [];
    expect($gatewayCall)->not->toBeNull()
        ->and($payload['command']['job']['env']['SERVEROS_ORIGIN_CERT'] ?? null)->toBe($cert)
        ->and($payload['command']['job']['env']['SERVEROS_ORIGIN_KEY'] ?? null)->toBe($key);
});

test('Dedicated edge proxy driver pushes WireGuard upstreams to chosen edge machines and clears them on removal', function () {
    $env = lbSetup();

    $res = $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], [
        'driver' => 'edge_proxy',
        'edge_nodes' => [$env['edge']->id],
    ]);

    $res->assertOk()
        ->assertJsonPath('loadBalancer.setting.driver', 'edge_proxy')
        ->assertJsonPath('loadBalancer.state', AppLoadBalancer::ACTIVE)
        ->assertJsonPath('loadBalancer.address', '203.0.113.20');

    $prefix = $env['project']->prefix();
    $edgeJob = DaemonJob::query()->where('machine_id', $env['edge']->id)->where('kind', 'upstreams')->latest()->first();
    expect($edgeJob)->not->toBeNull()
        ->and($edgeJob->command['job']['edge'])->toBeTrue()
        ->and($edgeJob->command['job']['domains'])->toBe(['shop.example.com'])
        ->and($edgeJob->command['job']['remote'])->toContain("{$prefix}.2:21000", "{$prefix}.3:21001", "{$prefix}.3:21002")
        ->and($edgeJob->command['job']['options'])->toBeArray();

    // Switching back to entry_proxy clears the edge machine's proxy config.
    $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], [
        'driver' => 'entry_proxy',
    ])->assertOk();

    $clearJob = DaemonJob::query()->where('machine_id', $env['edge']->id)->where('kind', 'upstreams')->whereKeyNot($edgeJob->id)->first();
    expect($clearJob->command['job']['remote'])->toBe([])
        ->and($clearJob->command['job']['domains'])->toBe([]);
});

test('External load balancer driver exposes live origins, DNS records, HAProxy and nginx snippets', function () {
    $env = lbSetup();

    $res = $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], [
        'driver' => 'external',
    ]);

    $res->assertOk()
        ->assertJsonPath('loadBalancer.setting.driver', 'external')
        ->assertJsonPath('loadBalancer.details.healthPath', '/up');
    expect($res->json('loadBalancer.details.dnsRecords'))->toHaveCount(2)
        ->and($res->json('loadBalancer.details.haproxy'))->toContain('backend serveros_shop', '203.0.113.10:443', '203.0.113.11:443')
        ->and($res->json('loadBalancer.details.nginx'))->toContain('upstream serveros_shop', 'weight=2');
});

test('Cloud load balancer driver works with Hetzner, DigitalOcean, Vultr, and AWS', function () {
    // 1. Hetzner
    $env = lbSetup(fakeGateway: false);
    $hetzner = new FakeHetzner;
    Http::preventStrayRequests();
    Http::fake([
        'api.hetzner.cloud/*' => fn (HttpRequest $r) => $hetzner->handle($r),
        '127.0.0.1:8090/*' => Http::response(['queued' => true], 202),
    ]);
    $hzInt = lbIntegration($env['workspace'], 'hetzner', ['token' => FakeHetzner::TOKEN]);
    $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], [
        'driver' => 'cloud_lb',
        'integration_id' => $hzInt->id,
        'region' => 'fsn1',
    ])->assertOk()->assertJsonPath('loadBalancer.mode', 'hetzner')->assertJsonPath('loadBalancer.state', AppLoadBalancer::ACTIVE);
    expect($hetzner->loadBalancers)->toHaveCount(1)
        ->and(array_values($hetzner->loadBalancers)[0]['targets'])->toHaveCount(2);

    // Sync after removing remote machine removes target from Hetzner LB.
    AppRemote::query()->where('machine_id', $env['web']->id)->delete();
    $this->actingAs($env['workspace']->owner)->postJson($env['syncUrl'])->assertOk();
    expect(array_values($hetzner->loadBalancers)[0]['targets'])->toHaveCount(1);

    app(AppLoadBalancing::class)->remove($env['web'], 'shop', $env['workspace']->owner);
    expect($hetzner->loadBalancers)->toBeEmpty();

    // 2. DigitalOcean
    $do = new FakeDigitalOcean;
    Http::fake([
        'api.digitalocean.com/*' => fn (HttpRequest $r) => $do->handle($r),
        '127.0.0.1:8090/*' => Http::response(['queued' => true], 202),
    ]);
    $doInt = lbIntegration($env['workspace'], 'digitalocean', ['token' => FakeDigitalOcean::TOKEN]);
    IntegrationServer::query()->create(['integration_id' => $doInt->id, 'machine_id' => $env['web']->id, 'server_id' => '1001', 'name' => 'web-1', 'details' => ['location' => 'ams3'], 'synced_at' => now()]);
    $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], [
        'driver' => 'cloud_lb',
        'integration_id' => $doInt->id,
        'region' => 'ams3',
    ])->assertOk()->assertJsonPath('loadBalancer.mode', 'digitalocean')->assertJsonPath('loadBalancer.state', AppLoadBalancer::ACTIVE);
    expect($do->loadBalancers)->toHaveCount(1)
        ->and(array_values($do->loadBalancers)[0]['droplet_ids'])->toBe([1001]);
    app(AppLoadBalancing::class)->remove($env['web'], 'shop', $env['workspace']->owner);
    expect($do->loadBalancers)->toBeEmpty();

    // 3. Vultr
    IntegrationServer::query()->delete();
    $vultr = new FakeVultr;
    Http::fake([
        'api.vultr.com/*' => fn (HttpRequest $r) => $vultr->handle($r),
        '127.0.0.1:8090/*' => Http::response(['queued' => true], 202),
    ]);
    $vInt = lbIntegration($env['workspace'], 'vultr', ['api_key' => FakeVultr::KEY]);
    IntegrationServer::query()->create(['integration_id' => $vInt->id, 'machine_id' => $env['web']->id, 'server_id' => 'inst-abc', 'name' => 'web-1', 'details' => ['location' => 'ams'], 'synced_at' => now()]);
    $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], [
        'driver' => 'cloud_lb',
        'integration_id' => $vInt->id,
        'region' => 'ams',
    ])->assertOk()->assertJsonPath('loadBalancer.mode', 'vultr')->assertJsonPath('loadBalancer.state', AppLoadBalancer::ACTIVE);
    expect($vultr->loadBalancers)->toHaveCount(1)
        ->and(array_values($vultr->loadBalancers)[0]['instances'])->toBe(['inst-abc']);
    app(AppLoadBalancing::class)->remove($env['web'], 'shop', $env['workspace']->owner);
    expect($vultr->loadBalancers)->toBeEmpty();

    // 4. AWS (ALB + TargetGroup + Listener with full SigV4 verification)
    $aws = new FakeAws;
    Http::fake([
        '*.amazonaws.com*' => fn (HttpRequest $r) => $aws->handle($r),
        '127.0.0.1:8090/*' => Http::response(['queued' => true], 202),
    ]);
    $awsInt = lbIntegration($env['workspace'], 'aws', ['access_key_id' => FakeAws::KEY_ID, 'secret_access_key' => FakeAws::SECRET, 'region' => 'us-east-1']);
    $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], [
        'driver' => 'cloud_lb',
        'integration_id' => $awsInt->id,
        'region' => 'us-east-1',
    ])->assertOk()->assertJsonPath('loadBalancer.mode', 'aws')->assertJsonPath('loadBalancer.state', AppLoadBalancer::ACTIVE);
    expect($aws->loadBalancers['us-east-1'])->toHaveCount(1)
        ->and($aws->targetGroups['us-east-1'])->toHaveCount(1)
        ->and($aws->listeners['us-east-1'])->toHaveCount(1);
    app(AppLoadBalancing::class)->remove($env['web'], 'shop', $env['workspace']->owner);
    expect($aws->loadBalancers['us-east-1'])->toBeEmpty()
        ->and($aws->targetGroups['us-east-1'])->toBeEmpty();
});

test('Extensions can register a custom load balancer driver (for partner providers) and workspace feature gate is enforced', function () {
    $env = lbSetup();

    $custom = new class extends LoadBalancerDriver
    {
        public int $synced = 0;

        public function key(): string
        {
            return 'partner_lb';
        }

        public function name(): string
        {
            return 'Partner Native LB';
        }

        public function description(): string
        {
            return 'Managed native partner load balancer.';
        }

        public function available(Machine $entry, string $app): array
        {
            return ['usable' => true, 'reason' => null, 'details' => ['native' => true]];
        }

        public function sync(AppLoadBalancer $lb, Machine $entry, string $app, array $origins, ?User $user = null): LoadBalancerSyncResult
        {
            $this->synced++;

            return new LoadBalancerSyncResult(state: AppLoadBalancer::ACTIVE, mode: 'partner_native', address: 'lb.partner.example');
        }
    };

    app(Extensions::class)->addLoadBalancerDriver($custom);

    $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], [
        'driver' => 'partner_lb',
    ])->assertOk()
        ->assertJsonPath('loadBalancer.setting.driver', 'partner_lb')
        ->assertJsonPath('loadBalancer.address', 'lb.partner.example');
    expect($custom->synced)->toBe(1);

    // Feature::LoadBalancing entitlement check blocks when disabled by Entitlements.
    $base = app(Entitlements::class);
    app()->instance(Entitlements::class, new class($base) implements Entitlements
    {
        public function __construct(private readonly Entitlements $inner) {}

        public function active(Workspace $workspace): bool
        {
            return $this->inner->active($workspace);
        }

        public function has(Workspace $workspace, Feature $feature): bool
        {
            return $feature === Feature::LoadBalancing ? false : $this->inner->has($workspace, $feature);
        }

        public function limit(Workspace $workspace, Limit $limit): ?int
        {
            return $this->inner->limit($workspace, $limit);
        }
    });

    $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], [
        'driver' => 'external',
    ])->assertUnprocessable();

    // Explicit sync also respects Feature::LoadBalancing entitlement.
    $this->actingAs($env['workspace']->owner)->postJson($env['syncUrl'])
        ->assertOk()
        ->assertJsonPath('loadBalancer.state', AppLoadBalancer::FAILED);

    // MCP/API log redactor hides origin_ca_key and origin_ca_cert.
    $redacted = McpServer::redact([
        'driver' => 'cloudflare',
        'origin_ca_key' => '-----BEGIN PRIVATE KEY-----secret-----END PRIVATE KEY-----',
        'origin_ca_cert' => '-----BEGIN CERTIFICATE-----cert-----END CERTIFICATE-----',
    ]);
    expect($redacted['origin_ca_key'])->toBe('[hidden]')
        ->and($redacted['origin_ca_cert'])->toBe('[hidden]');
});

/** A finished job, as the gateway reports it. */
function lbJob(Machine $machine, string $kind, array $job, array $result = [], string $state = 'succeeded'): DaemonJob
{
    return DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'user_id' => $machine->workspace->owner_id,
        'kind' => $kind,
        'service' => 'shop',
        'state' => $state,
        'log' => [],
        'command' => ['job' => $job],
        'result' => $result,
        'finished_at' => now(),
    ]);
}

/** The edge's newest list: one still on its way first. */
function lbEdgeJob(Machine $edge): ?DaemonJob
{
    $jobs = DaemonJob::query()->where('machine_id', $edge->id)->where('kind', 'upstreams')->get();

    return $jobs->where('state', 'queued')->sortByDesc(fn (DaemonJob $job) => $job->created_at?->getTimestamp())->first()
        ?? $jobs->sortByDesc(fn (DaemonJob $job) => $job->created_at?->getTimestamp())->first();
}

/** @return array{0: FakeHetzner, 1: Integration} */
function lbHetzner(array $env, Closure $fake): array
{
    $hetzner = new FakeHetzner;
    Http::preventStrayRequests();
    Http::fake([
        'api.hetzner.cloud/*' => fn (HttpRequest $r) => $hetzner->handle($r),
        '127.0.0.1:8090/*' => Http::response(['queued' => true], 202),
    ]);
    $integration = lbIntegration($env['workspace'], 'hetzner', ['token' => FakeHetzner::TOKEN]);
    $fake($env['workspace']->owner)->putJson($env['lbUrl'], [
        'driver' => 'cloud_lb',
        'integration_id' => $integration->id,
        'region' => 'fsn1',
    ])->assertOk()->assertJsonPath('loadBalancer.state', AppLoadBalancer::ACTIVE);

    return [$hetzner, $integration];
}

test('an entry deploy with every copy on the entry sends its new ports to the edge proxies', function () {
    $env = lbSetup();
    AppRemote::query()->delete();
    $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], ['driver' => 'edge_proxy', 'edge_nodes' => [$env['edge']->id]])->assertOk();
    $prefix = $env['project']->prefix();
    expect(lbEdgeJob($env['edge'])->command['job']['remote'])->toBe(["{$prefix}.2:21000"]);

    $live = DaemonJob::query()->where('machine_id', $env['web']->id)->where('kind', 'deploy')->first();
    DaemonJob::query()->where('kind', 'upstreams')->update(['state' => 'succeeded']);
    $deploy = lbJob($env['web'], 'deploy', $live->command['job'], ['replicas' => 1, 'port' => 22000, 'commit' => str_repeat('a', 40)]);
    app(AppNodes::class)->jobFinished($deploy);

    expect(lbEdgeJob($env['edge'])->command['job']['remote'])->toBe(["{$prefix}.2:22000"]);
});

test('the entry ports load balancers send to include a scale finished after the live deploy', function () {
    $env = lbSetup();
    expect(AppLoadBalancing::entryPorts($env['web'], 'shop'))->toBe([21000]);

    $this->travel(1)->minutes();
    lbJob($env['web'], 'scale', ['type' => 'scale', 'service' => 'shop', 'replicas' => 3], ['replicas' => 3, 'port' => 21000, 'copies' => [['port' => 21005], ['port' => 21006]]]);
    expect(AppLoadBalancing::entryPorts($env['web'], 'shop'))->toBe([21000, 21005, 21006]);

    // A scale of copies on another machine says nothing about the entry's.
    $this->travel(1)->minutes();
    lbJob($env['web'], 'scale', ['type' => 'scale', 'service' => 'shop', 'replicas' => 1, 'elsewhere' => true], ['replicas' => 1, 'port' => 29999]);
    expect(AppLoadBalancing::entryPorts($env['web'], 'shop'))->toBe([21000, 21005, 21006]);
});

test('a machine switching versions keeps its old copies until every edge proxy has moved to the new ones', function () {
    $env = lbSetup();
    $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], ['driver' => 'edge_proxy', 'edge_nodes' => [$env['edge']->id]])->assertOk();
    DaemonJob::query()->where('kind', 'upstreams')->update(['state' => 'succeeded']);
    $prefix = $env['project']->prefix();

    $row = AppRemote::query()->where('node_machine_id', $env['b']->id)->firstOrFail();
    $entryList = lbJob($env['web'], 'upstreams', ['type' => 'upstreams', 'service' => 'shop', 'remote' => ["{$prefix}.3:21011", "{$prefix}.3:21012"]]);
    $row->forceFill(['state' => 'swapping', 'ports' => [21011, 21012], 'old_ports' => [21001, 21002], 'job_id' => $entryList->id])->save();

    // The entry's proxy moved: the edge is told, and the old copies wait for it.
    app(AppNodes::class)->jobFinished($entryList);
    $edgeJob = lbEdgeJob($env['edge']);
    expect($row->fresh()->state)->toBe('unrouting')
        ->and($edgeJob->command['job']['remote'])->toContain("{$prefix}.3:21011", "{$prefix}.3:21012")
        ->and($edgeJob->command['job']['remote'])->not->toContain("{$prefix}.3:21001")
        ->and(DaemonJob::query()->where('machine_id', $env['b']->id)->where('kind', 'retire')->exists())->toBeFalse();

    // Once the edge says it took the list, the old version goes.
    DaemonJob::query()->where('kind', 'upstreams')->where('machine_id', '!=', $env['web']->id)->update(['state' => 'succeeded', 'finished_at' => now()]);
    app(AppNodes::class)->jobFinished($edgeJob->fresh());
    expect($row->fresh()->state)->toBe('retiring')
        ->and(DaemonJob::query()->where('machine_id', $env['b']->id)->where('kind', 'retire')->exists())->toBeTrue();
});

test('a version switch waits only for its own app’s proxies, not another workspace’s app of the same name', function () {
    $env = lbSetup();
    $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], ['driver' => 'edge_proxy', 'edge_nodes' => [$env['edge']->id]])->assertOk();
    DaemonJob::query()->where('kind', 'upstreams')->update(['state' => 'succeeded']);
    $prefix = $env['project']->prefix();

    // An unrelated app, also called shop, has an edge list on its way in another workspace.
    $stranger = Machine::factory()->for(Workspace::factory()->create())->create(['last_seen_at' => now()]);
    lbJob($stranger, 'upstreams', ['type' => 'upstreams', 'service' => 'shop', 'edge' => true, 'domains' => ['shop.other.test'], 'remote' => ['10.9.0.2:3000']], state: 'queued');

    $row = AppRemote::query()->where('node_machine_id', $env['b']->id)->firstOrFail();
    $entryList = lbJob($env['web'], 'upstreams', ['type' => 'upstreams', 'service' => 'shop', 'remote' => ["{$prefix}.3:21011", "{$prefix}.3:21012"]]);
    $row->forceFill(['state' => 'swapping', 'ports' => [21011, 21012], 'old_ports' => [21001, 21002], 'job_id' => $entryList->id])->save();
    app(AppNodes::class)->jobFinished($entryList);
    $edgeJob = lbEdgeJob($env['edge']);
    expect($row->fresh()->state)->toBe('unrouting');

    DaemonJob::query()->where('machine_id', $env['edge']->id)->where('kind', 'upstreams')->update(['state' => 'succeeded', 'finished_at' => now()]);
    app(AppNodes::class)->jobFinished($edgeJob->fresh());

    expect($row->fresh()->state)->toBe('retiring')
        ->and(DaemonJob::query()->where('machine_id', $stranger->id)->where('state', 'queued')->exists())->toBeTrue();
});

test('a failed cloud load balancer sync keeps the IDs of the load balancer it bills for', function () {
    $env = lbSetup(fakeGateway: false);
    [$hetzner] = lbHetzner($env, fn ($user) => $this->actingAs($user));
    $before = AppLoadBalancer::query()->firstOrFail();
    expect($before->external_id)->not->toBeNull();

    // Every origin stops reporting: nothing to send to, so the sync fails.
    Machine::query()->whereKey([$env['web']->id, $env['b']->id])->update(['last_seen_at' => now()->subHour()]);
    $this->actingAs($env['workspace']->owner)->postJson($env['syncUrl'])->assertOk()->assertJsonPath('loadBalancer.state', AppLoadBalancer::FAILED);

    $after = $before->fresh();
    expect($after->external_id)->toBe($before->external_id)
        ->and($after->integration_id)->toBe($before->integration_id)
        ->and($after->region)->toBe('fsn1')
        ->and($hetzner->loadBalancers)->toHaveCount(1);
});

test('switching drivers stops when the old cloud load balancer cannot be deleted', function () {
    $env = lbSetup(fakeGateway: false);
    [$hetzner] = lbHetzner($env, fn ($user) => $this->actingAs($user));
    $row = AppLoadBalancer::query()->firstOrFail();
    $hetzner->failNext('DELETE', 'load_balancers/'.$row->external_id, 403);

    $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], ['driver' => 'entry_proxy'])
        ->assertUnprocessable()->assertJsonValidationErrors('driver');

    expect($row->fresh()->driver)->toBe('cloud_lb')
        ->and($row->fresh()->external_id)->toBe($row->external_id)
        ->and($hetzner->loadBalancers)->toHaveCount(1)
        ->and(AppLoadBalancing::setting($env['web']->fresh(), 'shop')['driver'])->toBe('cloud_lb');

    // Once the provider answers, the switch goes through and the old one is deleted.
    $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], ['driver' => 'entry_proxy'])->assertOk();
    expect($hetzner->loadBalancers)->toBeEmpty();
});

test('an AWS load balancer that fails part way is undone, or kept to delete later when undoing fails', function () {
    $env = lbSetup(fakeGateway: false);
    $aws = new FakeAws;
    Http::preventStrayRequests();
    Http::fake([
        '*.amazonaws.com*' => fn (HttpRequest $r) => $aws->handle($r),
        '127.0.0.1:8090/*' => Http::response(['queued' => true], 202),
    ]);
    $awsInt = lbIntegration($env['workspace'], 'aws', ['access_key_id' => FakeAws::KEY_ID, 'secret_access_key' => FakeAws::SECRET, 'region' => 'us-east-1']);
    $save = fn () => $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], ['driver' => 'cloud_lb', 'integration_id' => $awsInt->id, 'region' => 'us-east-1'])->assertOk();

    // The listener fails: the load balancer and target group made before it are deleted again.
    $aws->failElb = ['CreateListener' => 1];
    $save()->assertJsonPath('loadBalancer.state', AppLoadBalancer::FAILED);
    expect($aws->loadBalancers['us-east-1'])->toBeEmpty()
        ->and($aws->targetGroups['us-east-1'])->toBeEmpty();

    // The listener fails and so does undoing: what's left is saved, not forgotten.
    $aws->failElb = ['CreateListener' => 1, 'DeleteLoadBalancer' => 1];
    $save()->assertJsonPath('loadBalancer.state', AppLoadBalancer::FAILED);
    $row = AppLoadBalancer::query()->firstOrFail();
    $leftLb = array_key_first($aws->loadBalancers['us-east-1']);
    expect($leftLb)->not->toBeNull()
        ->and($row->external_id)->toBe($leftLb)
        ->and($row->pool_id)->toBe(array_key_first($aws->targetGroups['us-east-1']))
        ->and($row->config['partial'] ?? null)->toBeTrue();

    // The next sync deletes it and makes a whole one.
    $this->actingAs($env['workspace']->owner)->postJson($env['syncUrl'])->assertOk()->assertJsonPath('loadBalancer.state', AppLoadBalancer::ACTIVE);
    expect($aws->loadBalancers['us-east-1'])->toHaveCount(1)->not->toHaveKey($leftLb)
        ->and($aws->targetGroups['us-east-1'])->toHaveCount(1)
        ->and($aws->listeners['us-east-1'])->toHaveCount(1)
        ->and($row->fresh()->config['partial'] ?? null)->toBeNull();
});

test('Cloudflare saves each monitor and pool as it makes them, so a later failure keeps them', function () {
    $env = lbSetup(fakeGateway: false);
    $cf = new FakeCloudflare;
    $zoneId = $cf->zone('example.com');
    Http::preventStrayRequests();
    Http::fake([
        'api.cloudflare.com/*' => fn (HttpRequest $r) => $cf->handle($r),
        '127.0.0.1:8090/*' => Http::response(['queued' => true], 202),
    ]);
    lbIntegration($env['workspace'], 'cloudflare', ['token' => FakeCloudflare::TOKEN], ['zones' => 1]);
    $cf->failNext('POST', "zones/{$zoneId}/load_balancers", 500);

    $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], ['driver' => 'cloudflare'])
        ->assertOk()->assertJsonPath('loadBalancer.state', AppLoadBalancer::FAILED);

    $row = AppLoadBalancer::query()->firstOrFail();
    expect($cf->lbMonitors)->toHaveCount(1)
        ->and($cf->lbPools)->toHaveCount(1)
        ->and($row->monitor_id)->toBe(array_key_first($cf->lbMonitors))
        ->and($row->pool_id)->toBe(array_key_first($cf->lbPools));

    // Retried, it reuses them instead of making another monitor and pool.
    $this->actingAs($env['workspace']->owner)->postJson($env['syncUrl'])->assertOk()->assertJsonPath('loadBalancer.state', AppLoadBalancer::ACTIVE);
    expect($cf->lbMonitors)->toHaveCount(1)->and($cf->lbPools)->toHaveCount(1);
});

test('a load balancer whose machine is deleted while its removal fails is kept and removed later', function () {
    $env = lbSetup(fakeGateway: false);
    [$hetzner] = lbHetzner($env, fn ($user) => $this->actingAs($user));
    $row = AppLoadBalancer::query()->firstOrFail();
    $hetzner->failNext('DELETE', 'load_balancers/'.$row->external_id, 403);

    $env['web']->delete();

    $kept = AppLoadBalancer::query()->find($row->id);
    expect($kept)->not->toBeNull()
        ->and($kept->machine_id)->toBeNull()
        ->and($kept->workspace_id)->toBe($env['workspace']->id)
        ->and($kept->state)->toBe(AppLoadBalancer::REMOVING)
        ->and($hetzner->loadBalancers)->toHaveCount(1);

    expect(app(AppLoadBalancing::class)->retryRemovals())->toBe(1)
        ->and($hetzner->loadBalancers)->toBeEmpty()
        ->and(AppLoadBalancer::query()->find($row->id))->toBeNull();
});

test('a failed removal carries on at the next sync instead of handing its resources to the default driver', function () {
    $env = lbSetup(fakeGateway: false);
    [$hetzner] = lbHetzner($env, fn ($user) => $this->actingAs($user));
    $row = AppLoadBalancer::query()->firstOrFail();
    $hetzner->failNext('DELETE', 'load_balancers/'.$row->external_id, 403);

    // Scaling goes off: its load balancer setting goes, but the provider refuses the delete.
    AppScaling::changeSettings($env['web'], 'shop', function (array $settings) {
        unset($settings['scaling']);

        return $settings;
    });
    app(AppLoadBalancing::class)->remove($env['web'], 'shop', $env['workspace']->owner);
    expect($row->fresh()->state)->toBe(AppLoadBalancer::REMOVING)
        ->and($row->fresh()->external_id)->toBe($row->external_id);

    app(AppLoadBalancing::class)->syncIfActive($env['web']->fresh(), 'shop', $env['workspace']->owner);

    expect($hetzner->loadBalancers)->toBeEmpty()
        ->and(AppLoadBalancer::query()->find($row->id))->toBeNull();
});

test('Cloudflare cleanup keeps IDs when Cloudflare refuses a delete, and only ignores not found', function () {
    $env = lbSetup(fakeGateway: false);
    $cf = new FakeCloudflare;
    $cf->zone('example.com');
    Http::preventStrayRequests();
    Http::fake([
        'api.cloudflare.com/*' => fn (HttpRequest $r) => $cf->handle($r),
        '127.0.0.1:8090/*' => Http::response(['queued' => true], 202),
    ]);
    lbIntegration($env['workspace'], 'cloudflare', ['token' => FakeCloudflare::TOKEN], ['zones' => 1]);
    $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], ['driver' => 'cloudflare'])->assertOk()
        ->assertJsonPath('loadBalancer.mode', CloudflareLoadBalancerDriver::MODE_LB);
    $row = AppLoadBalancer::query()->firstOrFail();
    $cf->failNext('DELETE', 'accounts/'.$row->config['account_id'].'/load_balancers/pools/'.$row->pool_id, 403, FakeCloudflare::error(10000, 'Authentication error'));

    app(AppLoadBalancing::class)->remove($env['web'], 'shop', $env['workspace']->owner);

    $kept = $row->fresh();
    expect($kept)->not->toBeNull()
        ->and($kept->state)->toBe(AppLoadBalancer::REMOVING)
        ->and($kept->pool_id)->toBe($row->pool_id)
        ->and($kept->monitor_id)->toBe($row->monitor_id)
        ->and($cf->lbPools)->toHaveCount(1);

    // Retried, the zone load balancer it deleted already is not found and ignored, the rest goes.
    expect(app(AppLoadBalancing::class)->retryRemovals())->toBe(1)
        ->and($cf->lbPools)->toBeEmpty()
        ->and($cf->lbMonitors)->toBeEmpty();
});

test('a Cloudflare rate limit or outage while checking for load balancing keeps the zone load balancer', function () {
    Sleep::fake();
    $env = lbSetup(fakeGateway: false);
    $cf = new FakeCloudflare;
    $zoneId = $cf->zone('example.com');
    Http::preventStrayRequests();
    Http::fake([
        'api.cloudflare.com/*' => fn (HttpRequest $r) => $cf->handle($r),
        '127.0.0.1:8090/*' => Http::response(['queued' => true], 202),
    ]);
    lbIntegration($env['workspace'], 'cloudflare', ['token' => FakeCloudflare::TOKEN], ['zones' => 1]);
    $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], ['driver' => 'cloudflare'])->assertOk()
        ->assertJsonPath('loadBalancer.mode', CloudflareLoadBalancerDriver::MODE_LB);
    $row = AppLoadBalancer::query()->firstOrFail();

    Cache::flush();
    foreach (range(1, 3) as $try) {
        $cf->failNext('GET', 'accounts/acc1/load_balancers/pools', 503);
    }
    $this->actingAs($env['workspace']->owner)->postJson($env['syncUrl'])->assertOk()
        ->assertJsonPath('loadBalancer.state', AppLoadBalancer::FAILED)
        ->assertJsonPath('loadBalancer.mode', CloudflareLoadBalancerDriver::MODE_LB);

    expect($cf->loadBalancers[$zoneId])->toHaveCount(1)
        ->and($cf->lbPools)->toHaveCount(1)
        ->and($cf->lbMonitors)->toHaveCount(1)
        ->and($cf->recordsNamed('shop.example.com'))->toBeEmpty()
        ->and($row->fresh()->external_id)->toBe($row->external_id);
});

test('cloud load balancers follow protocol and health check changes', function () {
    $env = lbSetup(fakeGateway: false);
    [$hetzner, $integration] = lbHetzner($env, fn ($user) => $this->actingAs($user));
    $first = (int) AppLoadBalancer::query()->firstOrFail()->external_id;
    expect($hetzner->loadBalancers[$first]['services'][0]['health_check']['http']['path'])->toBe('/up');

    // The deploy's health check moves: the service checks the new path.
    $live = DaemonJob::query()->where('machine_id', $env['web']->id)->where('kind', 'deploy')->firstOrFail();
    $live->forceFill(['command' => ['job' => [...$live->command['job'], 'health' => ['path' => '/healthz', 'expected_status' => 200]]]])->save();
    $this->actingAs($env['workspace']->owner)->postJson($env['syncUrl'])->assertOk();
    expect($hetzner->loadBalancers[$first]['services'][0]['health_check']['http']['path'])->toBe('/healthz');

    // HTTP to TCP: a TCP service on 443 replaces the HTTP one on 80.
    $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], ['driver' => 'cloud_lb', 'integration_id' => $integration->id, 'region' => 'fsn1', 'protocol' => 'tcp'])
        ->assertOk()->assertJsonPath('loadBalancer.state', AppLoadBalancer::ACTIVE);
    $lb = array_values($hetzner->loadBalancers);
    expect($lb)->toHaveCount(1)
        ->and($hetzner->loadBalancers)->not->toHaveKey($first)
        ->and($lb[0]['services'][0]['protocol'])->toBe('tcp')
        ->and($lb[0]['services'][0]['listen_port'])->toBe(443);

    // AWS too: the target group's health check path follows the deploy.
    $aws = new FakeAws;
    Http::fake([
        '*.amazonaws.com*' => fn (HttpRequest $r) => $aws->handle($r),
        'api.hetzner.cloud/*' => fn (HttpRequest $r) => $hetzner->handle($r),
        '127.0.0.1:8090/*' => Http::response(['queued' => true], 202),
    ]);
    $awsInt = lbIntegration($env['workspace'], 'aws', ['access_key_id' => FakeAws::KEY_ID, 'secret_access_key' => FakeAws::SECRET, 'region' => 'us-east-1']);
    $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], ['driver' => 'cloud_lb', 'integration_id' => $awsInt->id, 'region' => 'us-east-1', 'protocol' => 'http'])
        ->assertOk()->assertJsonPath('loadBalancer.state', AppLoadBalancer::ACTIVE);
    $live->forceFill(['command' => ['job' => [...$live->command['job'], 'health' => ['path' => '/ready', 'expected_status' => 200]]]])->save();
    $this->actingAs($env['workspace']->owner)->postJson($env['syncUrl'])->assertOk();
    expect(array_values($aws->targetGroups['us-east-1'])[0]['HealthCheckPath'])->toBe('/ready');
});

test('removing edge proxies clears only edges this app was sent to', function () {
    $env = lbSetup();
    // The entry itself is picked too: refused, so nothing of the app's was sent there.
    $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], ['driver' => 'edge_proxy', 'edge_nodes' => [$env['web']->id, $env['edge']->id]])
        ->assertOk()->assertJsonPath('loadBalancer.state', AppLoadBalancer::DEGRADED);

    $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], ['driver' => 'entry_proxy'])->assertOk();

    $cleared = fn (Machine $m) => DaemonJob::query()->where('machine_id', $m->id)->where('kind', 'upstreams')->get()
        ->filter(fn (DaemonJob $job) => ($job->command['job']['edge'] ?? false) && ($job->command['job']['domains'] ?? null) === []);
    expect($cleared($env['web']))->toHaveCount(0)
        ->and($cleared($env['edge']))->toHaveCount(1);
});

test('an edge proxy is never given an app name another machine’s app holds there', function () {
    $env = lbSetup();
    $other = Machine::factory()->for($env['workspace'])->create(['name' => 'other-entry']);
    AppLoadBalancer::query()->create([
        'machine_id' => $other->id, 'service' => 'shop', 'driver' => 'edge_proxy',
        'state' => AppLoadBalancer::ACTIVE, 'config' => ['edge_nodes' => [$env['edge']->id], 'synced_edge_nodes' => [$env['edge']->id]],
    ]);

    $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], ['driver' => 'edge_proxy', 'edge_nodes' => [$env['edge']->id]])
        ->assertOk()->assertJsonPath('loadBalancer.state', AppLoadBalancer::FAILED);
    expect(DaemonJob::query()->where('machine_id', $env['edge']->id)->where('kind', 'upstreams')->exists())->toBeFalse();

    // Copies of another machine's app by that name on the edge are refused too.
    AppLoadBalancer::query()->where('machine_id', $other->id)->delete();
    AppRemote::query()->create(['machine_id' => $other->id, 'service' => 'shop', 'node_machine_id' => $env['edge']->id, 'replicas' => 1, 'target' => 1, 'ports' => [25000], 'state' => 'serving']);
    $this->actingAs($env['workspace']->owner)->postJson($env['syncUrl'])->assertOk()->assertJsonPath('loadBalancer.state', AppLoadBalancer::FAILED);
    expect(DaemonJob::query()->where('machine_id', $env['edge']->id)->where('kind', 'upstreams')->exists())->toBeFalse();
});

/**
 * Turns scaling off while a load balancer sync tries to run during the
 * scale request, the window between clearing the setting and removing
 * the row. The request is then refused, or goes through.
 */
function lbTurnOffWithRacingSync(array $env, bool $refuse): void
{
    Sleep::fake(syncWithCarbon: true);
    $owner = $env['workspace']->owner;
    AppScaling::changeSettings($env['web']->fresh(), 'shop', function (array $settings) {
        $settings['scaling'] = [...($settings['scaling'] ?? []), 'mode' => 'manual', 'replicas' => 2];

        return $settings;
    });
    $real = app(DaemonJobQueue::class);
    $raced = false;
    $racing = false;
    test()->partialMock(DaemonJobQueue::class, function ($mock) use (&$raced, &$racing, $real, $env, $owner, $refuse) {
        $mock->shouldReceive('queue')->andReturnUsing(function (...$args) use (&$raced, &$racing, $real, $env, $owner, $refuse) {
            if ($racing) {
                return $real->queue(...$args);
            }
            if (! $raced) {
                $raced = $racing = true;
                try {
                    app(AppLoadBalancing::class)->syncIfActive($env['web']->fresh(), 'shop', $owner);
                } finally {
                    $racing = false;
                }
            }
            if ($refuse) {
                throw new RuntimeException('The machine is offline.');
            }

            return $real->queue(...$args);
        });
    });

    $save = new ReflectionMethod(AppScaling::class, 'save');
    $run = fn () => $save->invoke(app(AppScaling::class), $env['web']->fresh(), 'shop', ['mode' => 'off'], $owner);
    if ($refuse) {
        expect($run)->toThrow(ValidationException::class);
    } else {
        $run();
    }
    expect($raced)->toBeTrue();
}

test('a sync during a refused turn-off of scaling leaves the cloud load balancer and its row alone', function () {
    $env = lbSetup(fakeGateway: false);
    [$hetzner] = lbHetzner($env, fn ($user) => $this->actingAs($user));
    $row = AppLoadBalancer::query()->firstOrFail();

    lbTurnOffWithRacingSync($env, refuse: true);

    expect($row->fresh()->driver)->toBe('cloud_lb')
        ->and($row->fresh()->external_id)->toBe($row->external_id)
        ->and($hetzner->loadBalancers)->toHaveCount(1)
        ->and(AppLoadBalancing::setting($env['web']->fresh(), 'shop')['driver'])->toBe('cloud_lb');
});

test('a sync during an accepted turn-off of scaling can’t hide the cloud load balancer from its removal', function () {
    $env = lbSetup(fakeGateway: false);
    [$hetzner] = lbHetzner($env, fn ($user) => $this->actingAs($user));

    lbTurnOffWithRacingSync($env, refuse: false);

    expect($hetzner->loadBalancers)->toBeEmpty()
        ->and(AppLoadBalancer::query()->exists())->toBeFalse();
});

test('a sync after the load balancer setting was cleared elsewhere takes the old cloud load balancer down first', function () {
    $env = lbSetup(fakeGateway: false);
    [$hetzner] = lbHetzner($env, fn ($user) => $this->actingAs($user));
    $row = AppLoadBalancer::query()->firstOrFail();
    AppScaling::changeSettings($env['web']->fresh(), 'shop', function (array $settings) {
        unset($settings['scaling']['lb']);

        return $settings;
    });

    // The provider fails: the row keeps its IDs, marked for removal.
    $hetzner->failNext('DELETE', 'load_balancers/'.$row->external_id, 403);
    app(AppLoadBalancing::class)->syncIfActive($env['web']->fresh(), 'shop', $env['workspace']->owner);
    expect($row->fresh()->state)->toBe(AppLoadBalancer::REMOVING)
        ->and($row->fresh()->external_id)->toBe($row->external_id)
        ->and($hetzner->loadBalancers)->toHaveCount(1);

    // Next time it answers, and the load balancer is deleted.
    app(AppLoadBalancing::class)->syncIfActive($env['web']->fresh(), 'shop', $env['workspace']->owner);
    expect($hetzner->loadBalancers)->toBeEmpty();
});

test('a sync that waited on the lock uses the load balancer saved meanwhile, not the one its machine copy knew', function () {
    $env = lbSetup(fakeGateway: false);
    $stale = $env['web']->fresh();
    expect(AppLoadBalancing::setting($stale, 'shop')['driver'])->toBe('entry_proxy');

    // Another request saves a cloud load balancer while this sync waits.
    [$hetzner] = lbHetzner($env, fn ($user) => $this->actingAs($user));
    $row = AppLoadBalancer::query()->firstOrFail();

    app(AppLoadBalancing::class)->sync($stale, 'shop', $env['workspace']->owner);

    expect($hetzner->loadBalancers)->toHaveCount(1)
        ->and($row->fresh()->driver)->toBe('cloud_lb')
        ->and($row->fresh()->external_id)->toBe($row->external_id);
});

test('a version switch waits for an edge taken off the list until its jobs land', function () {
    $env = lbSetup();
    $edge2 = Machine::factory()->for($env['workspace'])->create(['name' => 'edge-2', 'ip_address' => '203.0.113.21']);
    $edge2->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => '0.1.1-pre.56', 'proxy' => 'caddy'])->save();
    (new ProjectMachine)->forceFill([
        'project_id' => $env['project']->id, 'machine_id' => $edge2->id, 'host' => 5,
        'listen_port' => ProjectMachine::FIRST_PORT + 5, 'public_key' => base64_encode(str_pad('5', 32, 'k')), 'state' => 'up',
    ])->save();
    $owner = $env['workspace']->owner;
    $this->actingAs($owner)->putJson($env['lbUrl'], ['driver' => 'edge_proxy', 'edge_nodes' => [$env['edge']->id, $edge2->id]])->assertOk();
    DaemonJob::query()->where('kind', 'upstreams')->update(['state' => 'succeeded']);
    $prefix = $env['project']->prefix();

    $row = AppRemote::query()->where('node_machine_id', $env['b']->id)->firstOrFail();
    $entryList = lbJob($env['web'], 'upstreams', ['type' => 'upstreams', 'service' => 'shop', 'remote' => ["{$prefix}.3:21011", "{$prefix}.3:21012"]]);
    $row->forceFill(['state' => 'swapping', 'ports' => [21011, 21012], 'old_ports' => [21001, 21002], 'job_id' => $entryList->id])->save();
    app(AppNodes::class)->jobFinished($entryList);
    expect($row->fresh()->state)->toBe('unrouting')
        ->and(lbEdgeJob($edge2)->state)->toBe('queued');

    // edge-2 is taken off the list while its update is still on its way.
    $this->actingAs($owner)->putJson($env['lbUrl'], ['driver' => 'edge_proxy', 'edge_nodes' => [$env['edge']->id]])->assertOk();

    // edge-1 lands: edge-2 still routes, maybe to the old version.
    DaemonJob::query()->where('machine_id', $env['edge']->id)->where('kind', 'upstreams')->update(['state' => 'succeeded', 'finished_at' => now()]);
    app(AppNodes::class)->jobFinished(lbEdgeJob($env['edge'])->fresh());
    expect($row->fresh()->state)->toBe('unrouting')
        ->and(DaemonJob::query()->where('machine_id', $env['b']->id)->where('kind', 'retire')->exists())->toBeFalse();

    // Once edge-2's jobs land too, the old version goes.
    DaemonJob::query()->where('machine_id', $edge2->id)->where('kind', 'upstreams')->update(['state' => 'succeeded', 'finished_at' => now()]);
    app(AppNodes::class)->jobFinished(lbEdgeJob($edge2)->fresh());
    expect($row->fresh()->state)->toBe('retiring');
});

test('review 203-3: moving the app machine to another workspace keeps its billed cloud load balancer to take down', function () {
    $env = lbSetup(fakeGateway: false);
    [$hetzner] = lbHetzner($env, fn ($user) => $this->actingAs($user));
    $row = AppLoadBalancer::query()->firstOrFail();
    expect($hetzner->loadBalancers)->toHaveCount(1);

    $other = Workspace::factory()->onPlan(Plan::Pro)->create();
    app(MoveMachines::class)->move(collect([$env['web']->fresh()]), $other, $env['workspace']->owner);

    // Kept for the old workspace, whose account made it, and marked to go.
    $kept = $row->fresh();
    expect($kept)->not->toBeNull()
        ->and($kept->machine_id)->toBeNull()
        ->and($kept->workspace_id)->toBe($env['workspace']->id)
        ->and($kept->state)->toBe(AppLoadBalancer::REMOVING)
        ->and($kept->external_id)->toBe($row->external_id);

    Artisan::call('apps:cloud-cleanup');

    expect($hetzner->loadBalancers)->toBeEmpty()
        ->and(AppLoadBalancer::query()->count())->toBe(0)
        ->and(array_filter($hetzner->called('DELETE'), fn (string $c) => str_starts_with($c, 'DELETE load_balancers')))->not->toBeEmpty();
});

test('paths to other apps and a load balancer are never on the same app', function () {
    config()->set('daemon.site_paths_since', '0.1.1-pre.56');
    $env = lbSetup();
    $settings = $env['web']->app_settings ?? [];
    $settings['shop']['site'] = ['paths' => [['path' => '/docs', 'app' => 'docs', 'strip' => false]]];
    $env['web']->forceFill(['app_settings' => $settings])->save();

    $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], ['driver' => 'external'])
        ->assertStatus(422)->assertJsonValidationErrors('driver');

    unset($settings['shop']['site']);
    $env['web']->forceFill(['app_settings' => $settings])->save();
    $this->actingAs($env['workspace']->owner)->putJson($env['lbUrl'], ['driver' => 'external'])->assertSuccessful();

    $this->actingAs($env['workspace']->owner)->putJson(dirname($env['url']).'/site', ['paths' => [['path' => '/docs', 'app' => 'docs']]])
        ->assertStatus(422)->assertJsonPath('errors.paths.0', 'This app is served through a load balancer, which can’t send a path to another app.');
});
