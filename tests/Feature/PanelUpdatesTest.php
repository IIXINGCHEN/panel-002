<?php

use App\Models\Activity;
use App\Models\DaemonRelease;
use App\Models\Machine;
use App\Models\PanelUpdate;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Support\Activity\ActivityLine;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\SelfHostedEntitlements;
use App\Support\Machines\MachinePolicies;
use App\Support\Updates\PanelUpdates;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

const PANEL_RELEASES = 'https://api.github.com/repos/serveroshq/panel/releases?per_page=100';

beforeEach(function () {
    $this->versionFile = tempnam(sys_get_temp_dir(), 'serveros-version');
    file_put_contents($this->versionFile, "1.3.2\n");
    config()->set('serveros.updates.version_file', $this->versionFile);
    config()->set('serveros.install.docker', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    config()->set('daemon.release_feed_url', 'https://serveros.com/api/daemon/releases/latest');
    panelReleases('v1.4.0');
});

afterEach(function () {
    @unlink($this->versionFile);
});

function selfHostedPanel(): void
{
    config(['serveros.edition' => 'self-hosted']);
    app()->forgetInstance(Entitlements::class);
    app()->singleton(Entitlements::class, fn () => new SelfHostedEntitlements);
    DB::table('install_identity')->where('id', 1)->update(['set_up_at' => now()]);
}

function panelReleases(string $tag, bool $reachable = true): void
{
    Http::swap(new Factory);
    Http::fake([
        PANEL_RELEASES => $reachable
            ? Http::response(['tag_name' => $tag, 'html_url' => "https://github.com/serveroshq/panel/releases/tag/{$tag}", 'published_at' => '2026-11-13T09:00:00Z', 'draft' => false, 'prerelease' => false])
            : fn () => throw new ConnectionException('unreachable'),
        '127.0.0.1:8090/*' => Http::response(['ok' => true]),
        'serveros.com/api/daemon/*' => Http::response(['message' => 'Not found'], 404),
    ]);
}

function panelSettingsUrl(Workspace $workspace, string $path): string
{
    return $workspace->url().'/settings/'.$path;
}

function updaterRuns(): void
{
    test()->artisan('panel:update-claim')->assertSuccessful();
}

function panelUpdateMachine(Workspace $workspace, string $name): Machine
{
    $machine = Machine::factory()->for($workspace)->create(['name' => $name]);
    $machine->forceFill([
        'uid' => (string) Str::uuid(), 'certificate_serial' => bin2hex(random_bytes(6)), 'daemon_version' => 'v0.1.1-pre.36',
        'last_seen_at' => now(), 'connected_at' => now(), 'facts' => ['hostname' => $name, 'arch' => 'x86_64'],
    ])->save();

    return $machine->fresh();
}

test('only a self-hosted install’s workspace owner sees updates or can start one', function () {
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)->get(panelSettingsUrl($workspace, 'general'))
        ->assertInertia(fn (Assert $page) => $page->where('panelUpdate', null));
    $this->actingAs($workspace->owner)->post(panelSettingsUrl($workspace, 'panel-update'))->assertNotFound();
    $this->actingAs($workspace->owner)->getJson(panelSettingsUrl($workspace, 'panel-update'))->assertNotFound();

    selfHostedPanel();
    $admin = User::factory()->create();
    $workspace->members()->attach($admin, ['role' => 'admin']);

    $this->actingAs($admin)->get(panelSettingsUrl($workspace, 'general'))
        ->assertInertia(fn (Assert $page) => $page->where('panelUpdate', null));
    $this->actingAs($admin)->post(panelSettingsUrl($workspace, 'panel-update'))->assertNotFound();
    $this->actingAs($admin)->post(panelSettingsUrl($workspace, 'panel-update/check'))->assertNotFound();
    expect(PanelUpdate::query()->count())->toBe(0);
});

test('someone who signs up later owns a workspace but can’t update the install, unless made an admin', function () {
    selfHostedPanel();
    $workspace = Workspace::factory()->create();
    WorkspaceInvitation::factory()->for($workspace)->create(['email' => 'vic@example.com', 'role' => 'viewer']);
    $this->post(route('register.store'), ['name' => 'Vic', 'email' => 'vic@example.com', 'password' => 'Str0ng!pass-xyz-123', 'password_confirmation' => 'Str0ng!pass-xyz-123'])->assertSessionHasNoErrors();
    $vic = User::query()->where('email', 'vic@example.com')->firstOrFail();
    $vic->forceFill(['email_verified_at' => now()])->save();
    $own = Workspace::query()->where('owner_id', $vic->id)->firstOrFail();
    updaterRuns();
    PanelUpdates::check();

    $this->actingAs($vic)->get(panelSettingsUrl($own, 'general'))
        ->assertInertia(fn (Assert $page) => $page->where('panelUpdate', null)->where('githubSetup.canSetUp', false));
    $this->actingAs($vic)->post(panelSettingsUrl($own, 'panel-update'))->assertNotFound();
    expect(PanelUpdate::query()->count())->toBe(0);

    $vic->forceFill(['is_admin' => true])->save();
    $this->actingAs($vic)->post(panelSettingsUrl($own, 'panel-update'))->assertSessionHasNoErrors();
    expect(PanelUpdate::query()->sole()->requested_by)->toBe($vic->id);
});

test('checking finds a newer release on GitHub, and an unreachable GitHub keeps the last answer', function () {
    selfHostedPanel();
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)->get(panelSettingsUrl($workspace, 'general'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('panelUpdate.current', '1.3.2')
            ->where('panelUpdate.latest', null)
            ->where('panelUpdate.available', false)
            ->where('panelUpdate.checkedAt', null));
    Http::assertNotSent(fn (Request $request) => $request->url() === PANEL_RELEASES);

    $this->actingAs($workspace->owner)->post(panelSettingsUrl($workspace, 'panel-update/check'))->assertRedirect();
    $this->actingAs($workspace->owner)->get(panelSettingsUrl($workspace, 'general'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('panelUpdate.latest', ['version' => '1.4.0', 'url' => 'https://github.com/serveroshq/panel/releases/tag/v1.4.0', 'publishedAt' => '2026-11-13T09:00:00Z'])
            ->where('panelUpdate.available', true)
            ->where('panelUpdate.reached', true));

    panelReleases('v1.4.0', reachable: false);
    $this->artisan('panel:check-updates')->assertFailed();
    expect(PanelUpdates::lastCheck())->toMatchArray(['reached' => false])
        ->and(PanelUpdates::available()['version'] ?? null)->toBe('1.4.0');

    panelReleases('v1.3.2');
    $this->artisan('panel:check-updates')->assertSuccessful();
    expect(PanelUpdates::available())->toBeNull();

    file_put_contents($this->versionFile, "dev\n");
    panelReleases('v9.0.0');
    $this->artisan('panel:check-updates')->assertSuccessful();
    expect(PanelUpdates::available())->toBeNull();
});

test('a page of prereleases keeps the last stable release and version choices', function () {
    $previous = PanelUpdates::check();

    Http::swap(new Factory);
    Http::fake([PANEL_RELEASES => Http::response([
        ['tag_name' => 'v1.5.0', 'prerelease' => true],
    ])]);
    PanelUpdates::check();

    expect(PanelUpdates::lastCheck())->toMatchArray([
        'reached' => true,
        'release' => $previous['release'],
        'versions' => ['1.4.0'],
    ]);
});

test('releases named for their day come after the numbered ones, and a second one that day after the first', function () {
    selfHostedPanel();
    file_put_contents($this->versionFile, "4.1.0\n");

    panelReleases('v2026.12.15');
    $this->artisan('panel:check-updates')->assertSuccessful();
    expect(PanelUpdates::available()['version'] ?? null)->toBe('2026.12.15');

    file_put_contents($this->versionFile, "2026.12.15\n");
    panelReleases('v2026.12.15.1');
    $this->artisan('panel:check-updates')->assertSuccessful();
    expect(PanelUpdates::available()['version'] ?? null)->toBe('2026.12.15.1');

    file_put_contents($this->versionFile, "2026.12.15.1\n");
    panelReleases('v2027.1.5');
    $this->artisan('panel:check-updates')->assertSuccessful();
    expect(PanelUpdates::available()['version'] ?? null)->toBe('2027.1.5');

    file_put_contents($this->versionFile, "2027.1.5\n");
    panelReleases('v2026.12.15.1');
    $this->artisan('panel:check-updates')->assertSuccessful();
    expect(PanelUpdates::available())->toBeNull();
});

test('the release check runs every hour on self-hosted installs only', function () {
    $scheduled = fn () => collect(app(Schedule::class)->events())
        ->contains(fn ($event) => str_contains((string) $event->command, 'panel:check-updates'));

    expect($scheduled())->toBeFalse();
});

test('an update can only start once the server runs the updater, and one at a time', function () {
    selfHostedPanel();
    $workspace = Workspace::factory()->create();
    PanelUpdates::check();

    $this->actingAs($workspace->owner)->post(panelSettingsUrl($workspace, 'panel-update'))->assertSessionHasErrors('update');
    expect(PanelUpdate::query()->count())->toBe(0);

    Cache::forever(PanelUpdates::UPDATER_SEEN, (string) now()->subMinutes(2)->getTimestamp());
    expect(PanelUpdates::updaterSeen())->toBeTrue();
    Cache::forget(PanelUpdates::UPDATER_SEEN);

    updaterRuns();
    config()->set('serveros.install.docker', false);
    $this->actingAs($workspace->owner)->post(panelSettingsUrl($workspace, 'panel-update'))->assertSessionHasErrors('update');

    config()->set('serveros.install.docker', true);
    $this->actingAs($workspace->owner)->post(panelSettingsUrl($workspace, 'panel-update'))->assertSessionHasNoErrors();
    $this->actingAs($workspace->owner)->post(panelSettingsUrl($workspace, 'panel-update'))->assertSessionHasErrors('update');

    expect(PanelUpdate::query()->sole())->toMatchArray(['version' => '1.4.0', 'from_version' => '1.3.2', 'status' => 'requested', 'workspace_id' => $workspace->id, 'requested_by' => $workspace->owner->id])
        ->and(ActivityLine::sentence(Activity::query()->where('action', 'panel.update')->sole()))->toContain('started updating ServerOS to 1.4.0');
});

test('the updater refuses a request that became a rollback before it was claimed', function (int $hours) {
    selfHostedPanel();
    $workspace = Workspace::factory()->create();
    PanelUpdates::check();
    updaterRuns();
    $update = PanelUpdates::request($workspace, $workspace->owner, runAt: $hours ? now()->addHours($hours) : null);
    $this->travel($hours)->hours();
    file_put_contents($this->versionFile, "1.5.0\n");

    expect(PanelUpdates::claim())->toBeNull()
        ->and($update->refresh()->status)->toBe(PanelUpdate::FAILED)
        ->and($update->error)->toBe('The panel changed version since this was asked for. Choose a version again.');
})->with([0, 24]);

test('the updater claims the update, and once the panel is back on it the workspace’s machines get the newest daemon', function () {
    selfHostedPanel();
    $workspace = Workspace::factory()->create();
    MachinePolicies::defaultFor($workspace)->update(['updates' => 'approve']);
    $machine = panelUpdateMachine($workspace, 'web-1');
    panelUpdateMachine(Workspace::factory()->create(), 'elsewhere');
    DaemonRelease::query()->create(['version' => 'v0.1.1-pre.37', 'arch' => 'amd64', 'channel' => 'stable', 'sha256' => str_repeat('a', 64), 'signature' => base64_encode(str_repeat('s', 64))]);
    PanelUpdates::check();
    updaterRuns();
    $this->actingAs($workspace->owner)->post(panelSettingsUrl($workspace, 'panel-update'))->assertSessionHasNoErrors();

    $update = PanelUpdate::query()->sole();
    $this->artisan('panel:update-claim')->expectsOutput("{$update->id} 1.4.0")->assertSuccessful();
    $this->artisan('panel:update-claim')->doesntExpectOutput("{$update->id} 1.4.0")->assertSuccessful();
    expect($update->fresh()->status)->toBe('running');

    $this->actingAs($workspace->owner)->getJson(panelSettingsUrl($workspace, 'panel-update'))
        ->assertOk()
        ->assertJsonPath('update.status', 'running')
        ->assertJsonPath('update.version', '1.4.0');

    file_put_contents($this->versionFile, "1.4.0\n");
    $this->artisan('panel:update-finished', ['update' => $update->id])->assertSuccessful();

    expect($update->fresh())->status->toBe('done')->finished_at->not->toBeNull();
    $sent = collect(Http::recorded())->map(fn ($pair) => $pair[0])
        ->filter(fn (Request $r) => str_ends_with($r->url(), '/control') && ($r->data()['control']['type'] ?? null) === 'self_update');
    expect($sent)->toHaveCount(1)
        ->and(str_contains($sent->first()->url(), $machine->uid))->toBeTrue()
        ->and($sent->first()->data()['control'])->toMatchArray(['version' => 'v0.1.1-pre.37', 'approved' => true])
        ->and(ActivityLine::sentence(Activity::query()->where('action', 'panel.updated')->sole()))->toBe('ServerOS is on 1.4.0, updated from 1.3.2')
        ->and(Activity::query()->where('action', 'machine.daemon_update')->sole()->subject)->toBe('web-1');

    $this->actingAs($workspace->owner)->get(panelSettingsUrl($workspace, 'general'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('panelUpdate.current', '1.4.0')
            ->where('panelUpdate.available', false)
            ->where('panelUpdate.update.status', 'done')
            ->where('panelUpdate.update.from', '1.3.2'));
});

test('an update that fails, comes back on the old version or never finishes says so', function () {
    selfHostedPanel();
    $workspace = Workspace::factory()->create();
    PanelUpdates::check();
    updaterRuns();

    $this->actingAs($workspace->owner)->post(panelSettingsUrl($workspace, 'panel-update'));
    $failed = PanelUpdate::query()->sole();
    updaterRuns();
    $this->artisan('panel:update-finished', ['update' => $failed->id, '--failed' => 'The update stopped partway.'])->assertSuccessful();
    expect($failed->fresh())->status->toBe('failed')->error->toBe('The update stopped partway.')
        ->and(ActivityLine::sentence(Activity::query()->where('action', 'panel.update_failed')->sole()))->toBe('ServerOS couldn’t update to 1.4.0');
    $this->artisan('panel:update-finished', ['update' => $failed->id])->assertFailed();

    $this->actingAs($workspace->owner)->post(panelSettingsUrl($workspace, 'panel-update'))->assertSessionHasNoErrors();
    $behind = PanelUpdate::query()->latest('id')->first();
    updaterRuns();
    $this->artisan('panel:update-finished', ['update' => $behind->id])->assertSuccessful();
    expect($behind->fresh())->status->toBe('failed')->error->toContain('came back on 1.3.2');

    $this->actingAs($workspace->owner)->post(panelSettingsUrl($workspace, 'panel-update'))->assertSessionHasNoErrors();
    $stuck = PanelUpdate::query()->latest('id')->first();
    updaterRuns();
    $this->travel(31)->minutes();
    $this->actingAs($workspace->owner)->getJson(panelSettingsUrl($workspace, 'panel-update'))
        ->assertJsonPath('update.status', 'failed')
        ->assertJsonPath('updater', false);
    expect($stuck->fresh()->error)->toContain('/var/log/serveros-panel-update.log');
});

test('an update that lands on a release newer than the one asked for is done', function () {
    selfHostedPanel();
    $workspace = Workspace::factory()->create();
    PanelUpdates::check();
    updaterRuns();
    $this->actingAs($workspace->owner)->post(panelSettingsUrl($workspace, 'panel-update'))->assertSessionHasNoErrors();
    $update = PanelUpdate::query()->sole();
    $this->artisan('panel:update-claim')->assertSuccessful();

    file_put_contents($this->versionFile, "1.4.0.1\n");
    $this->artisan('panel:update-finished', ['update' => $update->id])->assertSuccessful();

    expect($update->fresh())->status->toBe('done')->version->toBe('1.4.0.1')->error->toBeNull()
        ->and(Activity::query()->where('action', 'panel.update_failed')->exists())->toBeFalse()
        ->and(ActivityLine::sentence(Activity::query()->where('action', 'panel.updated')->sole()))->toBe('ServerOS is on 1.4.0.1, updated from 1.3.2');
});

test('a rollback that leaves the newer version running still failed', function () {
    selfHostedPanel();
    $update = PanelUpdate::query()->create(['version' => '1.3.1', 'from_version' => '1.3.2', 'status' => PanelUpdate::RUNNING, 'started_at' => now()]);

    $this->artisan('panel:update-finished', ['update' => $update->id])->assertSuccessful();

    expect($update->fresh())->status->toBe('failed')->error->toContain('came back on 1.3.2')
        ->and(PanelUpdates::props()['update']['status'])->toBe('failed');
});

test('an old failure is not shown once the panel runs that version or a newer one', function () {
    selfHostedPanel();
    PanelUpdate::query()->create(['version' => '1.4.0', 'from_version' => '1.3.2', 'status' => PanelUpdate::FAILED, 'error' => 'The panel came back on 1.4.0.1, not 1.4.0.', 'finished_at' => now()]);
    expect(PanelUpdates::props()['update']['status'])->toBe('failed');

    foreach (['1.4.0', '1.4.0.1'] as $version) {
        file_put_contents($this->versionFile, "{$version}\n");
        expect(PanelUpdates::props()['update'])->toBeNull();
    }
});

test('the install’s first account sees an update on the home dashboard until one is on its way', function () {
    selfHostedPanel();
    $workspace = Workspace::factory()->create();
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'admin']);
    $home = $workspace->url().'/';

    $this->actingAs($workspace->owner)->get($home)->assertInertia(fn (Assert $page) => $page->where('panelUpdate', null));

    PanelUpdates::check();
    updaterRuns();
    $this->actingAs($workspace->owner)->get($home)
        ->assertInertia(fn (Assert $page) => $page->where('panelUpdate', ['version' => '1.4.0', 'current' => '1.3.2']));
    $this->actingAs($member)->get($home)->assertInertia(fn (Assert $page) => $page->where('panelUpdate', null));

    $this->actingAs($workspace->owner)->post(panelSettingsUrl($workspace, 'panel-update'))->assertSessionHasNoErrors();
    $this->actingAs($workspace->owner)->get($home)->assertInertia(fn (Assert $page) => $page->where('panelUpdate', null));
});

test('only recent stable releases can be selected and the host claims the exact choice', function () {
    selfHostedPanel();
    $workspace = Workspace::factory()->create();
    updaterRuns();
    file_put_contents($this->versionFile, '4.1.0');
    Http::swap(new Factory);
    Http::fake([PANEL_RELEASES => Http::response([
        ['tag_name' => 'v2026.12.15'],
        ['tag_name' => 'v4.1.0'],
        ['tag_name' => '2026.12.15.1'],
        ['tag_name' => 'v2026.12.16', 'draft' => true],
        ['tag_name' => 'v2026.12.17', 'prerelease' => true],
        ['tag_name' => "v2026.12.18\n"],
        ['tag_name' => 'v2026.12.15'],
    ])]);
    PanelUpdates::check();
    panelReleases('', reachable: false);
    PanelUpdates::check();
    $url = panelSettingsUrl($workspace, 'panel-update');
    $this->actingAs($workspace->owner)->getJson($url)
        ->assertJsonPath('latest.version', '2026.12.15.1')
        ->assertJsonPath('upgrades', ['2026.12.15.1', '2026.12.15'])
        ->assertJsonPath('reached', false);

    foreach (['4.1.0', '2026.12.16', '2026.12.17', '2026.12.99', 'latest', '1.2.3;exit'] as $version) {
        $this->post($url, ['version' => $version, 'confirm_rollback' => true])->assertSessionHasErrors('update');
    }
    $this->post($url, ['version' => ['2026.12.15']])->assertSessionHasErrors('version');
    expect(PanelUpdate::count())->toBe(0);
    $this->post($url, ['version' => '2026.12.15'])->assertSessionHasNoErrors();
    $update = PanelUpdate::sole();
    $this->artisan('panel:update-claim')->expectsOutput("{$update->id} 2026.12.15")->assertSuccessful();
    file_put_contents($this->versionFile, '2026.12.15');
    $this->artisan('panel:update-finished', ['update' => $update->id])->assertSuccessful();
    expect($update->fresh())->status->toBe('done')->version->toBe('2026.12.15');
});

test('on the latest version only the previous release can be rolled back to, with confirmation', function (bool $later) {
    selfHostedPanel();
    $workspace = Workspace::factory()->create();
    updaterRuns();
    file_put_contents($this->versionFile, '2026.12.15.1');
    Http::swap(new Factory);
    Http::fake([PANEL_RELEASES => Http::response([
        ['tag_name' => 'v4.1.0'],
        ['tag_name' => 'v2026.12.15'],
        ['tag_name' => 'v2026.12.15.1'],
    ])]);
    PanelUpdates::check();
    $url = panelSettingsUrl($workspace, 'panel-update');
    $choice = ['version' => '2026.12.15', 'confirm_rollback' => true];
    if ($later) {
        $choice['run_at'] = now()->addHour()->toISOString();
    }
    $admin = User::factory()->create();
    $workspace->members()->attach($admin, ['role' => 'admin']);
    $this->actingAs($admin)->post($url, $choice)->assertNotFound();
    $this->actingAs($workspace->owner)->getJson($url)
        ->assertJsonPath('available', false)
        ->assertJsonPath('rollback', '2026.12.15');
    $this->post($url)->assertSessionHasErrors('update');
    $this->post($url, ['confirm_rollback' => false] + $choice)->assertSessionHasErrors('update');
    $this->post($url, ['version' => '4.1.0', 'confirm_rollback' => true])->assertSessionHasErrors('update');
    expect(PanelUpdate::count())->toBe(0);
    $this->post($url, $choice)->assertSessionHasNoErrors();
    $update = PanelUpdate::sole();
    if ($later) {
        expect(PanelUpdates::claim())->toBeNull();
        $this->travel(1)->hour();
    }
    $this->artisan('panel:update-claim')->expectsOutput("{$update->id} 2026.12.15")->assertSuccessful();
})->with([false, true]);

test('a scheduled update waits until its UTC start and blocks other requests', function () {
    selfHostedPanel();
    $workspace = Workspace::factory()->create();
    PanelUpdates::check();
    updaterRuns();
    $url = panelSettingsUrl($workspace, 'panel-update');
    $due = now()->addDay()->startOfMinute();
    $this->actingAs($workspace->owner)->post($url, ['run_at' => $due->copy()->setTimezone('Asia/Kolkata')->toIso8601String()])
        ->assertSessionHasNoErrors();
    $update = PanelUpdate::sole();
    expect($update->run_at->equalTo($due))->toBeTrue()
        ->and(PanelUpdates::notice())->toBeNull();
    $this->post($url)->assertSessionHasErrors('update');

    $this->travelTo($due->copy()->subSecond());
    expect(PanelUpdates::claim())->toBeNull();
    $this->getJson($url)->assertJsonPath('update.status', 'requested')->assertJsonPath('update.runAt', $due->toIso8601String());

    $this->travelTo($due);
    $this->artisan('panel:update-claim')->expectsOutput("{$update->id} 1.4.0")->assertSuccessful();
    $this->post("{$url}/{$update->id}/cancel")->assertSessionHasErrors('update');
    expect($update->refresh()->status)->toBe(PanelUpdate::RUNNING);
});

test('an invalid, past or distant start never queues an immediate update', function () {
    selfHostedPanel();
    $workspace = Workspace::factory()->create();
    PanelUpdates::check();
    updaterRuns();
    foreach (['invalid', now()->subMinute()->toISOString(), now()->addDays(31)->toISOString()] as $time) {
        $this->actingAs($workspace->owner)->post(panelSettingsUrl($workspace, 'panel-update'), ['run_at' => $time])
            ->assertSessionHasErrors('run_at');
    }
    expect(PanelUpdate::count())->toBe(0);
});

test('only an install admin can cancel a waiting schedule and release its slot', function () {
    selfHostedPanel();
    $workspace = Workspace::factory()->create();
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'admin']);
    PanelUpdates::check();
    updaterRuns();
    $update = PanelUpdates::request($workspace, $workspace->owner, runAt: now()->addHour());
    $url = panelSettingsUrl($workspace, "panel-update/{$update->id}/cancel");
    $this->actingAs($member)->post($url)->assertNotFound();
    expect($update->refresh()->status)->toBe(PanelUpdate::REQUESTED);
    $this->actingAs($workspace->owner)->post($url)->assertSessionHasNoErrors();
    expect($update->refresh()->status)->toBe(PanelUpdate::CANCELLED);
    $this->travel(1)->hour();
    expect(PanelUpdates::claim())->toBeNull();
    $immediate = PanelUpdates::request($workspace, $workspace->owner);
    expect($immediate->run_at)->toBeNull()
        ->and(PanelUpdates::cancel($immediate))->toBeFalse()
        ->and(PanelUpdates::claim()?->id)->toBe($immediate->id);
});

test('only one install-wide request can be submitted and validation releases the lock', function () {
    selfHostedPanel();
    $workspace = Workspace::factory()->create();
    $other = Workspace::factory()->create();
    PanelUpdates::check();
    updaterRuns();

    $submit = fn () => PanelUpdates::request($other, $other->owner);
    PanelUpdate::creating(function (PanelUpdate $pending) use ($submit, $workspace) {
        if ($pending->workspace_id !== $workspace->id) {
            return;
        }
        expect($submit)->toThrow(RuntimeException::class, 'An update is already on its way.');
    });

    $update = PanelUpdates::request($workspace, $workspace->owner, runAt: now()->addHour());
    expect($submit)->toThrow(RuntimeException::class, 'An update is already on its way.');
    expect(PanelUpdate::sole()->id)->toBe($update->id);
    expect(PanelUpdates::cancel($update))->toBeTrue();
    expect($submit()->workspace_id)->toBe($other->id);
});

test('expiry respects a cancellation made after selection', function () {
    selfHostedPanel();
    $workspace = Workspace::factory()->create();
    PanelUpdates::check();
    updaterRuns();
    $update = PanelUpdates::request($workspace, $workspace->owner, runAt: now()->addHour());
    $this->travel(91)->minutes();

    PanelUpdate::retrieved(function (PanelUpdate $selected) {
        if ($selected->status === PanelUpdate::REQUESTED) {
            PanelUpdates::cancel($selected);
        }
    });
    PanelUpdates::expireStale();

    expect($update->refresh()->status)->toBe(PanelUpdate::CANCELLED)
        ->and($update->error)->toBeNull()
        ->and(Activity::where('action', 'panel.update_failed')->count())->toBe(0);
});

test('a missed schedule expires thirty minutes after its start', function () {
    selfHostedPanel();
    $workspace = Workspace::factory()->create();
    PanelUpdates::check();
    updaterRuns();
    $update = PanelUpdates::request($workspace, $workspace->owner, runAt: now()->addHour());
    $this->travel(89)->minutes();
    PanelUpdates::expireStale();
    expect($update->refresh()->status)->toBe(PanelUpdate::REQUESTED);
    $this->travel(2)->minutes();
    expect(PanelUpdates::claim())->toBeNull()
        ->and($update->refresh()->status)->toBe(PanelUpdate::FAILED);
});

test('the update says what changes in every version on the way, and what a step back would undo', function () {
    selfHostedPanel();
    config(['serveros.updates.version_file' => $file = tempnam(sys_get_temp_dir(), 'version')]);
    file_put_contents($file, '1.1.0');
    $release = fn (string $tag, string $change) => ['tag_name' => $tag, 'html_url' => "https://github.com/serveroshq/panel/releases/tag/{$tag}", 'published_at' => '2026-12-30T09:00:00Z', 'body' => "## Changes\n\n- {$change}, by @someone\n\n## Upgrading\n\n- Click Update"];
    Http::swap(new Factory);
    Http::fake([PANEL_RELEASES => Http::response([$release('v1.3.0', 'Three'), $release('v1.2.0', 'Two'), $release('v1.1.0', 'One'), $release('v1.0.0', 'Zero')])]);
    PanelUpdates::check();

    $props = PanelUpdates::props();
    unlink($file);
    expect($props['rollback'])->toBe('1.0.0')
        ->and(array_column($props['notes'], 'changes', 'version'))->toBe(['1.3.0' => ['Three'], '1.2.0' => ['Two'], '1.1.0' => ['One']]);
});
