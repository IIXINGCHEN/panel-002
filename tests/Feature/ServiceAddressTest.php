<?php

use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\Workspace;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
});

/** @return array{0: Workspace, 1: Machine, 2: string} */
function addressMachine(array $listeners = []): array
{
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1', 'ip_address' => '203.0.113.7']);
    $machine->forceFill([
        'uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => '0.1.1-pre.60',
        'facts' => ['docker_version' => '27.0.1'], 'inventory' => ['listeners' => $listeners, 'services' => []],
    ])->save();

    return [$workspace, $machine, $workspace->url('/machines/'.$machine->id)];
}

/** Deploys a template through the panel, and has it running. */
function runTemplate(Workspace $workspace, Machine $machine, string $url, string $template, string $service, int $port, array $input = []): DaemonJob
{
    $id = test()->actingAs($workspace->owner)->postJson($url.'/deploy', ['template' => $template, 'service' => $service, ...$input])
        ->assertAccepted()->json('jobId');
    $job = DaemonJob::query()->findOrFail($id);
    $job->update(['state' => 'succeeded', 'created_at' => now()->subMinute()]);
    $machine->forceFill(['inventory' => ['listeners' => [], 'services' => [[
        'key' => "docker:{$service}", 'name' => "serveros-{$service}-{$service}-1", 'kind' => 'container', 'manager' => 'compose', 'status' => 'running',
        'ports' => [$port], 'details' => ['managed' => 'true', 'compose_project' => "serveros-{$service}"],
    ]]]])->save();

    return $job;
}

/** @return array<string, mixed> */
function sentAddressJob(): array
{
    return collect(Http::recorded())
        ->filter(fn (array $pair) => str_ends_with($pair[0]->url(), '/commands'))
        ->map(fn (array $pair) => json_decode($pair[0]->body(), true)['command']['job'])
        ->last();
}

test('a ready-made service gets a free address only when it is asked for', function () {
    [$workspace, , $url] = addressMachine();
    $this->actingAs($workspace->owner);

    $this->postJson($url.'/deploy', ['template' => 'uptime-kuma', 'service' => 'status', 'free_address' => true])
        ->assertAccepted()->assertJsonPath('url', 'https://status.203-0-113-7.sslip.io');
    expect(sentAddressJob()['domains'])->toBe(['status.203-0-113-7.sslip.io']);

    $this->postJson($url.'/deploy', ['template' => 'uptime-kuma', 'service' => 'quiet'])
        ->assertAccepted()->assertJsonPath('url', null);
    expect(sentAddressJob()['domains'])->toBe([]);

    $this->postJson($url.'/deploy', ['template' => 'postgres', 'service' => 'db', 'free_address' => true])->assertAccepted();
    expect(sentAddressJob()['domains'])->toBe([]);
});

test('the deploy dialog is told when something else holds the web ports', function () {
    [$workspace, , $url] = addressMachine();
    $this->actingAs($workspace->owner)->getJson($url.'/deploy/taken')->assertOk()->assertJson(['canServeDomain' => true]);

    [$workspace, , $url] = addressMachine([['port' => 443, 'exe' => '/usr/bin/haproxy']]);
    $this->actingAs($workspace->owner)->getJson($url.'/deploy/taken')->assertOk()->assertJson(['canServeDomain' => false]);
});

test('a ready-made service’s page says where it answers', function () {
    [$workspace, $machine, $url] = addressMachine();
    $job = runTemplate($workspace, $machine, $url, 'uptime-kuma', 'status', 3001, ['domain' => 'status.acme.io']);

    $this->get($url.'/services/docker:status')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('address.url', 'https://status.acme.io')
        ->where('address.stack', true)
        ->where('address.canMove', true)
        ->where('address.tunnel', null)
        ->loadDeferredProps(fn (Assert $reload) => $reload->where('deployHistory.0.id', $job->id)->etc()));

    $this->getJson($url.'/apps/status/jobs/'.$job->id)->assertOk()->assertJsonPath('id', $job->id);
    $this->getJson($url.'/apps/other/jobs/'.$job->id)->assertNotFound();
});

test('a ready-made service with no address can be given one, and its settings follow', function () {
    [$workspace, $machine, $url] = addressMachine();
    $job = runTemplate($workspace, $machine, $url, 'uptime-kuma', 'status', 3001);
    $spec = $job->command['job'];
    $job->update(['command' => [...$job->command, 'job' => [...$spec, 'env' => [...$spec['env'], 'APP_URL' => 'http://203.0.113.7:3001', 'APP_HOST' => '203.0.113.7:3001', 'OTHER' => 'http://203.0.113.7:30010']]]]);

    $this->get($url.'/services/docker:status')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('address.url', null)
        ->where('address.free', 'status.203-0-113-7.sslip.io')
        ->where('address.tunnel', 'ssh -N -L 3001:127.0.0.1:3001 root@203.0.113.7'));

    $this->postJson($url.'/apps/status/domain', ['domain' => 'status.203-0-113-7.sslip.io'])->assertAccepted();

    $sent = sentAddressJob();
    expect($sent['domains'])->toBe(['status.203-0-113-7.sslip.io'])
        ->and($sent['files'])->toBe($spec['files'])
        ->and($sent['port'])->toBe(3001)
        ->and($sent['env']['APP_URL'])->toBe('https://status.203-0-113-7.sslip.io')
        ->and($sent['env']['APP_HOST'])->toBe('status.203-0-113-7.sslip.io')
        ->and($sent['env']['OTHER'])->toBe('http://203.0.113.7:30010');
});

test('a database has no address to open or to give', function () {
    [$workspace, $machine, $url] = addressMachine();
    runTemplate($workspace, $machine, $url, 'postgres', 'db', 5432);

    $this->get($url.'/services/docker:db')->assertOk()->assertInertia(fn (Assert $page) => $page->where('address', null));
    $this->postJson($url.'/apps/db/domain', ['domain' => 'db.acme.io'])->assertNotFound();
});
