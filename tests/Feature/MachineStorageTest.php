<?php

use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\MachineSample;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use App\Support\DaemonJobQueue;
use App\Support\Machines\DiskReport;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

const UNUSED_IMAGE = 'sha256:82defebbd51850281a381aa11722f2afb10d101950974d6db6ec91fa67e010b8';

beforeEach(function () {
    $this->withoutVite();
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
});

/** @return array{0: Workspace, 1: Machine, 2: string} */
function storageMachine(string $version = 'v0.1.1-pre.72'): array
{
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();
    $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => $version])->save();

    return [$workspace, $machine, $workspace->url().'/machines/'.$machine->id.'/disk-usage'];
}

/** @return array<string, mixed> a real scan of a small server running an app, a blog and a database */
function realScan(): array
{
    return json_decode((string) file_get_contents(__DIR__.'/../Fixtures/disks/scan.json'), true);
}

/** @param  array<string, mixed>|null  $result */
function scanned(Machine $machine, ?array $result = null, string $state = 'succeeded'): DaemonJob
{
    return DaemonJob::query()->forceCreate([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'kind' => 'disk_usage', 'state' => $state,
        'command' => ['job' => ['type' => 'disk_usage']], 'result' => $result ?? realScan(), 'finished_at' => $state === 'succeeded' ? now() : null,
    ]);
}

/** @param  list<array<string, mixed>>  $rows
 * @return array<string, mixed>
 */
function byKey(array $rows): array
{
    return collect($rows)->keyBy('key')->all();
}

test('the storage tab opens with the last scan, split by type, app and folder', function () {
    [$workspace, $machine, $url] = storageMachine();
    $this->actingAs($workspace->owner)->getJson($url)->assertOk()->assertExactJson(['scan' => null, 'outdated' => false, 'scanning' => null, 'cleaning' => null, 'growth' => null, 'auto' => ['when' => 'off', 'ranAt' => null, 'freed' => null]]);

    scanned($machine);
    $report = $this->getJson($url)->assertOk()->assertJsonPath('scan.path', '/')->json('scan.report');

    // Every byte in use is in one type, and only one.
    expect(array_sum(array_column($report['parts'], 'bytes')))->toBe(2294853632);
    $parts = array_column($report['parts'], 'bytes', 'key');
    expect(array_keys($parts))->toBe(['apps', 'images', 'build_cache', 'logs', 'files', 'other'])
        ->and($parts['build_cache'])->toBe(150000084)
        // The volumes, and what one app wrote outside its own.
        ->and($parts['apps'])->toBe(283160576 + 41944135)
        ->and($parts['files'])->toBe(260014080);

    $apps = byKey($report['apps']);
    expect($apps['project:blog'])->toMatchArray(['name' => 'blog', 'kind' => 'project', 'running' => true, 'data' => 188743680, 'images' => 39876923])
        // Its old release is the app too, though only the new one runs.
        ->and($apps['app:shop'])->toMatchArray(['name' => 'shop', 'running' => true, 'count' => 2, 'written' => 41944135, 'image' => 'nginx:alpine'])
        ->and($apps['app:shop']['logs'])->toBeGreaterThan(100_000_000)
        ->and($apps['volumes'])->toMatchArray(['kind' => 'volumes', 'count' => 1, 'data' => 94371840])
        ->and($report['held'])->toBe([['process' => 'sleep', 'bytes' => 35000320]])
        ->and($report['closed'])->toBe('/var/lib/docker/overlay2')
        ->and($report['docker']['volumes'])->toHaveCount(2)
        ->and($report['tree'][0])->toBe(['path' => '/var', 'bytes' => 1380134912, 'file' => false]);

    $clear = byKey($report['clear']);
    expect(array_keys($clear))->toBe(['build_cache', 'images', 'packages', 'old_logs', 'crash_dumps', 'container_logs'])
        ->and($clear['images'])->toMatchArray(['count' => 2, 'safe' => true, 'names' => ['node:22-alpine', 'postgres:16-alpine']])
        ->and($clear['images']['ids'][0])->toBe(UNUSED_IMAGE)
        // A log somebody may still want to read is never ticked for them.
        ->and($clear['container_logs'])->toMatchArray(['bytes' => 120004608, 'safe' => false, 'names' => ['shop-web']])
        ->and($clear['crash_dumps']['safe'])->toBeFalse();
});

test('Docker’s own figures count shared layers twice, so its parts are fitted to what its folder takes', function () {
    [, $machine] = storageMachine();
    $scan = realScan();
    $scan['store']['build_cache'] = ['size' => 5_000_000_000, 'reclaimable' => 5_000_000_000];
    $report = DiskReport::from($machine, $scan);

    expect(array_sum(array_column($report['parts'], 'bytes')))->toBe($scan['used']);
    $clear = byKey($report['clear']);
    expect($clear['build_cache']['bytes'] + $clear['images']['bytes'])->toBeLessThan($scan['store']['bytes']);
});

test('databases, sites and folders an app keeps on the machine are named', function () {
    [, $machine] = storageMachine();
    $gb = 1024 ** 3;
    $machine->forceFill(['inventory' => ['services' => [
        ['key' => 'docker:photos', 'name' => 'photos', 'kind' => 'docker', 'details' => ['mounts' => '/opt/photos/library:/data, /var:/host/var, /var/run/docker.sock:/var/run/docker.sock']],
    ]]])->save();
    $tree = fn (array $sizes) => collect($sizes)->map(fn (int $size, string $path) => ['path' => $path, 'bytes' => $size * $gb])->values()->all();
    $report = DiskReport::from($machine->fresh(), [
        'path' => '/', 'used' => 40 * $gb,
        'tree' => $tree(['/var' => 25, '/var/lib' => 13, '/var/lib/mysql' => 12, '/var/www' => 9, '/var/www/shop.com' => 8, '/opt' => 6, '/opt/photos' => 5, '/opt/photos/library' => 5, '/var/lib/serveros/backups' => 1]),
        'store' => ['here' => true, 'root' => '/var/lib/docker', 'container_list' => [['id' => 'c1', 'name' => 'photos', 'image' => 'sha256:1', 'running' => true, 'written' => 0, 'volumes' => [], 'app' => null, 'project' => null]]],
    ]);

    expect(collect($report['parts'])->mapWithKeys(fn (array $part) => [$part['key'] => $part['bytes'] / $gb])->all())
        ->toEqual(['apps' => 5, 'databases' => 12, 'files' => 10, 'backups' => 1, 'other' => 12]);
    // All of /var belongs to nobody, however many containers read it.
    expect(collect($report['apps'])->mapWithKeys(fn (array $app) => [$app['name'] => $app['bytes'] / $gb])->all())
        ->toEqual(['MySQL' => 12, 'shop.com' => 8, 'photos' => 5]);
});

test('a scan by an older daemon has no report, and its machine can’t be cleaned from here', function () {
    [$workspace, $machine, $url] = storageMachine('v0.1.1-pre.71');
    scanned($machine, ['path' => '/', 'total' => 100, 'used' => 90, 'available' => 10, 'dirs' => []]);

    $this->actingAs($workspace->owner)->getJson($url)->assertOk()->assertJsonPath('scan.report', null);
    $this->postJson("{$url}/clean", ['what' => ['packages']])->assertConflict()
        ->assertExactJson(['error' => 'Its ServerOS daemon is too old to free up space for you. Update it from the machine’s page first.']);
    $this->get($workspace->url("/machines/{$machine->id}/storage"))->assertOk()
        ->assertInertia(fn ($page) => $page->where('diskReport', ['ready' => false, 'update' => false])->etc());
    $machine->forceFill(['daemon_version' => 'v0.1.1-pre.72'])->save();
    $this->get($workspace->url("/machines/{$machine->id}/storage"))
        ->assertInertia(fn ($page) => $page->where('diskReport.ready', true)->etc());
    expect(DaemonJob::query()->where('kind', 'disk_clean')->count())->toBe(0);
});

test('freeing up space clears only what was picked, and says who did it', function () {
    [$workspace, $machine, $url] = storageMachine();
    $this->actingAs($workspace->owner)->postJson("{$url}/clean", ['images' => [], 'build_cache' => false])->assertUnprocessable();
    $this->postJson("{$url}/clean", ['what' => ['/etc']])->assertUnprocessable();
    $this->postJson("{$url}/clean", ['images' => ['nginx']])->assertUnprocessable();

    $id = $this->postJson("{$url}/clean", ['what' => ['packages', 'old_logs'], 'images' => [UNUSED_IMAGE], 'build_cache' => true])
        ->assertAccepted()->assertJson(['finished' => false, 'freed' => null])->json('jobId');
    $job = DaemonJob::query()->findOrFail($id);
    expect($job->command['job'])->toBe(['type' => 'disk_clean', 'what' => ['packages', 'old_logs'], 'images' => [UNUSED_IMAGE], 'build_cache' => true])
        ->and($job->command['confirmed'])->toBeTrue();

    $activity = Activity::query()->where('action', 'machine.disk_clean')->sole();
    expect($activity->meta)->toBe(['what' => ['build_cache', 'images', 'packages', 'old_logs']])
        ->and(json_encode(ActivityLine::describe($activity, true)))->toContain('freed up disk space on')->toContain('the build cache, unused images, package downloads, rotated logs');

    // A second press while it runs follows the first instead of queuing another.
    $this->postJson("{$url}/clean", ['what' => ['packages']])->assertAccepted()->assertJsonPath('jobId', $id);
    $this->getJson($url)->assertJsonPath('cleaning', $id);

    $job->forceFill(['state' => 'succeeded', 'finished_at' => now(), 'result' => json_decode((string) file_get_contents(__DIR__.'/../Fixtures/disks/clean.json'), true)])->save();
    $this->getJson("{$url}/{$id}")->assertOk()
        ->assertJson(['finished' => true, 'freed' => 833126400, 'skipped' => [['what' => 'images', 'reason' => 'used by shop-web']]])
        ->assertJsonPath('done.0', ['what' => 'packages', 'bytes' => 13922304]);
});

test('a machine whose policy keeps Docker’s images can still clear its logs', function () {
    [$workspace, $machine, $url] = storageMachine();
    $keeps = $workspace->machinePolicies()->create(['name' => 'Hosts', 'docker_cleanup' => false]);
    $machine->forceFill(['machine_policy_id' => $keeps->id])->save();
    scanned($machine);

    $report = $this->actingAs($workspace->owner)->getJson($url)->assertJsonPath('scan.report.keepsDocker', true)->json('scan.report');
    expect(array_column($report['clear'], 'key'))->toBe(['packages', 'old_logs', 'crash_dumps', 'container_logs']);

    foreach ([['images' => [UNUSED_IMAGE]], ['build_cache' => true]] as $docker) {
        $this->postJson("{$url}/clean", $docker)->assertConflict()->assertExactJson(['error' => 'This machine’s policy keeps its Docker images, so clean-up is off.']);
        expect(fn () => app(DaemonJobQueue::class)->queue($machine->fresh(), $workspace->owner, 'disk_clean', ['type' => 'disk_clean', ...$docker], null))
            ->toThrow(RuntimeException::class, 'clean-up is off');
    }
    $this->postJson("{$url}/clean", ['what' => ['old_logs']])->assertAccepted();
});

test('only people who manage machines can see or clear a disk, each on its own machine', function () {
    [$workspace, $machine, $url] = storageMachine();
    $scan = scanned($machine);
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    $this->actingAs($viewer)->getJson($url)->assertForbidden();
    $this->getJson("{$url}/{$scan->id}")->assertForbidden();
    $this->postJson("{$url}/clean", ['what' => ['packages']])->assertForbidden();

    [$other, , $otherUrl] = storageMachine();
    $this->actingAs($other->owner)->getJson("{$otherUrl}/{$scan->id}")->assertNotFound();
    $this->getJson($other->url("/machines/{$machine->id}/disk-usage"))->assertNotFound();
    expect(DaemonJob::query()->where('kind', 'disk_clean')->count())->toBe(0);
});

test('a second disk is scanned by its mount, and nothing else is', function () {
    [$workspace, $machine, $url] = storageMachine();
    $gb = 1024 ** 3;
    $machine->forceFill(['disks' => [['mount' => '/', 'used' => 10 * $gb, 'total' => 40 * $gb], ['mount' => '/mnt/data', 'used' => 50 * $gb, 'total' => 100 * $gb]]])->save();

    $id = $this->actingAs($workspace->owner)->postJson($url, ['path' => '/mnt/data'])->assertAccepted()->json('jobId');
    expect(DaemonJob::query()->findOrFail($id)->command['job'])->toBe(['type' => 'disk_usage', 'path' => '/mnt/data']);
    // The same scan twice is one scan, and it isn't the main disk's.
    $this->postJson($url, ['path' => '/mnt/data'])->assertAccepted()->assertJsonPath('jobId', $id);
    $this->getJson("{$url}?path=/mnt/data")->assertJsonPath('scanning', $id);
    $this->getJson($url)->assertJsonPath('scanning', null);
    $this->postJson($url, ['path' => '/etc'])->assertUnprocessable();
});

test('a folder an assistant looked into isn’t shown as the disk', function () {
    [$workspace, $machine, $url] = storageMachine();
    $whole = scanned($machine);
    $this->travel(5)->minutes();
    $machine->forceFill(['last_seen_at' => now()])->save();
    scanned($machine, [...realScan(), 'path' => '/var/lib']);
    scanned($machine, state: 'failed');

    $this->actingAs($workspace->owner)->getJson($url)->assertJsonPath('scan.jobId', $whole->id);
});

test('it says when a disk is filling up, and starts again after a clean-up', function () {
    [$workspace, $machine, $url] = storageMachine();
    $gb = 1024 ** 3;
    $machine->forceFill(['disks' => [['mount' => '/', 'used' => 80 * $gb, 'total' => 100 * $gb]], 'disk_percent' => 80])->save();
    $readings = function (array $percents) use ($machine): void {
        MachineSample::query()->delete();
        $today = now()->startOfDay()->getTimestamp();
        foreach (array_reverse($percents) as $ago => $percent) {
            MachineSample::query()->create(['machine_id' => $machine->id, 'ts' => $today - $ago * 86400, 'samples' => 1, 'disk_percent' => $percent]);
        }
    };

    $readings([60, 65, 70, 75, 80]);
    $growth = $this->actingAs($workspace->owner)->getJson($url)->json('growth');
    expect($growth)->toBe(['bytes' => 20 * $gb, 'days' => 4, 'fullInDays' => 4]);

    // Steady, or only just cleared: nothing worth saying.
    foreach ([[79, 80, 79, 80, 80], [90, 95, 60, 70, 80], [80]] as $steady) {
        $readings($steady);
        $this->getJson($url)->assertJsonPath('growth', null);
    }
});
