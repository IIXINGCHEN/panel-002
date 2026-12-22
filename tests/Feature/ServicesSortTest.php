<?php

use App\Models\Machine;
use App\Models\ServiceGroup;
use App\Models\Workspace;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

// Sorting the Services tables is front-end only: the order is computed from the
// page props in the browser, so the rules are tested in node (tests/js/services-sort.test.mjs)
// and the props the tables sort on are checked here.
it('sorts services by name, status, usage, uptime and ports, with blank values last', function () {
    if ((new ExecutableFinder)->find('node') === null) {
        $this->markTestSkipped('Needs node.');
    }

    $process = new Process(['node', '--no-warnings', '--test', dirname(__DIR__).'/js/services-sort.test.mjs']);
    $process->setTimeout(120);
    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getOutput().$process->getErrorOutput());
});

test('the services page sends the values its table sorts on: name, status, ports, usage and groups', function () {
    $workspace = Workspace::factory()->create();
    $online = Machine::factory()->for($workspace)->create(['name' => 'alpha']);
    $online->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'facts' => ['memory_bytes' => 8 << 30],
        'service_labels' => ['container:serveros-shop-web-1' => 'Storefront'],
        'inventory' => ['services' => [
            ['key' => 'docker:abc123def456', 'name' => 'serveros-shop-web-1', 'app' => 'shop',
                'kind' => 'container', 'manager' => 'compose', 'status' => 'running', 'ports' => [443, 80],
                'confidence' => 90, 'details' => ['compose_project' => 'serveros-shop']],
        ]],
        'service_stats' => ['docker:abc123def456' => ['cpu' => 12.5, 'memUsed' => 1024, 'startedAt' => now()->subHour()->getTimestamp()]],
    ])->save();
    $offline = Machine::factory()->for($workspace)->create(['name' => 'beta']);
    $offline->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now()->subHour(),
        'inventory' => ['services' => [
            ['key' => 'systemd:nginx.service', 'name' => 'nginx', 'kind' => 'web_server', 'manager' => 'systemd',
                'status' => 'failed', 'ports' => [8080], 'confidence' => 90, 'details' => []],
        ]],
    ])->save();
    ServiceGroup::query()->forceCreate(['machine_id' => $online->id, 'name' => 'Shop', 'services' => ['docker:abc123def456']]);

    $this->actingAs($workspace->owner)->get($workspace->url().'/services')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/Services')
            // What the Service column sorts on: the shown label, not the container name.
            ->where('services.0.label', 'Storefront')
            ->where('services.0.app', 'shop')
            ->where('services.0.name', 'serveros-shop-web-1')
            // Status and Ports.
            ->where('services.0.status', 'running')
            ->where('services.0.ports', [443, 80])
            ->where('services.1.status', 'failed')
            ->where('services.1.ports', [8080])
            // CPU, Memory and Uptime come from the live stat; offline machines have none.
            ->where('services.0.stat.cpu', 12.5)
            ->where('services.0.stat.memUsed', 1024)
            ->where('services.0.stat.startedAt', fn ($at) => is_int($at) && $at > 0)
            ->where('services.1.stat', null)
            // Groups and machines are what keep stacks together and blank values last.
            ->where('groups.0.name', 'Shop')
            ->where('groups.0.machineId', $online->id)
            ->where('groups.0.services', ['docker:abc123def456'])
            ->where('machines.0.connection', 'online')
            ->where('machines.0.memoryBytes', 8 << 30)
            ->where('machines.1.connection', 'offline')
            ->where('machines.1.memoryBytes', null)
            ->etc());
});

test('a machine’s services tab sends the values its table sorts on: shown names, stats and groups', function () {
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'facts' => ['memory_bytes' => 8 << 30],
        'service_labels' => ['container:serveros-shop-web-1' => 'Storefront'],
        'inventory' => ['scanned_at' => now()->getTimestamp(), 'complete' => true, 'listeners' => [], 'services' => [
            ['key' => 'docker:aaa111111111', 'name' => 'serveros-shop-web-1', 'app' => 'shop',
                'kind' => 'container', 'manager' => 'compose', 'status' => 'running', 'ports' => [443, 80],
                'confidence' => 90, 'details' => ['compose_project' => 'serveros-shop']],
            ['key' => 'systemd:nginx.service', 'name' => 'nginx', 'kind' => 'web_server', 'manager' => 'systemd',
                'status' => 'failed', 'ports' => [8080], 'confidence' => 90, 'details' => []],
        ]],
        'service_stats' => [
            'docker:aaa111111111' => ['cpu' => 12.5, 'memUsed' => 1024, 'startedAt' => now()->subHour()->getTimestamp()],
            'systemd:nginx.service' => ['cpu' => null, 'memUsed' => null, 'startedAt' => null],
        ],
    ])->save();
    ServiceGroup::query()->forceCreate(['machine_id' => $machine->id, 'name' => 'Shop', 'services' => ['docker:aaa111111111']]);

    $this->actingAs($workspace->owner)->get($workspace->url().'/machines/'.$machine->id.'/services')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/MachineShow')
            // What the Service column sorts on: the shown label, not the container name.
            ->where('machine.inventory.services.0.label', 'Storefront')
            ->where('machine.inventory.services.0.name', 'serveros-shop-web-1')
            // Status and Ports.
            ->where('machine.inventory.services.0.status', 'running')
            ->where('machine.inventory.services.0.ports', [443, 80])
            ->where('machine.inventory.services.1.status', 'failed')
            ->where('machine.inventory.services.1.ports', [8080])
            // CPU, Memory and Uptime come from the live stat; a service without one has nulls.
            ->where('machine.serviceStats.docker:aaa111111111.cpu', 12.5)
            ->where('machine.serviceStats.docker:aaa111111111.memUsed', 1024)
            ->where('machine.serviceStats', fn ($stats) => ($stats['systemd:nginx.service']['cpu'] ?? null) === null
                && ($stats['systemd:nginx.service']['memUsed'] ?? null) === null
                && ($stats['systemd:nginx.service']['startedAt'] ?? null) === null)
            ->where('machine.connection', 'online')
            ->where('serviceGroups', [
                ['id' => ServiceGroup::query()->sole()->id, 'name' => 'Shop', 'services' => ['docker:aaa111111111'], 'iconUrl' => null],
            ])
            ->etc());
});
