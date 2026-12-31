<?php

use App\Models\AccountEvent;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\MachineSample;
use App\Models\Monitor;
use App\Models\User;
use App\Models\WidgetDevice;
use App\Models\Workspace;
use App\Support\Admin\Impersonation;
use App\Support\Widgets\WidgetDevices;
use Illuminate\Testing\TestResponse;

/** @return array{0: Workspace, 1: User} */
function widgetWorkspace(string $name = 'Acme'): array
{
    $workspace = Workspace::factory()->create(['name' => $name, 'slug' => strtolower($name)]);

    return [$workspace, $workspace->owner];
}

function widgetKey(User $user, string $name = 'iPhone'): string
{
    return test()->actingAs($user)->postJson('/settings/widgets', ['name' => $name])->assertOk()->json('key');
}

function widgets(string $key, string $path = ''): TestResponse
{
    return test()->withToken($key)->getJson('/api/app/widgets'.$path);
}

function liveMachine(Workspace $workspace, array $more = []): Machine
{
    return Machine::factory()->for($workspace)->create([
        'name' => 'web-1', 'uid' => fake()->uuid(), 'last_seen_at' => now(), 'cpu_percent' => 41.6, 'memory_used_mb' => 1024,
        'facts' => ['memory_bytes' => 4 * 1024 ** 3], 'disk_percent' => 63, ...$more,
    ]);
}

test('the app gets one key for a phone and keeps it, and signing out empties the widgets', function () {
    [, $user] = widgetWorkspace();
    $key = widgetKey($user);
    expect($key)->toStartWith('sow_')
        ->and(WidgetDevice::query()->sole())->user_id->toBe($user->id)->name->toBe('iPhone')
        ->and(WidgetDevice::query()->value('token_hash'))->not->toContain($key);
    widgets($key)->assertOk();

    // The next start of the app has one already.
    $this->postJson('/settings/widgets', ['current' => $key])->assertOk()->assertExactJson(['key' => null]);
    expect(WidgetDevice::query()->count())->toBe(1)
        ->and(AccountEvent::query()->where('event', 'widgets.on')->sole()->meta)->toMatchArray(['name' => 'iPhone']);

    $this->post('/logout');
    widgets($key)->assertUnauthorized();
});

test('a phone someone else signs in on shows their servers, and no longer the first person’s', function () {
    [, $first] = widgetWorkspace();
    [, $second] = widgetWorkspace('Birch');
    $old = widgetKey($first);
    $this->flushSession();

    $new = $this->actingAs($second)->postJson('/settings/widgets', ['current' => $old])->assertOk()->json('key');
    expect($new)->not->toBeNull();
    widgets($old)->assertUnauthorized();
    widgets($new, '/choices')->assertOk()->assertJsonPath('workspaces.0.id', 'birch');
});

test('a phone signed out from somewhere else shows nothing any more', function () {
    [, $user] = widgetWorkspace();
    $here = widgetKey($user);
    $id = WidgetDevice::query()->sole()->id;
    $lost = WidgetDevice::query()->create(['user_id' => $user->id, 'token_hash' => 'lost']);
    WidgetDevice::query()->create(['user_id' => $user->id, 'token_hash' => 'other']);

    WidgetDevices::forgetSession(base64_encode((string) json_encode([WidgetDevices::SESSION => [$lost->id, $user->id]])));
    expect(WidgetDevice::query()->pluck('token_hash')->all())->not->toContain('lost');

    // "Sign out everywhere else" keeps the phone it's pressed on.
    $this->delete('/settings/sessions')->assertRedirect();
    expect(WidgetDevice::query()->pluck('id')->all())->toBe([$id]);

    $user->signOutEverywhere();
    widgets($here)->assertUnauthorized();
});

test('a key nobody used for months, a wrong one and a suspended account’s get nothing', function () {
    [, $user] = widgetWorkspace();
    $key = widgetKey($user);
    widgets('sow_'.str_repeat('a', 48))->assertUnauthorized();
    $this->flushHeaders()->getJson('/api/app/widgets')->assertUnauthorized();

    $user->forceFill(['suspended_at' => now()])->save();
    widgets($key)->assertUnauthorized();
    $user->forceFill(['suspended_at' => null])->save();

    $this->travel(WidgetDevices::IDLE_DAYS + 1)->days();
    widgets($key)->assertUnauthorized();
});

test('a key opens nothing else, and staff viewing an account can’t get one', function () {
    [$workspace, $user] = widgetWorkspace();
    $key = widgetKey($user);
    $this->flushSession();
    auth()->guard('web')->logout();
    app('auth')->forgetGuards();
    $this->withToken($key)->getJson('/api/v1/workspace')->assertUnauthorized();
    $this->withToken($key)->getJson('/api/metrics')->assertUnauthorized();
    $this->withToken($key)->getJson(route('workspace.home', ['workspace' => $workspace->slug]))->assertUnauthorized();

    $staff = User::factory()->create(['is_admin' => true]);
    $this->flushHeaders()->actingAs($user)->withSession([Impersonation::KEY => $staff->id])->postJson('/settings/widgets')->assertForbidden();
});

test('the widgets offer what someone can open, and find it by name', function () {
    [$workspace, $user] = widgetWorkspace();
    [$other] = widgetWorkspace('Birch');
    $web = liveMachine($workspace);
    liveMachine($workspace, ['name' => 'db-1']);
    liveMachine($other, ['name' => 'secret-1']);
    Monitor::query()->forceCreate(['workspace_id' => $workspace->id, 'name' => 'Shop', 'type' => 'http', 'url' => 'https://shop.test']);
    $key = widgetKey($user);

    widgets($key, '/choices')->assertOk()
        ->assertExactJson([
            'workspaces' => [['id' => 'acme', 'name' => 'Acme']],
            'machines' => [
                ['id' => Machine::query()->where('name', 'db-1')->value('id'), 'name' => 'db-1', 'workspace' => 'acme', 'workspaceName' => 'Acme'],
                ['id' => $web->id, 'name' => 'web-1', 'workspace' => 'acme', 'workspaceName' => 'Acme'],
            ],
            'monitors' => [['id' => Monitor::query()->value('id'), 'name' => 'Shop', 'workspace' => 'acme', 'workspaceName' => 'Acme']],
        ]);
    widgets($key, '/choices?q=WEB')->assertJsonCount(1, 'machines')->assertJsonCount(0, 'monitors');
});

test('a widget reads the machines it was given, and never someone else’s', function () {
    [$workspace, $user] = widgetWorkspace();
    [$other] = widgetWorkspace('Birch');
    $web = liveMachine($workspace);
    $gone = liveMachine($workspace, ['name' => 'db-1', 'last_seen_at' => now()->subHour()]);
    $secret = liveMachine($other, ['name' => 'secret-1']);
    MachineSample::record($web, [['ts' => now()->subHour()->getTimestamp(), 'cpu' => 30.0, 'mem' => 2048, 'disk' => 62]]);
    $key = widgetKey($user);

    $machines = widgets($key, "?machines={$web->id},{$gone->id},{$secret->id},x")->assertOk()->assertJsonCount(2, 'machines')->json('machines');
    $found = collect($machines)->keyBy('name');
    expect($found['web-1'])->toMatchArray(['state' => 'online', 'cpu' => 42, 'memory' => 25, 'disk' => 63, 'path' => "/acme/machines/{$web->id}"])
        ->and($found['web-1']['history']['cpu'])->toContain(30)->toHaveCount(30)
        ->and($found['web-1']['history']['memory'])->toContain(50)
        ->and($found['db-1'])->toMatchArray(['state' => 'offline', 'cpu' => null, 'memory' => null]);
});

test('a widget reads a monitor with its last day and its uptime', function () {
    [$workspace, $user] = widgetWorkspace();
    $monitor = Monitor::query()->forceCreate([
        'workspace_id' => $workspace->id, 'name' => 'Shop', 'type' => 'http', 'url' => 'https://shop.test', 'status' => 'up',
        'last_response_ms' => 120, 'daily' => [now()->toDateString() => [200, 199, 24000]],
    ]);
    foreach ([100, 140] as $ms) {
        $monitor->checks()->create(['checked_at' => now()->subMinutes(5), 'ok' => true, 'response_ms' => $ms]);
    }

    $read = widgets(widgetKey($user), "?monitors={$monitor->id}")->assertOk()->json('monitors.0');
    expect($read)->toMatchArray(['state' => 'up', 'ms' => 120, 'uptime' => 99.5, 'path' => "/acme/monitors/{$monitor->id}"])
        ->and($read['history'])->toHaveCount(30)
        ->and(last($read['history']))->toBe(120);
});

test('a widget reads how a workspace is doing: what’s wrong, what’s busy and what was deployed', function () {
    [$workspace, $user] = widgetWorkspace();
    $web = liveMachine($workspace, ['cpu_percent' => 12]);
    liveMachine($workspace, ['name' => 'db-1', 'cpu_percent' => 88]);
    $gone = liveMachine($workspace, ['name' => 'old-1', 'last_seen_at' => now()->subHour()]);
    DaemonJob::query()->forceCreate(['id' => (string) str()->uuid(), 'machine_id' => $web->id, 'user_id' => $user->id, 'kind' => 'deploy', 'service' => 'shop', 'state' => 'succeeded', 'command' => []]);

    $read = widgets(widgetKey($user), '?workspaces=acme,birch')->assertOk()->assertJsonCount(1, 'workspaces')->json('workspaces.0');
    expect($read['machines'])->toBe(['total' => 3, 'online' => 2])
        ->and($read['problems']['critical'])->toBe(1)
        ->and($read['problems']['list'][0])->toMatchArray(['title' => 'old-1 stopped reporting', 'path' => "/acme/machines/{$gone->id}"])
        ->and(array_column($read['busiest'], 'name'))->toBe(['old-1', 'db-1', 'web-1'])
        ->and($read['deploys'][0])->toMatchArray(['name' => 'shop', 'machine' => 'web-1', 'state' => 'succeeded', 'rollback' => false, 'path' => '/acme/deployments']);
});

test('a workspace someone left, or can’t open without two-factor, is left out', function () {
    [$workspace] = widgetWorkspace();
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);
    $key = widgetKey($member);
    widgets($key, '/choices')->assertJsonCount(1, 'workspaces');

    $workspace->forceFill(['require_two_factor' => true])->save();
    widgets($key, '/choices')->assertJsonCount(0, 'workspaces');
    $workspace->forceFill(['require_two_factor' => false])->save();

    $workspace->members()->detach($member);
    widgets($key, '/choices')->assertJsonCount(0, 'workspaces');
    widgets($key, '?workspaces=acme')->assertJsonCount(0, 'workspaces');
});

test('the app gives its key up when it’s pointed at another panel', function () {
    [, $user] = widgetWorkspace();
    $key = widgetKey($user);
    $this->withToken($key)->deleteJson('/api/app/widgets')->assertOk();
    widgets($key)->assertUnauthorized();
});
