<?php

use App\Models\Machine;
use App\Models\Workspace;
use Inertia\Testing\AssertableInertia as Assert;

function pushTestWorkspace(): Workspace
{
    $workspace = Workspace::factory()->create(['name' => 'Acme']);
    $workspace->owner->forceFill(['dashboard_design' => 'new'])->save();

    return $workspace;
}

test('with the phone layout on, Settings › Profile has sample phone alerts about the workspace’s own machines, opening its own pages', function () {
    config(['serveros.mobile' => true]);
    $workspace = pushTestWorkspace();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-01']);
    $machinePath = parse_url($workspace->url('/machines/'.$machine->id), PHP_URL_PATH);

    $this->actingAs($workspace->owner)->get($workspace->url('/settings/profile'))
        ->assertInertia(fn (Assert $page) => $page
            ->count('pushTests', 5)
            ->where('pushTests.0.key', 'offline')
            ->where('pushTests.0.message.title', 'Machine offline')
            ->where('pushTests.0.message.body', 'web-01 in Acme stopped reporting 5 minutes ago.')
            ->where('pushTests.0.message.path', $machinePath)
            ->where('pushTests.0.message.thread', 'machine:'.$machine->id)
            ->where('pushTests.2.message.path', parse_url($workspace->url('/backups'), PHP_URL_PATH))
            ->where('pushTests.4.message.path', parse_url($workspace->url('/settings/security'), PHP_URL_PATH)));
});

test('a locked phone only sees the title, so no title names a machine, and every link stays on the panel', function () {
    config(['serveros.mobile' => true]);
    $workspace = pushTestWorkspace();
    Machine::factory()->for($workspace)->create(['name' => 'db-main']);

    $tests = $this->actingAs($workspace->owner)->get($workspace->url('/settings/profile'))
        ->viewData('page')['props']['pushTests'];

    foreach ($tests as $test) {
        expect($test['message']['title'])->not->toContain('db-main')
            ->and($test['message']['path'])->toStartWith('/')
            ->and($test['message']['path'])->not->toStartWith('//');
    }
});

test('without the phone layout there are no sample alerts', function () {
    config(['serveros.mobile' => false]);
    $workspace = pushTestWorkspace();

    $this->actingAs($workspace->owner)->get($workspace->url('/settings/profile'))
        ->assertInertia(fn (Assert $page) => $page->where('pushTests', null));
});
