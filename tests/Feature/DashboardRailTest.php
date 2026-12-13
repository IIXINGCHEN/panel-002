<?php

use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;

test('on the new dashboard, every page shows the workspace’s machines in the side bar by state', function () {
    $user = User::factory()->create(['dashboard_design' => 'new']);
    $workspace = Workspace::factory()->create();
    $workspace->members()->attach($user, ['role' => 'owner']);

    Machine::factory()->for($workspace)->create(['name' => 'a-online', 'uid' => 'one', 'last_seen_at' => now()]);
    Machine::factory()->for($workspace)->create(['name' => 'b-offline', 'uid' => 'two', 'last_seen_at' => now()->subHour()]);
    Machine::factory()->for($workspace)->create(['name' => 'c-restart', 'uid' => 'three', 'last_seen_at' => now(), 'reboot_required' => true]);
    Machine::factory()->for($workspace)->create(['name' => 'd-waiting', 'uid' => null]);
    Machine::factory()->create(['name' => 'someone-else']);

    $this->actingAs($user)
        ->get($workspace->url().'/settings/appearance')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('rail.more', 0)
            ->where('rail.machines', fn ($machines) => collect($machines)->map(fn ($machine) => [$machine['name'], $machine['state']])->all() === [
                ['a-online', 'online'],
                ['b-offline', 'offline'],
                ['c-restart', 'restart'],
                ['d-waiting', 'waiting'],
            ]));
});

test('the classic dashboard doesn’t load the side bar', function () {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $workspace->members()->attach($user, ['role' => 'owner']);
    Machine::factory()->for($workspace)->create();

    $this->actingAs($user)
        ->get($workspace->url().'/settings/appearance')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('rail', null));
});
