<?php

use App\Models\Machine;
use App\Models\Workspace;
use Inertia\Testing\AssertableInertia as Assert;

function infraService(string $key, string $status, array $extra = []): array
{
    return ['key' => $key, 'name' => $key, 'kind' => 'app', 'manager' => 'docker', 'status' => $status, 'ports' => [], ...$extra];
}

test('on the new dashboard, Home lists every machine with the services on it, problems first, and what is failing', function () {
    $workspace = Workspace::factory()->create();
    $workspace->owner->forceFill(['dashboard_design' => 'new'])->save();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1', 'provider' => 'Hetzner', 'region' => 'Falkenstein']);
    $machine->forceFill(['inventory' => ['scanned_at' => 1, 'complete' => true, 'listeners' => [], 'services' => [
        infraService('docker:web', 'running'),
        infraService('docker:db', 'failed', ['details' => ['image' => 'postgres:17']]),
    ]]])->save();
    Machine::factory()->for($workspace)->create(['name' => 'web-2']);
    Machine::factory()->create(['name' => 'someone-else']);

    $this->actingAs($workspace->owner)->get($workspace->url().'/')->assertInertia(fn (Assert $page) => $page
        ->where('infra.more', 0)
        ->where('infra.machines.0.name', 'web-1')
        ->where('infra.machines.0.provider', 'Hetzner')
        ->where('infra.machines.0.region', 'Falkenstein')
        ->where('infra.machines.0.services.0.name', 'docker:db')
        ->where('infra.machines.0.services.0.logo', 'postgres:17')
        ->where('infra.machines.0.services.1.name', 'docker:web')
        ->where('infra.machines.0.total', 2)
        ->where('infra.machines.0.running', 1)
        ->where('infra.machines.0.failing', 1)
        ->where('infra.machines.0.securityUpdates', 0)
        ->where('infra.machines.1.name', 'web-2')
        ->count('infra.machines', 2));
});

test('the classic dashboard doesn’t load the machines and services for Home', function () {
    $workspace = Workspace::factory()->create();
    Machine::factory()->for($workspace)->create();

    $this->actingAs($workspace->owner)->get($workspace->url().'/')->assertInertia(fn (Assert $page) => $page
        ->where('infra', null));
});
