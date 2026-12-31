<?php

use App\Http\Middleware\TrustCloudflare;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\PanelPortShare;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Deploys\DeployFailure;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\SelfHostedEntitlements;
use App\Support\Updates\PanelPorts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function () {
    config([
        'serveros.edition' => 'self-hosted',
        'serveros.install.docker' => true,
        'app.domain' => 'panel.acme.io',
        'daemon.commands_enabled' => true,
        'daemon.gateway_internal_url' => 'http://127.0.0.1:8090',
        'daemon.gateway_secret' => 'test-gateway-secret',
        'daemon.proxy_choice_since' => '0.1.1-pre.40',
    ]);
    app()->forgetInstance(Entitlements::class);
    app()->singleton(Entitlements::class, fn () => new SelfHostedEntitlements);
    DB::table('install_identity')->where('id', 1)->update(['set_up_at' => now()]);
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);

    $this->workspace = Workspace::factory()->create();
    $this->workspace->owner->forceFill(['is_admin' => true])->save();
    $this->machine = Machine::factory()->for($this->workspace)->create(['name' => 'web-1', 'ip_address' => '203.0.113.7']);
    $this->machine->forceFill([
        'uid' => (string) Str::uuid(), 'certificate_serial' => bin2hex(random_bytes(6)), 'last_seen_at' => now(),
        'daemon_version' => '0.1.1-pre.70', 'proxy' => 'caddy', 'facts' => ['docker_version' => '27.0.1'],
        'inventory' => ['listeners' => [
            ['proto' => 'tcp', 'address' => '0.0.0.0', 'port' => 22, 'pid' => 1, 'exe' => '/usr/sbin/sshd'],
            ['proto' => 'tcp', 'address' => '0.0.0.0', 'port' => 80, 'pid' => 2, 'exe' => '/usr/bin/docker-proxy'],
            ['proto' => 'tcp', 'address' => '0.0.0.0', 'port' => 443, 'pid' => 3, 'exe' => '/usr/bin/docker-proxy'],
        ], 'services' => []],
    ])->save();
    $this->url = $this->workspace->url().'/machines/'.$this->machine->id;
});

/** What the server's updater runs every minute. */
function serverAsks(Machine $machine, string $state = 'ok', string $says = ''): void
{
    $command = test()->artisan('panel:update-claim', ['--machine' => (string) $machine->uid, '--share' => $state]);
    $says === '' ? $command->doesntExpectOutputToContain('share') : $command->expectsOutput($says);
    $command->assertSuccessful()->run();
}

/** @param  array<string, mixed>  $extra */
function shareDeploy(string $service = 'status', array $extra = []): array
{
    return ['template' => 'uptime-kuma', 'service' => $service, 'domain' => "{$service}.acme.io", 'share_ports' => true, ...$extra];
}

/** @return list<array<string, mixed>> */
function deploysSent(): array
{
    return collect(Http::recorded())
        ->filter(fn (array $pair) => str_ends_with($pair[0]->url(), '/commands'))
        ->map(fn (array $pair) => json_decode($pair[0]->body(), true)['command']['job'])
        ->where('type', 'deploy')->values()->all();
}

test('a deploy on the panel’s own server waits while its ports are shared, then goes by itself', function () {
    serverAsks($this->machine);

    $this->actingAs($this->workspace->owner)->getJson($this->url.'/deploy/taken')
        ->assertJson(['proxy' => 'caddy', 'canServeDomain' => true, 'sharesPorts' => true])
        ->assertJsonMissingPath('portsProblems.caddy')
        ->assertJsonPath('portsProblems.nginx.fix', 'Choose Caddy instead.');

    $id = $this->postJson($this->url.'/deploy', shareDeploy())->assertAccepted()->json('jobId');
    $job = DaemonJob::query()->findOrFail($id);
    expect($job->only(['state', 'held', 'phase']))->toBe(['state' => 'queued', 'held' => true, 'phase' => 'sharing'])
        ->and($job->log)->toBe(['Setting this server up to share ports 80 and 443.'])
        ->and(deploysSent())->toBe([]);
    // A second one waits with it, on the same request.
    $this->postJson($this->url.'/deploy', shareDeploy('blog', ['port' => 3009]))->assertAccepted();
    expect(PanelPortShare::query()->count())->toBe(1);

    serverAsks($this->machine, 'ok', 'share');
    expect(PanelPortShare::query()->sole()->status)->toBe('running');
    serverAsks($this->machine);
    // Nothing goes before the ports are free.
    $this->artisan('deploys:release-waiting')->assertSuccessful();
    expect(deploysSent())->toBe([]);

    $this->travel(40)->seconds();
    $this->artisan('panel:share-finished')->assertSuccessful();
    expect(PanelPortShare::query()->sole()->status)->toBe('done')
        ->and(array_column($this->machine->fresh()->inventory['listeners'], 'port'))->toBe([22])
        // The panel has just restarted, so the machine isn't connected yet.
        ->and(deploysSent())->toBe([]);

    $this->travel(5)->seconds();
    $this->machine->forceFill(['last_seen_at' => now()])->save();
    $this->artisan('deploys:release-waiting')->assertSuccessful();
    expect(array_column(deploysSent(), 'service'))->toBe(['status', 'blog'])
        ->and($job->fresh()->only(['state', 'held', 'phase']))->toBe(['state' => 'queued', 'held' => false, 'phase' => null])
        ->and($job->fresh()->log)->toContain('The server is ready: starting now.')
        ->and(Activity::query()->where('action', 'panel.ports_shared')->sole()->machine_id)->toBe($this->machine->id);

    // From then on it's an ordinary machine, on Caddy.
    serverAsks($this->machine, 'shared');
    $this->getJson($this->url.'/deploy/taken')->assertJson(['sharesPorts' => false, 'canServeDomain' => true]);
    $this->postJson($this->url.'/deploy', shareDeploy('third', ['port' => 3010]))->assertAccepted();
    expect(array_column(deploysSent(), 'service'))->toBe(['status', 'blog', 'third'])
        ->and(PanelPortShare::query()->count())->toBe(1);
    $this->postJson($this->url.'/deploy', shareDeploy('fourth', ['port' => 3011, 'proxy' => 'nginx']))
        ->assertUnprocessable()->assertJsonValidationErrors(['proxy' => 'through Caddy, so nginx can’t have them']);
});

test('when the ports can’t be shared the deploy says why, and trying again asks again', function () {
    serverAsks($this->machine);
    $id = $this->actingAs($this->workspace->owner)->postJson($this->url.'/deploy', shareDeploy())->json('jobId');
    serverAsks($this->machine, 'ok', 'share');
    $this->artisan('panel:share-finished', ['--failed' => 'the panel didn’t answer through Caddy. The panel is back as it was.'])->assertSuccessful();

    $job = DaemonJob::query()->findOrFail($id);
    expect($job->only(['state', 'held']))->toBe(['state' => 'failed', 'held' => false])
        ->and($job->error['message'])->toBe('The panel didn’t answer through Caddy. The panel is back as it was.')
        ->and(DeployFailure::explain($job)['cause'])->toContain('couldn’t be set up to share ports 80 and 443')
        ->and(Activity::query()->where('action', 'panel.ports_failed')->count())->toBe(1);

    $again = $this->postJson($this->url."/jobs/{$id}/retry")->assertSuccessful()->json('jobId');
    expect(DaemonJob::query()->findOrFail($again)->phase)->toBe('sharing')
        ->and(PanelPortShare::query()->where('status', 'requested')->count())->toBe(1)
        ->and(deploysSent())->toBe([]);
});

test('without agreeing to it, or without the right to, the panel keeps its ports', function () {
    serverAsks($this->machine);
    $this->actingAs($this->workspace->owner)->postJson($this->url.'/deploy', shareDeploy(extra: ['share_ports' => false]))
        ->assertUnprocessable()->assertJsonValidationErrors(['proxy' => 'The ServerOS panel on this server is using ports 80 and 443']);

    $member = User::factory()->create();
    $this->workspace->members()->attach($member, ['role' => 'admin']);
    $this->actingAs($member)->getJson($this->url.'/deploy/taken')->assertJson(['sharesPorts' => false, 'canServeDomain' => false]);
    $this->postJson($this->url.'/deploy', shareDeploy())
        ->assertUnprocessable()->assertJsonValidationErrors(['proxy' => 'The person who installed the panel can deploy']);
    expect(PanelPortShare::query()->count())->toBe(0);
});

test('an app with no address, or behind someone’s own proxy, never waits for the ports', function (array $extra) {
    serverAsks($this->machine);
    $this->actingAs($this->workspace->owner)->postJson($this->url.'/deploy', shareDeploy(extra: $extra))->assertAccepted();
    expect(deploysSent())->toHaveCount(1)->and(PanelPortShare::query()->count())->toBe(0);
})->with([[['domain' => null, 'free_address' => false]], [['proxy' => 'none']]]);

test('only the panel’s own machine, on a server that can, is offered it', function () {
    $offered = fn () => $this->actingAs($this->workspace->owner)->getJson($this->url.'/deploy/taken')->json('sharesPorts');

    expect($offered())->toBeFalse();
    // An updater from before this never says.
    $this->artisan('panel:update-claim')->assertSuccessful();
    expect($offered())->toBeFalse();
    foreach (['tunnel', 'bind', 'settings', 'system', 'caddy'] as $why) {
        serverAsks($this->machine, $why);
        expect($offered())->toBeFalse();
    }
    $this->artisan('panel:update-claim', ['--machine' => (string) Str::uuid(), '--share' => 'ok'])->assertSuccessful();
    expect($offered())->toBeFalse();
    serverAsks($this->machine);
    expect($offered())->toBeTrue();
    // Nothing would pick it up once the updater has stopped.
    $this->travel(6)->minutes();
    expect($offered())->toBeFalse();
});

test('sharing them by hand on the server finishes what was asked for here', function () {
    serverAsks($this->machine);
    $this->actingAs($this->workspace->owner)->postJson($this->url.'/deploy', shareDeploy())->assertAccepted();
    serverAsks($this->machine, 'shared');

    expect(PanelPortShare::query()->sole()->status)->toBe('done');
    $this->travel(5)->seconds();
    $this->machine->forceFill(['last_seen_at' => now()])->save();
    $this->artisan('deploys:release-waiting')->assertSuccessful();
    expect(deploysSent())->toHaveCount(1);
});

test('a request nobody finishes is given up on', function (bool $claimed, int $minutes) {
    serverAsks($this->machine);
    $id = $this->actingAs($this->workspace->owner)->postJson($this->url.'/deploy', shareDeploy())->json('jobId');
    if ($claimed) {
        serverAsks($this->machine, 'ok', 'share');
    }
    $this->travel($minutes - 1)->minutes();
    $this->artisan('deploys:release-waiting');
    expect(DaemonJob::query()->findOrFail($id)->state)->toBe('queued');
    $this->travel(2)->minutes();
    $this->artisan('deploys:release-waiting');
    expect(DaemonJob::query()->findOrFail($id)->state)->toBe('failed')
        ->and(PanelPortShare::query()->sole()->status)->toBe('failed');
})->with([[false, 10], [true, 20]]);

test('an app that’s deployed already can be given its address the same way', function () {
    $job = ['type' => 'deploy', 'service' => 'status', 'repo' => 'https://github.com/acme/status', 'commit' => str_repeat('a', 40), 'port' => 3001, 'domains' => [], 'env' => [], 'files' => []];
    DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $this->machine->id, 'user_id' => $this->workspace->owner->id, 'kind' => 'deploy', 'service' => 'status', 'state' => 'succeeded', 'log' => [], 'command' => ['job' => $job]]);
    serverAsks($this->machine);

    $this->actingAs($this->workspace->owner)->postJson($this->url.'/apps/status/domain', ['domain' => 'status.acme.io'])
        ->assertUnprocessable()->assertJsonValidationErrors(['domain' => 'The ServerOS panel on this server']);
    $id = $this->postJson($this->url.'/apps/status/domain', ['domain' => 'status.acme.io', 'share_ports' => true])->assertAccepted()->json('jobId');
    expect(DaemonJob::query()->findOrFail($id)->only(['held', 'phase']))->toBe(['held' => true, 'phase' => 'sharing']);
});

test('an app can’t have an address the panel answers on', function (string $domain) {
    serverAsks($this->machine, 'shared');
    $this->workspace->forceFill(['slug' => 'acme'])->save();
    $this->actingAs($this->workspace->owner)->postJson(route('workspace.home', 'acme').'/machines/'.$this->machine->id.'/deploy', shareDeploy(extra: ['domain' => $domain]))
        ->assertUnprocessable()->assertJsonValidationErrors(['domain' => strtolower($domain).' is this ServerOS panel’s own address']);
})->with(['panel.acme.io', 'Panel.acme.io', 'its workspace’s old address' => 'acme.panel.acme.io']);

test('an app can have an address under the panel’s, which never gets the panel’s cookies', function () {
    serverAsks($this->machine, 'shared');
    $this->actingAs($this->workspace->owner)->postJson($this->url.'/deploy', shareDeploy(extra: ['domain' => 'blog.panel.acme.io']))->assertAccepted();
});

test('a panel on its server’s IP address gives apps a free address beside its own, not under it', function () {
    serverAsks($this->machine, 'shared');
    $this->machine->forceFill(['ip_address' => '203.0.114.7'])->save();
    $free = fn () => $this->actingAs($this->workspace->owner)->getJson($this->url.'/deploy/taken')->json('freeAddress');
    expect($free())->toBe('203-0-114-7.sslip.io');

    config(['app.domain' => '203-0-114-7.sslip.io']);
    expect($free())->toBe('203.0.114.7.sslip.io')
        ->and(PanelPorts::ownName($this->machine, '203-0-114-7.sslip.io'))->toBe('203-0-114-7.sslip.io')
        ->and(PanelPorts::ownName($this->machine, 'blog.203.0.114.7.sslip.io'))->toBeNull();
});

test('with workspaces on another name, apps stay clear of the one the sign-in is shared under', function () {
    serverAsks($this->machine, 'shared');
    config(['serveros.dashboard_domain' => 'cloud.acme.io', 'session.domain' => '.acme.io']);
    $this->actingAs($this->workspace->owner)->postJson($this->url.'/deploy', shareDeploy(extra: ['domain' => 'blog.acme.io']))
        ->assertUnprocessable()->assertJsonValidationErrors(['domain' => 'Addresses at and under acme.io are this ServerOS panel’s own']);
});

test('the panel’s own proxy says who a visitor is, and nobody else does', function () {
    $seen = function (string $from, array $headers) {
        $request = Request::create('http://panel.acme.io/', server: ['REMOTE_ADDR' => $from]);
        $request->headers->add($headers);
        (new TrustCloudflare)->handle($request, fn () => response(''));

        return [$request->ip(), $request->isSecure()];
    };
    $visitor = ['X-Forwarded-For' => '198.51.100.4', 'X-Forwarded-Proto' => 'https'];

    expect($seen('172.18.0.1', $visitor))->toBe(['172.18.0.1', false]);
    config(['serveros.front' => 'caddy']);
    expect($seen('172.18.0.1', $visitor))->toBe(['198.51.100.4', true])
        ->and($seen('198.51.100.9', $visitor))->toBe(['198.51.100.9', false])
        ->and($seen('172.18.0.1', ['X-Forwarded-For' => 'nonsense']))->toBe(['172.18.0.1', false])
        // Cloudflare in front of it, with its own word on who's asking.
        ->and($seen('172.18.0.1', ['X-Forwarded-For' => '104.16.0.1', 'X-Forwarded-Proto' => 'https', 'CF-Connecting-IP' => '198.51.100.7']))->toBe(['198.51.100.7', true]);
});

test('certificates are only answered for on the server itself, through its proxy too', function () {
    config(['serveros.front' => 'caddy']);
    $ask = fn (string $for) => $this->call('GET', '/api/internal/tls-check?domain=panel.acme.io', server: ['REMOTE_ADDR' => '172.18.0.1', 'HTTP_X_FORWARDED_FOR' => $for]);

    $ask('127.0.0.1')->assertOk();
    $ask('198.51.100.4')->assertNotFound();
});

test('nothing here applies to the hosted panel', function () {
    serverAsks($this->machine);
    config(['serveros.edition' => 'hosted']);
    expect(PanelPorts::runsOn($this->machine))->toBeFalse();
});
