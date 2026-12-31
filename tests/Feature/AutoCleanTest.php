<?php

use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use App\Support\Machines\AutoClean;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

const NODE_IMAGE = 'sha256:82defebbd51850281a381aa11722f2afb10d101950974d6db6ec91fa67e010b8';

beforeEach(function () {
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
});

/** @param  array<string, mixed>  $with */
function selfCleaning(string $when, array $with = []): Machine
{
    $machine = Machine::factory()->for(Workspace::factory())->create();
    $machine->forceFill([
        'uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => 'v0.1.1-pre.72', 'disk_clean_schedule' => $when,
        ...autoDisk(50), ...$with,
    ])->save();

    return $machine;
}

/** @return array<string, mixed> its main disk, this full */
function autoDisk(int $percent): array
{
    return ['disk_percent' => $percent, 'disks' => [['mount' => '/', 'used' => $percent * 1024 ** 3, 'total' => 100 * 1024 ** 3]]];
}

/** @return Collection<int, DaemonJob> */
function autoJobs(Machine $machine, string $kind): Collection
{
    return DaemonJob::query()->where('machine_id', $machine->id)->where('kind', $kind)->where('trigger', AutoClean::TRIGGER)->get();
}

/** @param  array<string, mixed>  $change
 * @return array<string, mixed>
 */
function autoScan(array $change = []): array
{
    return [...json_decode((string) file_get_contents(__DIR__.'/../Fixtures/disks/scan.json'), true), ...$change];
}

function scannedAgain(Machine $machine): void
{
    DaemonJob::query()->forceCreate([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'kind' => 'disk_usage', 'state' => 'succeeded',
        'command' => ['job' => ['type' => 'disk_usage']], 'result' => autoScan(), 'created_at' => now()->addSecond(), 'finished_at' => now()->addSecond(),
    ]);
}

/** The machine reports a job of its clean-up done, the way a real one does. */
function autoReports(Machine $machine, string $kind, array $result, string $state = 'succeeded'): void
{
    test()->withHeader('X-Gateway-Secret', 'test-gateway-secret')->postJson("/api/gateway/machines/{$machine->uid}/ingest", ['envelopes' => [
        ['v' => 1, 'kind' => 'job_update', 'payload' => ['job_id' => autoJobs($machine, $kind)->sole()->id, 'state' => $state, 'result' => $result]],
    ]])->assertSuccessful();
}

test('it’s off until somebody who manages the machine turns it on', function () {
    $machine = selfCleaning('off');
    $workspace = $machine->workspace;
    $url = $workspace->url("/machines/{$machine->id}/disk-usage/schedule");
    $this->artisan('disks:clean-due')->assertSuccessful();
    expect(DaemonJob::query()->count())->toBe(0);

    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    $this->actingAs($viewer)->putJson($url, ['when' => 'weekly'])->assertForbidden();
    $elsewhere = selfCleaning('off')->workspace;
    $this->actingAs($elsewhere->owner)->putJson($url, ['when' => 'weekly'])->assertForbidden();
    $this->putJson($elsewhere->url("/machines/{$machine->id}/disk-usage/schedule"), ['when' => 'weekly'])->assertNotFound();
    $this->actingAs($workspace->owner)->putJson($url, ['when' => 'daily'])->assertUnprocessable();
    expect($machine->fresh()->disk_clean_schedule)->toBe('off');

    $this->putJson($url, ['when' => 'weekly'])->assertOk()->assertExactJson(['when' => 'weekly', 'ranAt' => null, 'freed' => null]);
    $this->putJson($url, ['when' => 'weekly'])->assertOk();
    $activity = Activity::query()->where('action', 'machine.disk_clean_schedule')->sole();
    expect($machine->fresh()->disk_clean_schedule)->toBe('weekly')
        ->and($activity->user_id)->toBe($workspace->owner_id)
        ->and(ActivityLine::describe($activity, true)['verb'])->toBe('turned on a weekly disk clean-up on');

    $machine->forceFill(['daemon_version' => 'v0.1.1-pre.71'])->save();
    $this->putJson($url, ['when' => 'full'])->assertConflict();
    $this->putJson($url, ['when' => 'off'])->assertOk()->assertJsonPath('when', 'off');
});

test('a weekly clean-up scans, clears only what’s safe, and says what it freed', function () {
    $machine = selfCleaning('weekly');
    $this->artisan('disks:clean-due')->assertSuccessful();
    // A second run while it scans asks for nothing more.
    $this->artisan('disks:clean-due')->assertSuccessful();
    expect(autoJobs($machine, 'disk_usage')->sole()->command['job'])->toBe(['type' => 'disk_usage']);

    autoReports($machine, 'disk_usage', autoScan());
    $tab = $machine->workspace->url("/machines/{$machine->id}/disk-usage");
    $this->actingAs($machine->workspace->owner)->getJson($tab)->assertJsonPath('outdated', false);
    $job = autoJobs($machine, 'disk_clean')->sole()->command['job'];
    // Never the crash dumps or a running container's log the same scan found.
    expect($job['what'])->toBe(['packages', 'old_logs'])
        ->and($job['images'])->toHaveCount(2)->toContain(NODE_IMAGE)
        ->and($job['build_cache'])->toBeTrue();
    expect(Activity::query()->where('action', 'machine.disk_clean')->count())->toBe(0);

    autoReports($machine, 'disk_clean', json_decode((string) file_get_contents(__DIR__.'/../Fixtures/disks/clean.json'), true));
    // The tab scans again rather than listing what's gone.
    $this->getJson($tab)->assertJsonPath('outdated', true)->assertJsonPath('auto.freed', 833126400);
    scannedAgain($machine);
    $this->getJson($tab)->assertJsonPath('outdated', false);
    expect($machine->fresh())->disk_clean_freed->toBe(833126400)->disk_clean_ran_at->not->toBeNull();
    $activity = Activity::query()->where('action', 'machine.disk_clean')->sole();
    expect($activity->user_id)->toBeNull()
        ->and($activity->meta['automatic'])->toBeTrue()
        ->and(ActivityLine::describe($activity, true)['after'])->toContain('package downloads')->toContain('795 MB freed');

    $this->travel(6)->days();
    $machine->forceFill(['last_seen_at' => now()])->save();
    $this->artisan('disks:clean-due')->assertSuccessful();
    expect(autoJobs($machine, 'disk_usage'))->toHaveCount(1);
    $this->travel(1)->days();
    $machine->forceFill(['last_seen_at' => now()])->save();
    $this->artisan('disks:clean-due')->assertSuccessful();
    expect(autoJobs($machine, 'disk_usage'))->toHaveCount(2);
});

test('one for a nearly full disk waits until it is, and runs once a day at most', function () {
    $machine = selfCleaning('full', autoDisk(84));
    $this->artisan('disks:clean-due')->assertSuccessful();
    expect(autoJobs($machine, 'disk_usage'))->toHaveCount(0);

    $machine->forceFill(autoDisk(85))->save();
    $this->artisan('disks:clean-due')->assertSuccessful();
    autoReports($machine, 'disk_usage', autoScan(['used' => 85, 'total' => 100]));
    autoReports($machine, 'disk_clean', ['freed' => 0, 'done' => [], 'skipped' => []]);
    // Nothing came free, so there's nothing to tell anyone.
    expect($machine->fresh()->disk_clean_freed)->toBe(0)
        ->and(Activity::query()->where('action', 'machine.disk_clean')->count())->toBe(0);

    $this->travel(20)->hours();
    $machine->forceFill(['last_seen_at' => now()])->save();
    $this->artisan('disks:clean-due')->assertSuccessful();
    expect(autoJobs($machine, 'disk_usage'))->toHaveCount(1);
    $this->travel(4)->hours();
    $machine->forceFill(['last_seen_at' => now()])->save();
    $this->artisan('disks:clean-due')->assertSuccessful();
    expect(autoJobs($machine, 'disk_usage'))->toHaveCount(2);
});

test('a full data disk clears nothing, unless Docker keeps its images there', function (string $root, int $cleans) {
    $gb = 1024 ** 3;
    $machine = selfCleaning('full', ['disk_percent' => 92, 'disks' => [
        ['mount' => '/', 'used' => 20 * $gb, 'total' => 100 * $gb], ['mount' => '/mnt/data', 'used' => 92 * $gb, 'total' => 100 * $gb],
    ]]);
    $scan = autoScan();
    $this->artisan('disks:clean-due')->assertSuccessful();
    // A scan of the main disk lists Docker's images even when they're on another.
    autoReports($machine, 'disk_usage', [...$scan, 'used' => 20 * $gb, 'total' => 100 * $gb,
        'store' => [...array_diff_key($scan['store'], ['bytes' => 0, 'folder' => 0]), 'here' => false, 'root' => $root]]);

    expect(autoJobs($machine, 'disk_clean'))->toHaveCount($cleans);
    if ($cleans === 1) {
        expect(autoJobs($machine, 'disk_clean')->sole()->command['job']['images'])->toContain(NODE_IMAGE);
    } else {
        expect($machine->fresh()->disk_clean_freed)->toBe(0);
    }
})->with(['Docker on the data disk' => ['/mnt/data/docker', 1], 'Docker on a disk that isn’t full' => ['/var/lib/docker', 0]]);

test('it leaves a machine alone while it’s offline, too old, deploying or installing updates', function (array $with, ?array $job) {
    $machine = selfCleaning('weekly', $with);
    if ($job !== null) {
        DaemonJob::query()->forceCreate(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'state' => 'running', ...$job]);
    }
    $this->artisan('disks:clean-due')->assertSuccessful();
    expect(autoJobs($machine, 'disk_usage'))->toHaveCount(0);
})->with([
    'offline' => [['last_seen_at' => '2026-01-01 00:00:00'], null],
    'too old' => [['daemon_version' => 'v0.1.1-pre.71'], null],
    'deploying' => [[], ['kind' => 'deploy', 'command' => ['job' => ['type' => 'deploy']]]],
    'installing updates' => [[], ['kind' => 'package_updates', 'command' => ['job' => ['type' => 'package_updates', 'apply' => true]]]],
]);

test('nothing is cleared when a deploy starts during the scan, or it’s turned off by then', function (string $change) {
    $machine = selfCleaning('weekly');
    $this->artisan('disks:clean-due')->assertSuccessful();
    $change === 'deploy'
        ? DaemonJob::query()->forceCreate(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'kind' => 'deploy', 'state' => 'running', 'command' => ['job' => []]])
        : $machine->forceFill(['disk_clean_schedule' => 'off'])->save();
    autoReports($machine, 'disk_usage', autoScan());

    expect(autoJobs($machine, 'disk_clean'))->toHaveCount(0)
        ->and($machine->fresh()->disk_clean_ran_at)->toBeNull();
})->with(['deploy', 'off']);

test('an image built in the last day stays, and so does everything Docker’s when the policy keeps it', function () {
    $machine = selfCleaning('weekly');
    $scan = autoScan();
    foreach ($scan['store']['images'] as &$image) {
        $image['created'] = $image['id'] === NODE_IMAGE ? now()->subHours(2)->getTimestamp() : now()->subMonth()->getTimestamp();
    }
    unset($image);
    $this->artisan('disks:clean-due')->assertSuccessful();
    autoReports($machine, 'disk_usage', $scan);
    expect(autoJobs($machine, 'disk_clean')->sole()->command['job']['images'])->toHaveCount(1)->not->toContain(NODE_IMAGE);

    $keeps = selfCleaning('weekly');
    $policy = $keeps->workspace->machinePolicies()->create(['name' => 'Hosts', 'docker_cleanup' => false]);
    $keeps->forceFill(['machine_policy_id' => $policy->id])->save();
    $this->artisan('disks:clean-due')->assertSuccessful();
    autoReports($keeps, 'disk_usage', autoScan());
    $job = autoJobs($keeps, 'disk_clean')->first()?->command['job'];
    // What's left here is under 100 MB: not worth clearing by itself.
    expect($job)->toBeNull()->and($keeps->fresh()->disk_clean_freed)->toBe(0);

    $big = autoScan();
    $big['clean']['packages'] = 300 * 1024 ** 2;
    $keeps->forceFill(['disk_clean_ran_at' => null])->save();
    DaemonJob::query()->where('machine_id', $keeps->id)->delete();
    $this->artisan('disks:clean-due')->assertSuccessful();
    autoReports($keeps, 'disk_usage', $big);
    expect(autoJobs($keeps, 'disk_clean')->sole()->command['job'])->toMatchArray(['what' => ['packages', 'old_logs'], 'images' => [], 'build_cache' => false]);
});

test('a scan that fails is tried again later the same day', function () {
    $machine = selfCleaning('weekly');
    $this->artisan('disks:clean-due')->assertSuccessful();
    autoReports($machine, 'disk_usage', [], 'failed');
    $this->artisan('disks:clean-due')->assertSuccessful();
    expect(autoJobs($machine, 'disk_usage'))->toHaveCount(1);

    $this->travel(7)->hours();
    $machine->forceFill(['last_seen_at' => now()])->save();
    $this->artisan('disks:clean-due')->assertSuccessful();
    expect(autoJobs($machine, 'disk_usage'))->toHaveCount(2);
});
