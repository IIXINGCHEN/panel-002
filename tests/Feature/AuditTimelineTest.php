<?php

use App\Enums\Plan;
use App\Models\AccountEvent;
use App\Models\Activity;
use App\Models\Backup;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\MachineVulnerability;
use App\Models\User;
use App\Models\Vulnerability;
use App\Models\Workspace;
use App\Support\Audit\JobOutcomes;
use App\Support\Security\VulnerabilityScanner;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** @param  array<string, mixed>  $attributes */
function auditJob(Machine $machine, string $kind, array $attributes = []): DaemonJob
{
    return DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'user_id' => $machine->workspace->owner_id,
        'kind' => $kind,
        'state' => 'succeeded',
        'command' => ['job' => ['type' => $kind]],
        ...$attributes,
    ]);
}

test('a deploy says how it ended, with how long it took', function () {
    $machine = Machine::factory()->create(['name' => 'web-1']);
    $machine->forceFill(['inventory' => ['services' => [['key' => 'app:shop', 'name' => 'Shop']]]])->save();

    $done = auditJob($machine, 'deploy', ['service' => 'app:shop', 'result' => ['commit' => str_repeat('c', 40)]]);
    $done->forceFill(['created_at' => now()->subSeconds(95), 'finished_at' => now()])->save();
    JobOutcomes::record($done->fresh());

    $failed = auditJob($machine, 'deploy', ['service' => 'app:shop', 'state' => 'failed', 'error' => ['message' => 'Build failed at step 3']]);
    JobOutcomes::record($failed);

    JobOutcomes::record(auditJob($machine, 'deploy', ['service' => 'app:shop', 'state' => 'cancelled']));

    $entries = Activity::query()->where('machine_id', $machine->id)->orderBy('id')->get();
    expect($entries)->toHaveCount(2)
        ->and($entries[0]->action)->toBe('service.deploy_done')
        ->and($entries[0]->subject)->toBe('Shop')
        ->and($entries[0]->meta['commit'])->toBe('ccccccc')
        ->and($entries[0]->meta['seconds'])->toBe(95)
        ->and($entries[0]->machine_name)->toBe('web-1')
        ->and($entries[1]->action)->toBe('service.deploy_failed')
        ->and($entries[1]->meta['error'])->toBe('Build failed at step 3');
});

test('installed updates name their packages, and a check for updates isn’t an install', function () {
    $machine = Machine::factory()->create();

    JobOutcomes::record(auditJob($machine, 'package_updates', ['command' => ['job' => ['type' => 'package_updates', 'apply' => false]]]));
    JobOutcomes::record(auditJob($machine, 'package_install', [
        'command' => ['job' => ['type' => 'package_install', 'packages' => ['openssl', 'libssl3']]],
    ]));

    $entry = Activity::query()->where('machine_id', $machine->id)->sole();
    expect($entry->action)->toBe('machine.update_done')
        ->and($entry->meta['packages'])->toBe(['openssl', 'libssl3'])
        ->and($entry->meta['count'])->toBe(2);
});

test('a restore that worked is in the record, from the backup it used', function () {
    $machine = Machine::factory()->create();
    $job = auditJob($machine, 'restore', ['service' => 'db']);
    $backup = $machine->backups()->create(['service' => 'db', 'service_name' => 'Postgres', 'trigger' => 'manual', 'state' => 'succeeded']);
    $backup->forceFill(['restore_job_id' => $job->id])->save();

    JobOutcomes::record($job);

    $entry = Activity::query()->where('action', 'backup.restore_done')->sole();
    expect($entry->subject)->toBe('Postgres')
        ->and($entry->meta['backup'])->toBe($backup->id);
    expect(Backup::query()->count())->toBe(1);
});

test('fixed vulnerabilities go in the machine’s record with how long each was open', function () {
    Http::fake();
    $machine = Machine::factory()->create();
    $cve = Vulnerability::query()->create(['cve' => 'CVE-2026-1234', 'severity' => 'high', 'exploited' => true]);
    MachineVulnerability::query()->create([
        'machine_id' => $machine->id, 'vulnerability_id' => $cve->id, 'source' => 'openssl',
        'packages' => ['openssl'], 'fixed_by' => '3.0.13', 'detected_at' => now()->subDays(5),
    ]);

    app(VulnerabilityScanner::class)->scan(collect([$machine]));

    $entry = Activity::query()->where('action', 'machine.cves_fixed')->sole();
    expect($entry->machine_id)->toBe($machine->id)
        ->and($entry->meta['count'])->toBe(1)
        ->and($entry->meta['cves'][0]['cve'])->toBe('CVE-2026-1234')
        ->and($entry->meta['cves'][0]['severity'])->toBe('high')
        ->and($entry->meta['cves'][0]['days'])->toEqual(5.0)
        ->and($entry->meta['cves'][0]['exploited'])->toBeTrue();
});

test('opening a workspace puts the sign-in in its record once, and only that workspace’s', function () {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->for($user, 'owner')->create();
    $other = Workspace::factory()->create();
    $other->members()->attach($user, ['role' => 'member']);
    $this->actingAs($user);
    AccountEvent::record($user, 'signin', ['two_factor' => true], 'passkey');

    $this->get($workspace->url('/activity'))->assertOk();
    $this->get($workspace->url('/activity'))->assertOk();

    $entries = Activity::query()->where('action', 'sign_in')->get();
    expect($entries)->toHaveCount(1)
        ->and($entries[0]->workspace_id)->toBe($workspace->id)
        ->and($entries[0]->user_id)->toBe($user->id)
        ->and($entries[0]->meta['method'])->toBe('passkey')
        ->and($entries[0]->meta['two_factor'])->toBeTrue();
});

test('a role change keeps the role before, and a custom role keeps what it gained and lost', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Business)->create();
    $sam = User::factory()->create(['name' => 'Sam']);
    $workspace->members()->attach($sam, ['role' => 'viewer']);

    $this->actingAs($workspace->owner)->patch($workspace->url("/settings/members/{$sam->id}"), ['role' => 'admin'])->assertRedirect();
    $change = Activity::query()->where('action', 'member.role')->sole();
    expect($change->meta['role'])->toBe('Admin')->and($change->meta['from'])->toBe('Viewer');

    $role = $workspace->customRoles()->create(['name' => 'Ops', 'permissions' => ['manage-machines']]);
    $this->put($workspace->url("/settings/roles/{$role->id}"), ['name' => 'Ops', 'permissions' => ['manage-members']])->assertRedirect();
    $update = Activity::query()->where('action', 'role.update')->sole();
    expect($update->meta['added'])->toBe(['manage-members'])->and($update->meta['removed'])->toBe(['manage-machines']);
});

test('the record keeps a removed machine’s name', function () {
    $machine = Machine::factory()->create(['name' => 'old-box']);
    Activity::system($machine->workspace_id, 'machine.reboot', null, $machine);

    $machine->delete();

    $entry = Activity::query()->sole();
    expect($entry->machine_id)->toBeNull()->and($entry->machine_name)->toBe('old-box');
});

test('a machine’s History tab lists its own record, filtered by kind', function () {
    $workspace = Workspace::factory()->create();
    $web = Machine::factory()->for($workspace)->create();
    $db = Machine::factory()->for($workspace)->create();
    Activity::system($workspace->id, 'service.deploy_done', 'Shop', $web);
    Activity::system($workspace->id, 'backup.failed', 'Postgres', $web);
    Activity::system($workspace->id, 'service.deploy_done', 'Blog', $db);
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);

    $this->actingAs($member)->getJson($workspace->url("/machines/{$web->id}/history/entries"))
        ->assertOk()
        ->assertJsonCount(2, 'entries')
        ->assertJsonPath('entries.0.action', 'backup.failed')
        ->assertJsonPath('keepDays', 365)
        ->assertJsonPath('canExport', false);

    $this->getJson($workspace->url("/machines/{$web->id}/history/entries?kind=deploys"))
        ->assertOk()
        ->assertJsonCount(1, 'entries')
        ->assertJsonPath('entries.0.subject', 'Shop');

    $elsewhere = Machine::factory()->create();
    $this->getJson($workspace->url("/machines/{$elsewhere->id}/history/entries"))->assertNotFound();
});

test('every workspace keeps a year of its record', function () {
    expect(Workspace::factory()->create()->activityRetentionDays())->toBe(365)
        ->and(Workspace::factory()->onPlan(Plan::Essential)->create()->activityRetentionDays())->toBe(365);
});
