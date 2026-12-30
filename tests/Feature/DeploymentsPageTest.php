<?php

use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/** @param  array<string, mixed>  $attributes */
function deploymentJob(Machine $machine, string $kind, string $service, $at, array $attributes = []): DaemonJob
{
    $job = DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'user_id' => $machine->workspace->owner_id,
        'kind' => $kind,
        'service' => $service,
        'state' => 'succeeded',
        'command' => ['job' => ['type' => $kind, 'service' => $service, 'repo' => 'https://github.com/acme/'.$service, 'commit' => str_repeat('a', 40)]],
        ...$attributes,
    ]);
    $job->forceFill(['created_at' => $at, 'updated_at' => $at])->save();

    return $job;
}

test('a member sees every deploy and rollback in the workspace, newest first', function () {
    $workspace = Workspace::factory()->create();
    $web = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $web->forceFill(['service_labels' => ['app:shop' => 'Shop front']])->save();
    $db = Machine::factory()->for($workspace)->create(['name' => 'web-2']);

    $first = deploymentJob($web, 'deploy', 'shop', now()->subDay(), ['finished_at' => now()->subDay()->addSeconds(90)]);
    $failed = deploymentJob($db, 'deploy', 'blog', now()->subHours(2), ['state' => 'failed', 'error' => ['message' => 'Build failed']]);
    $rollback = deploymentJob($web, 'rollback', 'shop', now()->subHour(), ['result' => ['commit' => str_repeat('b', 40)]]);

    $member = User::factory()->create(['name' => 'Sam Lee']);
    $workspace->members()->attach($member, ['role' => 'member']);

    $this->actingAs($member)->get($workspace->url('/deployments'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/Deployments')
            ->where('workspace.slug', $workspace->slug)
            ->where('limit', 100)
            ->has('deploys', 3)
            ->where('deploys.0.id', $rollback->id)
            ->where('deploys.0.kind', 'rollback')
            ->where('deploys.0.service', 'shop')
            ->where('deploys.0.name', 'Shop front')
            ->where('deploys.0.machine', ['id' => $web->id, 'name' => 'web-1'])
            ->where('deploys.0.commit', str_repeat('b', 40))
            ->where('deploys.0.by', $workspace->owner->name)
            ->where('deploys.1.id', $failed->id)
            ->where('deploys.1.state', 'failed')
            ->where('deploys.1.message', 'Build failed')
            ->where('deploys.1.name', 'blog')
            ->where('deploys.1.machine', ['id' => $db->id, 'name' => 'web-2'])
            ->where('deploys.2.id', $first->id)
            ->where('deploys.2.kind', 'deploy')
            ->where('deploys.2.durationSecs', 90)
            ->missing('deploys.0.command'));

    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    $this->actingAs($viewer)->get($workspace->url('/deployments'))->assertOk();
});

test('other kinds of jobs and other workspaces’ deploys are left out', function () {
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $mine = deploymentJob($machine, 'deploy', 'shop', now()->subMinute());
    deploymentJob($machine, 'service_action', 'docker:shop', now());
    deploymentJob($machine, 'scale', 'shop', now());
    deploymentJob($machine, 'service_exec', 'docker:shop', now());

    $other = Workspace::factory()->create();
    $theirs = Machine::factory()->for($other)->create(['name' => 'theirs-1']);
    deploymentJob($theirs, 'deploy', 'secret', now());
    deploymentJob($theirs, 'rollback', 'secret', now());

    $this->actingAs($workspace->owner)->get($workspace->url('/deployments'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/Deployments')
            ->has('deploys', 1)
            ->where('deploys.0.id', $mine->id));

    $this->actingAs($workspace->owner)->get($other->url('/deployments'))->assertForbidden();
});

test('a deploy says which is live, where its app and commit are, and why it failed', function () {
    config(['daemon.commands_enabled' => true]);
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1', 'uid' => 'uid-1', 'last_seen_at' => now(), 'disconnected_at' => null]);
    $machine->forceFill(['inventory' => ['services' => [
        ['key' => 'docker:shop', 'name' => 'serveros-shop-'.str_repeat('a', 12), 'kind' => 'app', 'status' => 'running', 'ports' => [], 'details' => ['image' => 'shop:latest']],
    ]]])->save();
    $command = fn (string $repo) => ['command' => ['job' => ['type' => 'deploy', 'service' => 'shop', 'repo' => $repo, 'branch' => 'main', 'commit' => str_repeat('a', 40)]]];

    deploymentJob($machine, 'deploy', 'shop', now()->subHours(2), $command('https://github.com/acme/shop.git'));
    deploymentJob($machine, 'deploy', 'shop', now()->subHour(), $command('https://someone:hunter2@github.com/acme/shop.git'));
    deploymentJob($machine, 'deploy', 'blog', now(), ['state' => 'failed', 'log' => ['Step 1', 'npm error: something nobody knows', 'Step 2', 'Error response from daemon: No such container: serveros-blog'], 'error' => ['message' => 'docker build exited 1']]);

    $this->actingAs($workspace->owner)->get($workspace->url('/deployments'))
        ->assertDontSee('hunter2')
        ->assertInertia(fn (Assert $page) => $page
            ->where('machines.0', ['id' => $machine->id, 'name' => 'web-1', 'connection' => 'online'])
            ->has('templates')
            ->where('deploys.0.live', false)
            ->where('deploys.0.keyLine', 'npm error: something nobody knows')
            ->where('deploys.0.serviceKey', 'app:blog')
            ->where('deploys.1.live', true)
            ->where('deploys.1.keyLine', null)
            ->where('deploys.1.serviceKey', 'app:shop')
            ->where('deploys.1.fromGit', true)
            ->where('deploys.1.repo', 'acme/shop')
            ->where('deploys.1.branch', 'main')
            ->where('deploys.1.commitUrl', 'https://github.com/acme/shop/commit/'.str_repeat('a', 40))
            ->where('deploys.2.live', false));

    // Nothing is known to be running on a machine that is away.
    $machine->forceFill(['disconnected_at' => now()])->save();
    $this->actingAs($workspace->owner)->get($workspace->url('/deployments'))
        ->assertInertia(fn (Assert $page) => $page->where('deploys.1.live', false));
});

test('a removed app’s deploys stay listed without a page to open', function () {
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();
    $job = deploymentJob($machine, 'deploy', 'old', now()->subHour(), ['state' => 'failed']);
    $machine->forceFill(['app_settings' => ['old' => ['removed_after' => $job->getRawOriginal('created_at')]]])->save();

    $this->actingAs($workspace->owner)->get($workspace->url('/deployments'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('deploys.0.removed', true)
            ->where('deploys.0.serviceKey', null));
});

test('an empty workspace gets an empty list', function () {
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)->get($workspace->url('/deployments'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/Deployments')
            ->has('deploys', 0));
});

test('guests are sent to sign in', function () {
    $workspace = Workspace::factory()->create();

    $this->get($workspace->url('/deployments'))->assertRedirect(rtrim((string) config('app.url'), '/').'/login');
});

test('home shows the five latest workspace deploys to viewers', function () {
    $workspace = Workspace::factory()->create();
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    $web = Machine::factory()->for($workspace)->create(['name' => 'web']);
    $web->forceFill(['service_labels' => ['app:shop' => 'Shop front']])->save();
    $api = Machine::factory()->for($workspace)->create();

    deploymentJob($web, 'deploy', 'old', now()->subDays(2));
    deploymentJob($web, 'deploy', 'shop', now()->subMinute(), ['state' => 'running']);
    deploymentJob($api, 'deploy', 'api', now()->subMinutes(2), ['state' => 'failed', 'trigger' => 'push', 'user_id' => null]);
    deploymentJob($web, 'rollback', 'shop', now()->subMinutes(3));
    deploymentJob($api, 'deploy', 'api', now()->subMinutes(4), ['state' => 'timed_out']);
    deploymentJob($web, 'deploy', 'shop', now()->subDay(), ['state' => 'running']);
    deploymentJob($web, 'service_action', 'shop', now());
    deploymentJob(Machine::factory()->create(), 'deploy', 'private', now());

    $this->actingAs($viewer)->get($workspace->url('/'))->assertInertia(fn (Assert $page) => $page
        ->has('recentDeploys', 5)
        ->where('recentDeploys.0.name', 'Shop front')
        ->where('recentDeploys.0.machine', 'web')
        ->where('recentDeploys.0.machineId', $web->id)
        ->where('recentDeploys.0.serviceKey', 'app:shop')
        ->where('recentDeploys.0.state', 'running')
        ->where('recentDeploys.0.by', $workspace->owner->name)
        ->missing('recentDeploys.0.command')
        ->where('recentDeploys.1.name', 'api')
        ->where('recentDeploys.1.state', 'failed')
        ->where('recentDeploys.1.trigger', 'push')
        ->where('recentDeploys.1.by', null)
        ->where('recentDeploys.2.kind', 'rollback')
        ->where('recentDeploys.2.state', 'succeeded')
        ->where('recentDeploys.3.state', 'timed_out')
        ->where('recentDeploys.4.state', 'stale'));
});

test('home has no recent deploys when only hosted machines have deployed', function () {
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();
    $hosted = Machine::factory()->for($workspace)->create(['hosted_by' => 'serveros-agents']);
    deploymentJob($hosted, 'deploy', 'private', now());
    deploymentJob($machine, 'serverless_build', 'build', now(), ['service' => null]);

    $this->actingAs($workspace->owner)->get($workspace->url('/'))
        ->assertInertia(fn (Assert $page) => $page->where('recentDeploys', []));
});

test('home targets the running Compose container for a rollback', function () {
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();
    $machine->forceFill(['inventory' => ['services' => [[
        'key' => 'docker:abc123', 'name' => 'serveros-shop-web-1', 'kind' => 'app',
        'manager' => 'compose', 'status' => 'running', 'ports' => [],
        'details' => ['compose_project' => 'serveros-shop'],
    ]]]])->save();
    deploymentJob($machine, 'deploy', 'shop', now()->subHour());
    deploymentJob($machine, 'rollback', 'shop', now(), ['command' => ['job' => ['type' => 'rollback']]]);

    $this->actingAs($workspace->owner)->get($workspace->url('/'))->assertInertia(fn (Assert $page) => $page
        ->where('recentDeploys.0.serviceKey', 'docker:abc123')
        ->where('recentDeploys.1.serviceKey', 'docker:abc123'));
});

test('home keeps removed apps and marketplace stacks without links', function () {
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();
    $removed = deploymentJob($machine, 'deploy', 'old', now()->subHour(), ['state' => 'failed']);
    $machine->forceFill(['app_settings' => ['old' => ['removed_after' => $removed->getRawOriginal('created_at')]]])->save();
    deploymentJob($machine, 'deploy', 'db', now(), ['command' => ['job' => ['compose_file' => 'compose.yaml']]]);

    $this->actingAs($workspace->owner)->get($workspace->url('/'))->assertInertia(fn (Assert $page) => $page
        ->has('recentDeploys', 2)
        ->where('recentDeploys.0.serviceKey', null)
        ->where('recentDeploys.1.serviceKey', null));
});

test('home includes waiting and build progress for deploy badges', function () {
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();
    deploymentJob($machine, 'deploy', 'shop', now()->subMinute(), ['state' => 'running', 'phase' => 'build', 'progress' => 42]);
    deploymentJob($machine, 'deploy', 'shop', now(), ['state' => 'queued', 'trigger' => 'push', 'held' => true, 'phase' => 'waiting']);

    $this->actingAs($workspace->owner)->get($workspace->url('/'))->assertInertia(fn (Assert $page) => $page
        ->where('recentDeploys.0.phase', 'waiting')
        ->where('recentDeploys.1.phase', 'build')
        ->where('recentDeploys.1.progress', 42));
});

test('a failed deploy can be marked as done and put back', function () {
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();
    $failed = deploymentJob($machine, 'deploy', 'shop', now()->subDay(), ['state' => 'failed', 'error' => ['message' => 'Build failed']]);
    $worked = deploymentJob($machine, 'deploy', 'blog', now()->subDays(2));
    $theirs = deploymentJob(Machine::factory()->create(), 'deploy', 'shop', now()->subDay(), ['state' => 'failed']);
    $reported = $failed->fresh()->updated_at;

    $this->actingAs($workspace->owner);
    $this->post($workspace->url('/deployments/dismiss'), ['ids' => [$failed->id, $worked->id, $theirs->id], 'done' => true])->assertRedirect();

    expect($failed->fresh()->dismissed_at)->not->toBeNull()
        ->and($failed->fresh()->updated_at->equalTo($reported))->toBeTrue()
        ->and($worked->fresh()->dismissed_at)->toBeNull()
        ->and($theirs->fresh()->dismissed_at)->toBeNull()
        ->and(Activity::query()->where('action', 'deploy.dismiss')->sole()->subject)->toBe('shop');

    $this->get($workspace->url('/deployments'))->assertInertia(fn (Assert $page) => $page
        ->has('deploys', 2)
        ->where('deploys.0.state', 'failed')
        ->where('deploys.0.dismissed', true)
        ->where('deploys.1.dismissed', false));

    $this->post($workspace->url('/deployments/dismiss'), ['ids' => [$failed->id], 'done' => false])->assertRedirect();
    expect($failed->fresh()->dismissed_at)->toBeNull();
});

test('only people who manage machines can mark a failed deploy as done', function () {
    $workspace = Workspace::factory()->create();
    $failed = deploymentJob(Machine::factory()->for($workspace)->create(), 'deploy', 'shop', now(), ['state' => 'failed']);
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);

    $this->actingAs($viewer)->post($workspace->url('/deployments/dismiss'), ['ids' => [$failed->id], 'done' => true])->assertForbidden();
    expect($failed->fresh()->dismissed_at)->toBeNull();
});

test('a deploy says what it’s made from, so its steps can be the right ones', function () {
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();
    $made = fn (string $service, array $spec, $at) => deploymentJob($machine, 'deploy', $service, $at, ['command' => ['job' => ['service' => $service, ...$spec]]]);
    $made('kuma', ['repo' => '', 'compose_file' => 'compose.yaml'], now());
    $made('stack', ['repo' => 'https://github.com/acme/stack', 'compose_file' => 'compose.yaml'], now()->subMinute());
    $made('nginx', ['build' => ['image' => 'nginx:1.29']], now()->subMinutes(2));
    $made('shop', ['repo' => 'https://github.com/acme/shop'], now()->subMinutes(3));

    $this->actingAs($workspace->owner)->get($workspace->url('/deployments'))->assertInertia(fn (Assert $page) => $page
        ->where('deploys.0.source', 'template')
        ->where('deploys.1.source', 'compose')
        ->where('deploys.2.source', 'image')
        ->where('deploys.3.source', 'code'));
    $this->get($workspace->url("/machines/{$machine->id}"))->assertInertia(fn (Assert $page) => $page
        ->where('jobs.0.source', 'template'));
});
