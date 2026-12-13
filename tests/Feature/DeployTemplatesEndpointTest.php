<?php

use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;

test('the deploy templates for a machine load for someone who can deploy', function () {
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();

    $this->actingAs($workspace->owner)
        ->getJson($workspace->url().'/machines/'.$machine->id.'/deploy/templates')
        ->assertOk()
        ->assertJsonStructure(['templates']);
});

test('a viewer can’t load them, and nobody can for another workspace’s machine', function () {
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    $elsewhere = Machine::factory()->create();

    $this->actingAs($viewer)
        ->getJson($workspace->url().'/machines/'.$machine->id.'/deploy/templates')
        ->assertForbidden();

    $this->actingAs($workspace->owner)
        ->getJson($workspace->url().'/machines/'.$elsewhere->id.'/deploy/templates')
        ->assertNotFound();
});
