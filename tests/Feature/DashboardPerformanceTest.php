<?php

use App\Enums\WorkspaceRole;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Domains\CustomDomains;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function countQueries(callable $callback): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $callback();

        return count(DB::getQueryLog());
    } finally {
        DB::disableQueryLog();
    }
}

function seedDashboardFleet(Workspace $workspace, int $count, bool $withScans = true): void
{
    for ($i = 1; $i <= $count; $i++) {
        $machine = Machine::factory()->for($workspace)->create([
            'name' => "node-{$i}",
            'cpu_percent' => 25,
            'services_count' => 2,
        ]);
        $machine->forceFill([
            'uid' => (string) Str::uuid(),
            'last_seen_at' => now(),
            'inventory' => [
                'scanned_at' => now()->timestamp,
                'complete' => true,
                'services' => [
                    [
                        'key' => "docker:app-{$i}",
                        'name' => "serveros-app{$i}-abcdef012345",
                        'kind' => 'app',
                        'manager' => 'docker',
                        'status' => 'running',
                        'ports' => [],
                        'details' => ['managed' => 'true'],
                    ],
                ],
                'listeners' => [],
            ],
        ])->save();

        DaemonJob::query()->create([
            'id' => (string) Str::uuid(),
            'machine_id' => $machine->id,
            'user_id' => $workspace->owner_id,
            'kind' => 'deploy',
            'service' => "app{$i}",
            'state' => 'succeeded',
            'command' => ['job' => ['repo' => "https://github.com/acme/app{$i}.git", 'commit' => 'abcdef0123456789']],
        ]);

        if ($withScans) {
            DaemonJob::query()->create([
                'id' => (string) Str::uuid(),
                'machine_id' => $machine->id,
                'kind' => 'package_updates',
                'state' => 'succeeded',
                'finished_at' => now()->subHours(2),
                'updated_at' => now()->subHours(2),
            ]);
        }

        $machine->backups()->create([
            'service' => "docker:app-{$i}",
            'service_name' => "app-{$i}",
            'state' => 'succeeded',
            'trigger' => 'scheduled',
        ]);

        $workspace->monitors()->create([
            'machine_id' => $machine->id,
            'name' => "site-{$i}",
            'type' => 'http',
            'url' => "https://node-{$i}.example.com/",
            'status' => 'up',
            'interval_seconds' => 60,
            'timeout_seconds' => 10,
        ]);
    }
}

test('machines index runs a constant number of queries regardless of machine count', function () {
    CustomDomains::map();
    $small = Workspace::factory()->create();
    seedDashboardFleet($small, 1);

    $large = Workspace::factory()->create();
    seedDashboardFleet($large, 6);

    $smallQueries = countQueries(fn () => $this->actingAs($small->owner)->get($small->url('machines'))->assertOk());
    $largeQueries = countQueries(fn () => $this->actingAs($large->owner)->get($large->url('machines'))->assertOk());

    expect($largeQueries)->toBe($smallQueries);
});

test('workspace home runs a constant number of queries regardless of machine count', function () {
    CustomDomains::map();
    $small = Workspace::factory()->create();
    seedDashboardFleet($small, 1);

    $large = Workspace::factory()->create();
    seedDashboardFleet($large, 6);

    $smallQueries = countQueries(fn () => $this->actingAs($small->owner)->get($small->url('/'))->assertOk());
    $largeQueries = countQueries(fn () => $this->actingAs($large->owner)->get($large->url('/'))->assertOk());

    expect($largeQueries)->toBe($smallQueries);
});

test('services index runs a constant number of queries regardless of machine count', function () {
    CustomDomains::map();
    $small = Workspace::factory()->create();
    seedDashboardFleet($small, 1);

    $large = Workspace::factory()->create();
    seedDashboardFleet($large, 6);

    $smallQueries = countQueries(fn () => $this->actingAs($small->owner)->get($small->url('services'))->assertOk());
    $largeQueries = countQueries(fn () => $this->actingAs($large->owner)->get($large->url('services'))->assertOk());

    expect($largeQueries)->toBe($smallQueries);
});

test('machines index runs a constant number of queries even when machines have no package scans', function () {
    CustomDomains::map();
    $small = Workspace::factory()->create();
    seedDashboardFleet($small, 1, withScans: false);

    $large = Workspace::factory()->create();
    seedDashboardFleet($large, 6, withScans: false);

    $smallQueries = countQueries(fn () => $this->actingAs($small->owner)->get($small->url('machines'))->assertOk());
    $largeQueries = countQueries(fn () => $this->actingAs($large->owner)->get($large->url('machines'))->assertOk());

    expect($largeQueries)->toBe($smallQueries);
});

test('workspace role lookups see changes made through another instance', function () {
    $workspace = Workspace::factory()->create();
    $member = User::factory()->create();

    expect($workspace->roleOf($member))->toBeNull();
    expect($workspace->hasMember($member))->toBeFalse();

    $other = Workspace::query()->findOrFail($workspace->id);
    $other->members()->attach($member, ['role' => 'viewer']);

    expect($workspace->roleOf($member))->toBe(WorkspaceRole::Viewer);
    expect($workspace->hasMember($member))->toBeTrue();

    $other->members()->updateExistingPivot($member->id, ['role' => 'admin']);

    expect($workspace->roleOf($member))->toBe(WorkspaceRole::Admin);
});
