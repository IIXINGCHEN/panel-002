<?php

use App\Enums\Plan;
use App\Models\Integration;
use App\Models\IntegrationOperation;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Integrations\Servers\CloudServers;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeHetzner;

test('Resize is offered for a machine on a cloud server, and not for one added by hand', function () {
    FakeHetzner::install()->server(42, 'web-1', '198.51.100.7');
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $cloud = Machine::factory()->for($workspace)->create(['name' => 'web-1', 'ip_address' => '198.51.100.7']);
    $byHand = Machine::factory()->for($workspace)->create(['name' => 'rack-1', 'ip_address' => '198.51.100.20']);
    $integration = $workspace->integrations()->create([
        'provider' => 'hetzner',
        'label' => 'Acme prod',
        'credentials' => ['token' => FakeHetzner::TOKEN],
        'fingerprint' => Integration::fingerprintOf('hetzner', ['token' => FakeHetzner::TOKEN]),
        'meta' => ['servers' => 0],
        'status' => Integration::CONNECTED,
        'last_checked_at' => now(),
    ]);
    app(CloudServers::class)->sync($integration);

    $this->actingAs($workspace->owner)->get($workspace->url("/machines/{$cloud->id}"))
        ->assertInertia(fn (Assert $page) => $page->where('cloudServer.can', fn ($can) => collect($can)->contains('resize')));
    $this->actingAs($workspace->owner)->get($workspace->url("/machines/{$byHand->id}"))
        ->assertInertia(fn (Assert $page) => $page->where('cloudServer', null));

    // The Usage card's button follows that same flag.
    expect(file_get_contents(resource_path('js/components/machines/MachineOverview.vue')))
        ->toMatch('/<button\s+v-if="cloudServer\?\.can\.includes\(\'resize\'\)"[^>]*@click="emit\(\'server\', \'resize\'\)"/');

    $this->actingAs($workspace->owner)->getJson($workspace->url("/machines/{$byHand->id}/server/types"))->assertNotFound();
    $this->actingAs($workspace->owner)->postJson($workspace->url("/machines/{$byHand->id}/server/resize"), ['type' => 'cx32'])->assertNotFound();
    expect(IntegrationOperation::query()->count())->toBe(0);
});
