<?php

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
