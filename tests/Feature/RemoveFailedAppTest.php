<?php

use App\Enums\Plan;
use App\Mcp\Tools\DeployTools;
use App\Mcp\Tools\ServiceTools;
use App\Models\AppScalingEvent;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Deploys\AppDeploys;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/** @return array{0: Workspace, 1: Machine, 2: string} an app whose only deploy failed, and its actions address */
function neverRanApp(string $state = 'failed'): array
{
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202), '*' => Http::response(null, 404)]);

    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $machine->forceFill([
        'uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => '0.1.1-pre.58',
        'inventory' => ['services' => []],
        'app_settings' => ['shop' => ['branch' => 'main', 'snapshot_before' => false]],
    ])->save();

    DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'shop',
        'state' => $state, 'phase' => 'health', 'finished_at' => $state === 'failed' ? now()->subMinute() : null,
        'created_at' => now()->subMinutes(2),
        'error' => $state === 'failed' ? ['phase' => 'health', 'message' => 'the health check failed: nothing is accepting connections on port 3000'] : null,
        'command' => ['timeout_secs' => 1800, 'job' => [
            'type' => 'deploy', 'service' => 'shop', 'repo' => 'https://github.com/acme/shop', 'commit' => str_repeat('a', 40),
            'dockerfile' => 'Dockerfile', 'files' => [], 'domains' => [], 'port' => 3000, 'env' => [],
            'health' => ['path' => '/', 'expected_status' => 200, 'timeout_secs' => 30, 'retries' => 5],
        ]],
    ]);

    return [$workspace, $machine, $workspace->url()."/machines/{$machine->id}/services/app:shop/actions"];
}

test('an app that never ran can be removed from its page, and its page and settings go', function () {
    [$workspace, $machine, $actions] = neverRanApp();
    $this->withoutVite();
    AppScalingEvent::query()->create(['machine_id' => $machine->id, 'service' => 'shop', 'action' => 'hold', 'from_replicas' => 1, 'to_replicas' => 1, 'reason' => 'Holding steady.']);
    $page = $workspace->url()."/machines/{$machine->id}/services/app:shop";

    $this->actingAs($workspace->owner)->get($page)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('service.missing', true)->where('removable', true));

    $this->actingAs($workspace->owner)->postJson($actions, ['action' => 'remove', 'confirm' => 'wrong'])->assertStatus(422);
    $this->actingAs($workspace->owner)->postJson($actions, ['action' => 'remove', 'confirm' => 'shop'])
        ->assertOk()
        ->assertJson(['removed' => true]);

    // Nothing was sent to the machine: there's nothing of it there.
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/commands'));
    $machine->refresh();
    expect(AppDeploys::current($machine, 'shop'))->toBeNull()
        ->and(AppDeploys::spec($machine, 'shop'))->toBeNull()
        ->and(array_keys($machine->app_settings['shop']))->toBe(['removed_after'])
        ->and(AppScalingEvent::query()->where('service', 'shop')->exists())->toBeFalse();
    $this->actingAs($workspace->owner)->get($page)->assertNotFound();
});

test('deploying the same name again after removing it starts fresh', function () {
    [$workspace, $machine, $actions] = neverRanApp();
    $this->actingAs($workspace->owner)->postJson($actions, ['action' => 'remove', 'confirm' => 'shop'])->assertOk();

    $this->travel(5)->seconds();
    $again = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'shop',
        'state' => 'queued', 'command' => ['timeout_secs' => 1800, 'job' => ['type' => 'deploy', 'service' => 'shop', 'repo' => 'https://github.com/acme/shop', 'commit' => str_repeat('b', 40)]],
    ]);

    expect(AppDeploys::current($machine->refresh(), 'shop')?->id)->toBe($again->id);
});

test('an app that never ran can’t be removed while its first deploy is still going', function () {
    [$workspace, $machine, $actions] = neverRanApp('running');

    $this->actingAs($workspace->owner)->postJson($actions, ['action' => 'remove', 'confirm' => 'shop'])
        ->assertStatus(409)
        ->assertJsonPath('error', 'It’s deploying now. Cancel the deploy, or wait for it to finish, then remove it.');
    expect(AppDeploys::current($machine->refresh(), 'shop'))->not->toBeNull();
});

test('remove_service removes an app that never ran by its name, after a confirm', function () {
    config()->set('mcp.groups', [ServiceTools::class, DeployTools::class]);
    [$workspace, $machine] = neverRanApp();
    $key = mcpKey($workspace);

    $unconfirmed = mcpCall($workspace, $key, 'remove_service', ['machine' => 'web-1', 'service' => 'shop', 'confirm' => 'nope']);
    expect($unconfirmed['error'])->toBeTrue()
        ->and(AppDeploys::current($machine->refresh(), 'shop'))->not->toBeNull();

    $removed = mcpCall($workspace, $key, 'remove_service', ['machine' => 'web-1', 'service' => 'app:shop', 'confirm' => 'shop']);
    expect($removed['error'])->toBeFalse()
        ->and($removed['data']['removed'])->toBeTrue()
        ->and(AppDeploys::current($machine->refresh(), 'shop'))->toBeNull();
});

test('an app refused and removed within the same second stays removed', function () {
    [$workspace, $machine, $actions] = neverRanApp();
    $this->freezeTime();
    DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'shop',
        'state' => 'refused', 'created_at' => now()->setMicrosecond(900000), 'finished_at' => now(),
        'command' => ['timeout_secs' => 1800, 'job' => ['type' => 'deploy', 'service' => 'shop', 'repo' => 'https://github.com/acme/shop', 'commit' => str_repeat('c', 40)]],
    ]);
    $this->travelTo(now()->setMicrosecond(100000));

    $this->actingAs($workspace->owner)->postJson($actions, ['action' => 'remove', 'confirm' => 'shop'])->assertOk();

    expect(AppDeploys::current($machine->refresh(), 'shop'))->toBeNull();
});

test('removing an app that never ran cancels push deploys held for it, so none starts later', function () {
    [$workspace, $machine, $actions] = neverRanApp();
    $held = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'shop',
        'state' => 'queued', 'held' => true, 'trigger' => 'push',
        'command' => ['timeout_secs' => 1800, 'job' => ['type' => 'deploy', 'service' => 'shop', 'repo' => 'https://github.com/acme/shop', 'commit' => str_repeat('d', 40)]],
    ]);

    $this->actingAs($workspace->owner)->postJson($actions, ['action' => 'remove', 'confirm' => 'shop'])->assertOk();

    expect($held->refresh()->state)->toBe('cancelled')
        ->and($held->held)->toBeFalse()
        ->and(AppDeploys::current($machine->refresh(), 'shop'))->toBeNull();
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/commands'));
});

test('an app that never ran can be removed while its machine is offline', function () {
    [$workspace, $machine, $actions] = neverRanApp();
    $machine->forceFill(['last_seen_at' => now()->subDay()])->save();

    $this->actingAs($workspace->owner)->postJson($actions, ['action' => 'remove', 'confirm' => 'shop'])->assertOk();

    expect(AppDeploys::current($machine->refresh(), 'shop'))->toBeNull();
});

test('a failed first deploy leads to its app’s page, and leaves the lists once the app is removed', function () {
    [$workspace, $machine, $actions] = neverRanApp();
    $this->withoutVite();
    $machinePage = $workspace->url()."/machines/{$machine->id}";
    $servicesPage = $workspace->url().'/services';

    $this->actingAs($workspace->owner)->get($machinePage)
        ->assertInertia(fn (Assert $page) => $page->where('jobs.0.service', 'shop')->where('jobs.0.appPage', true)->where('jobs.0.removed', false));
    $this->get($servicesPage)->assertInertia(fn (Assert $page) => $page->where('deploys.0.service', 'shop')->where('deploys.0.removed', false));

    $this->postJson($actions, ['action' => 'remove', 'confirm' => 'shop'])->assertOk();

    $this->get($machinePage)->assertInertia(fn (Assert $page) => $page->where('jobs.0.appPage', false)->where('jobs.0.removed', true));
    $this->get($servicesPage)->assertInertia(fn (Assert $page) => $page->where('deploys.0.removed', true));
});

test('a failed template deploy has no app page to lead to', function () {
    [$workspace, $machine] = neverRanApp();
    $this->withoutVite();
    $job = DaemonJob::query()->sole();
    $command = $job->command;
    unset($command['job']['repo']);
    $job->forceFill(['command' => $command])->save();

    $this->actingAs($workspace->owner)->get($workspace->url()."/machines/{$machine->id}")
        ->assertInertia(fn (Assert $page) => $page->where('jobs.0.appPage', false)->where('jobs.0.removed', false));
});
