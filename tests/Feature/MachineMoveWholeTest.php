<?php

use App\Enums\Plan;
use App\Events\MachinesSwapped;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Integration;
use App\Models\IntegrationDnsRecord;
use App\Models\IntegrationServer;
use App\Models\Machine;
use App\Models\MachineMove;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use App\Support\Backups\ReceiverKey;
use App\Support\DaemonJobQueue;
use App\Support\Integrations\Cloudflare\CloudflareDns;
use App\Support\Machines\MachineMoves;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeCloudflare;

const WHOLE_PUBLIC_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIwholewholewholewholewholewholewholewhole serveros-backups';

const WHOLE_HOST_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIdestinationhostkeydestinationhostkey';

/** @return array<string, mixed> what a daemon says about its machine */
function wholeFacts(string $hostname, int $boot, array $more = []): array
{
    return ['hostname' => $hostname, 'os' => 'ubuntu', 'os_version' => '24.04', 'arch' => 'x86_64', 'boot_ts' => $boot, 'memory_bytes' => 8 << 30, ...$more];
}

/**
 * Two machines in one workspace: move-test-a runs an app ServerOS deployed
 * and is in use, move-test-b is fresh, with the same OS and room to spare.
 *
 * @return array{0: Workspace, 1: Machine, 2: Machine, 3: string}
 */
function wholeSetup(): array
{
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    config()->set('serveros.moves', true);
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    app()->instance(ReceiverKey::class, new class extends ReceiverKey
    {
        public function generate(): array
        {
            return ['private' => "-----BEGIN OPENSSH PRIVATE KEY-----\nwhole-private\n-----END OPENSSH PRIVATE KEY-----\n", 'public' => WHOLE_PUBLIC_KEY];
        }
    });

    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $from = Machine::factory()->for($workspace)->create(['name' => 'move-test-a', 'ip_address' => '203.0.113.10', 'provider' => 'Hetzner']);
    $from->forceFill([
        'uid' => (string) Str::uuid(),
        'certificate_serial' => 'aaaa1111',
        'region' => 'fsn1',
        'last_seen_at' => now(),
        'connected_at' => now()->subDay(),
        'daemon_version' => 'v0.1.1-pre.62',
        'facts' => wholeFacts('move-test-a', 1_700_000_000, ['hosting' => ['provider' => 'Hetzner', 'region' => 'fsn1']]),
        'disks' => [['mount' => '/', 'used' => 30 << 30, 'total' => 80 << 30]],
        'disk_percent' => 38,
        'app_settings' => ['shop' => ['deploy_on_push' => true]],
        'backup_schedule' => 'daily',
        'alert_state' => ['disk' => 1_700_000_000, 'services' => ['down' => ['docker:web' => 1_700_000_000]]],
        'inventory' => ['services' => [
            ['key' => 'docker:web', 'name' => 'serveros-shop-aaaaaaaaaaaa', 'kind' => 'app', 'status' => 'running', 'managed' => true, 'origin' => 'created', 'details' => ['managed' => 'true', 'backup' => 'tar']],
            ['key' => 'systemd:nginx.service', 'name' => 'nginx', 'kind' => 'web_server', 'status' => 'running', 'details' => ['unit' => 'nginx.service']],
        ]],
        'traffic_sites' => ['at' => 1_700_000_000, 'sites' => [['site' => 'nginx.blog', 'server' => 'nginx', 'names' => ['blog.example.org', '_', 'localhost']]]],
    ])->save();
    DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $from->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'shop', 'state' => 'succeeded',
        'command' => ['job' => ['type' => 'deploy', 'service' => 'shop', 'repo' => 'https://github.com/acme/shop', 'commit' => str_repeat('a', 40), 'domains' => ['shop.example.com'], 'port' => 3000]],
    ]);

    $to = Machine::factory()->for($workspace)->create(['name' => 'move-test-b', 'ip_address' => '203.0.113.20', 'provider' => 'DigitalOcean']);
    $to->forceFill([
        'uid' => (string) Str::uuid(),
        'certificate_serial' => 'bbbb2222',
        'region' => 'lon1',
        'last_seen_at' => now(),
        'connected_at' => now()->subHour(),
        'daemon_version' => 'v0.1.1-pre.62',
        'facts' => wholeFacts('move-test-b', 1_700_050_000, ['hosting' => ['provider' => 'DigitalOcean', 'region' => 'lon1']]),
        'disks' => [['mount' => '/', 'used' => 3 << 30, 'total' => 160 << 30]],
        'disk_percent' => 2,
        'inventory' => ['services' => [
            // What a fresh cloud machine runs of its own: none of it counts.
            ['key' => 'systemd:qemu-guest-agent.service', 'name' => 'qemu-guest-agent', 'kind' => 'other', 'status' => 'running', 'details' => ['origin' => 'distribution package']],
            ['key' => 'systemd:docker.service', 'name' => 'docker', 'kind' => 'other', 'status' => 'running', 'details' => ['origin' => 'distribution package']],
        ], 'listeners' => []],
    ])->save();

    return [$workspace, $from->fresh(), $to->fresh(), $workspace->url('machines/'.$from->id)];
}

/** @return list<DaemonJob> */
function wholeJobs(Machine $machine, string $kind): array
{
    return DaemonJob::query()->where('machine_id', $machine->id)->where('kind', $kind)->oldest()->get()->all();
}

/**
 * Finishes a job the way its machine does: reported to the gateway by the
 * daemon that has it, which runs everything that follows a finished job.
 *
 * @param  array<string, mixed>  $result
 */
function wholeFinish(DaemonJob $job, string $state = 'succeeded', array $result = [], ?string $error = null): void
{
    $job->refresh();
    test()->withHeaders(['X-Gateway-Secret' => 'test-gateway-secret'])
        ->postJson('/api/gateway/machines/'.$job->machine->uid.'/ingest', ['envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => array_filter([
            'job_id' => $job->id, 'state' => $state, 'result' => $result, 'error' => $error === null ? null : ['message' => $error],
        ], fn ($v) => $v !== null)]]])->assertOk();
}

/** @param  array<string, mixed>  $facts */
function wholeHello(string $serial, string $uid, array $facts): TestResponse
{
    return test()->postJson('/api/gateway/hello', [
        'serial' => $serial,
        'hello' => ['machine_id' => $uid, 'daemon_version' => 'v0.1.1-pre.62', 'supported_majors' => [1], 'facts' => $facts],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
}

/** @return array{0: Workspace, 1: Machine, 2: Machine, 3: string, 4: MachineMove} a whole-machine move with its copy made */
function wholeReady(?Closure $before = null): array
{
    [$workspace, $from, $to, $url] = wholeSetup();
    if ($before !== null) {
        $before($workspace, $from, $to);
    }
    test()->actingAs($workspace->owner)->postJson($url.'/moves', ['to' => $to->id])->assertAccepted()->assertJsonPath('mode', 'machine');
    $move = MachineMove::query()->sole();
    wholeFinish(wholeJobs($to, 'clone_receiver')[0], result: [
        'user' => 'serveros-clone', 'host_key' => WHOLE_HOST_KEY, 'staging' => '/var/lib/serveros/clone/root',
        'free_bytes' => 157 << 30, 'os' => ['id' => 'ubuntu', 'version_id' => '24.04'], 'arch' => 'x86_64',
    ]);
    wholeFinish(wholeJobs($from, 'clone_send')[0], result: ['stopped' => [], 'bytes' => 31 << 30, 'files' => 412_000, 'seconds' => 1800]);

    return [$workspace, $from, $to, $url, $move->refresh()];
}

/** Switched over up to the destination's restart: the last copy is made and put in place. */
function wholeRestarting(?Closure $before = null): array
{
    [$workspace, $from, $to, $url, $move] = wholeReady($before);
    test()->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/switch')->assertOk()->assertJsonPath('state', 'switching');
    wholeFinish(wholeJobs($from, 'clone_send')[1], result: ['stopped' => ['docker.service', 'nginx.service', 'cron.service'], 'bytes' => 2 << 30, 'files' => 900, 'seconds' => 40]);
    wholeFinish(wholeJobs($to, 'clone_apply')[0], result: ['files' => 412_100, 'stopped' => ['docker.service'], 'rebooting' => true]);

    return [$workspace, $from, $to, $url, $move->refresh()];
}

/** The destination comes back from its restart, a minute later, and says hello. */
function wholeBack(Machine $to): TestResponse
{
    test()->travel(1)->minutes();

    return wholeHello((string) $to->certificate_serial, (string) $to->uid, wholeFacts('move-test-b', 1_700_090_000, ['hosting' => ['provider' => 'DigitalOcean', 'region' => 'lon1']]));
}

/** @return array{0: Workspace, 1: Machine, 2: Machine, 3: string, 4: MachineMove, 5: array{a: string, b: string}} */
function wholeSwitched(?Closure $before = null): array
{
    [$workspace, $from, $to, $url, $move] = wholeRestarting($before);
    $uids = ['a' => (string) $from->uid, 'b' => (string) $to->uid];
    wholeBack($to)->assertJsonPath('machine_id', $uids['b']);
    expect($move->refresh()->state)->toBe('switched');

    return [$workspace, $from->refresh(), $to->refresh(), $url, $move, $uids];
}

/** @return list<array<string, mixed>> what the panel asked the gateway to do, with the uid of the machine it went to */
function wholeControls(string $type): array
{
    return collect(Http::recorded())->map(fn ($pair) => $pair[0])
        ->filter(fn (Request $r) => str_ends_with($r->url(), '/control') && ($r->data()['control']['type'] ?? null) === $type)
        ->map(fn (Request $r) => ['uid' => Str::between($r->url(), '/machines/', '/control'), ...$r->data()['control']])
        ->values()->all();
}

function wholeCloudflare(Workspace $workspace): FakeCloudflare
{
    $cloudflare = FakeCloudflare::install(strict: false);
    $cloudflare->zone('example.com');
    $workspace->integrations()->create([
        'provider' => 'cloudflare', 'label' => 'Acme', 'credentials' => ['token' => FakeCloudflare::TOKEN],
        'fingerprint' => Integration::fingerprintOf('cloudflare', ['token' => FakeCloudflare::TOKEN]),
        'meta' => ['account' => 'Acme', 'zones' => 1], 'status' => Integration::CONNECTED, 'last_checked_at' => now(),
    ]);

    return $cloudflare;
}

test('a fresh machine with the same OS and room to spare takes the whole machine, and the check says what that means', function () {
    [$workspace, , $to, $url] = wholeSetup();

    $check = $this->actingAs($workspace->owner)->postJson($url.'/move-check', ['to' => $to->id])->assertOk()->json();

    expect($check['mode'])->toBe('machine')
        ->and($check['machine']['ready'])->toBeTrue()
        ->and($check['machine']['blocking'])->toBe([])
        ->and(implode("\n", $check['machine']['warnings']))
        ->toContain('move-test-b takes move-test-a’s users, SSH keys and firewall rules, and keeps its own kernel, network settings and hostname.')
        ->toContain('The old machine is kept as “move-test-a (old)”, stopped')
        ->toContain('Point shop.example.com, blog.example.org at 203.0.113.20 once it has switched over.')
        // Moving only the apps is still checked as before.
        ->and($check['ready'])->toBeTrue()
        ->and(array_column($check['apps'], 'name'))->toBe(['shop']);
    expect(DaemonJob::query()->where('kind', '!=', 'deploy')->exists())->toBeFalse();
});

test('a destination that isn’t fresh, has another OS or too little disk, or an old daemon keeps a move to the apps, and says why', function (Closure $change, string $reason) {
    [$workspace, $from, $to, $url] = wholeSetup();
    $change($from, $to);

    $check = $this->actingAs($workspace->owner)->postJson($url.'/move-check', ['to' => $to->id])->assertOk()->json();

    expect($check['mode'])->toBe('apps')
        ->and($check['machine']['ready'])->toBeFalse()
        ->and(implode("\n", $check['machine']['blocking']))->toContain($reason);
})->with([
    'another OS release' => [fn (Machine $from, Machine $to) => $to->forceFill(['facts' => wholeFacts('move-test-b', 1, ['os_version' => '22.04'])])->save(),
        'move-test-a runs ubuntu 24.04 x86_64 and move-test-b runs ubuntu 22.04 x86_64.'],
    'another architecture' => [fn (Machine $from, Machine $to) => $to->forceFill(['facts' => wholeFacts('move-test-b', 1, ['arch' => 'aarch64'])])->save(),
        'move-test-b runs ubuntu 24.04 aarch64'],
    'a container' => [fn (Machine $from, Machine $to) => $to->forceFill(['inventory' => ['services' => [['key' => 'docker:abc', 'name' => 'redis', 'kind' => 'cache', 'status' => 'running', 'details' => []]]]])->save(),
        'move-test-b already runs redis. A whole machine moves only to a fresh one'],
    'a web server' => [fn (Machine $from, Machine $to) => $to->forceFill(['inventory' => ['services' => [['key' => 'systemd:nginx.service', 'name' => 'nginx', 'kind' => 'web_server', 'status' => 'running', 'details' => ['origin' => 'distribution package']]]]])->save(),
        'move-test-b already runs nginx.'],
    'a unit of someone’s own' => [fn (Machine $from, Machine $to) => $to->forceFill(['inventory' => ['services' => [['key' => 'systemd:worker.service', 'name' => 'worker', 'kind' => 'other', 'status' => 'running', 'details' => ['origin' => 'user-created unit']]]]])->save(),
        'move-test-b already runs worker.'],
    'an app ServerOS deployed' => [fn (Machine $from, Machine $to) => DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $to->id, 'kind' => 'deploy', 'service' => 'blog', 'state' => 'succeeded', 'command' => ['job' => []]]),
        'ServerOS has deployed apps on move-test-b.'],
    'an app deployed since its last scan' => [function (Machine $from, Machine $to) {
        $to->forceFill(['inventory_scanned_at' => now()->subHour()])->save();
        DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $to->id, 'kind' => 'deploy', 'service' => 'blog', 'state' => 'succeeded', 'command' => ['job' => []], 'finished_at' => now()->subMinutes(5)]);
    }, 'ServerOS has deployed apps on move-test-b.'],
    'not scanned yet' => [fn (Machine $from, Machine $to) => $to->forceFill(['inventory' => null])->save(),
        'ServerOS doesn’t know what move-test-b runs yet.'],
    'too little disk' => [fn (Machine $from, Machine $to) => $to->forceFill(['disks' => [['mount' => '/', 'used' => 2 << 30, 'total' => 34 << 30]]])->save(),
        'move-test-b has 32 GB free, and everything on move-test-a takes 30 GB. Pick a machine with more disk.'],
    // Every real filesystem comes along, a data disk under /mnt too; a separate /boot stays behind.
    'a data disk on the source' => [fn (Machine $from, Machine $to) => $from->forceFill(['disks' => [
        ['mount' => '/', 'used' => 30 << 30, 'total' => 80 << 30],
        ['mount' => '/boot', 'used' => 1 << 30, 'total' => 2 << 30],
        ['mount' => '/mnt/data', 'used' => 120 << 30, 'total' => 200 << 30],
    ]])->save(), 'move-test-b has 157 GB free, and everything on move-test-a takes 150 GB.'],
    // The copy lands where the receiver keeps it: room on another disk doesn't count.
    'room only on another disk' => [fn (Machine $from, Machine $to) => $to->forceFill(['disks' => [
        ['mount' => '/', 'used' => 3 << 30, 'total' => 20 << 30],
        ['mount' => '/mnt/volume', 'used' => 0, 'total' => 500 << 30],
    ]])->save(), 'move-test-b has 17 GB free, and everything on move-test-a takes 30 GB.'],
    'an older daemon' => [fn (Machine $from, Machine $to) => $from->forceFill(['daemon_version' => 'v0.1.1-pre.61'])->save(),
        'move-test-a’s daemon is too old to copy a whole machine.'],
    'an offline destination' => [fn (Machine $from, Machine $to) => $to->forceFill(['last_seen_at' => now()->subMinutes(5)])->save(),
        'move-test-b is offline'],
]);

test('a panel that turns whole-machine moves off keeps every move to the apps', function () {
    [$workspace, , $to, $url] = wholeSetup();
    config()->set('daemon.machine_clone_since', '');

    $check = $this->actingAs($workspace->owner)->postJson($url.'/move-check', ['to' => $to->id])->assertOk()->json();
    expect($check['mode'])->toBe('apps')
        ->and(DaemonJobQueue::canCloneMachine($to))->toBeFalse();
});

test('a whole machine is copied while it runs, then switched over: last copy, put in place, restarted, and the new machine takes over', function () {
    Event::fake([MachinesSwapped::class]);
    [$workspace, $from, $to, $url] = wholeSetup();
    $uids = ['a' => (string) $from->uid, 'b' => (string) $to->uid];

    $started = $this->actingAs($workspace->owner)->postJson($url.'/moves', ['to' => $to->id])->assertAccepted()->json();
    expect($started)->toMatchArray(['mode' => 'machine', 'state' => 'copying'])
        ->and($started['clone']['step'])->toBe('receiver')
        ->and(json_encode($started))->not->toContain('whole-private')
        ->and(Activity::query()->where('action', 'machine.move_start')->sole()->meta)->toMatchArray(['to' => 'move-test-b', 'mode' => 'machine'])
        ->and(ActivityLine::describe(Activity::query()->where('action', 'machine.move_start')->sole(), false)['verb'])->toBe('started moving')
        // Nothing of the apps is deployed: the copy brings everything.
        ->and(DaemonJob::query()->where('machine_id', $to->id)->where('kind', 'deploy')->exists())->toBeFalse();

    $receiver = wholeJobs($to, 'clone_receiver');
    expect($receiver)->toHaveCount(1)
        ->and($receiver[0]->command['job'])->toBe(['type' => 'clone_receiver', 'public_key' => WHOLE_PUBLIC_KEY])
        ->and($receiver[0]->command['timeout_secs'])->toBe(600);
    wholeFinish($receiver[0], result: [
        'user' => 'serveros-clone', 'host_key' => WHOLE_HOST_KEY, 'staging' => '/var/lib/serveros/clone/root',
        'free_bytes' => 157 << 30, 'os' => ['id' => 'ubuntu', 'version_id' => '24.04'], 'arch' => 'x86_64',
    ]);

    // The first copy, while everything runs, into the destination's staging folder with its host key pinned.
    $send = wholeJobs($from, 'clone_send');
    expect($send)->toHaveCount(1)
        ->and($send[0]->command['job'])->toMatchArray([
            'type' => 'clone_send', 'host' => '203.0.113.20', 'port' => 22, 'user' => 'serveros-clone',
            'host_key' => WHOLE_HOST_KEY, 'final' => false,
        ])
        ->and($send[0]->command['job']['private_key'])->toContain('whole-private')
        // A copy can take hours.
        ->and($send[0]->command['timeout_secs'])->toBe(6 * 3600);
    $send[0]->forceFill(['state' => 'running', 'progress' => 42, 'phase' => 'copying'])->save();
    $shown = $this->actingAs($workspace->owner)->getJson($url.'/moves/'.MachineMove::query()->sole()->id)->json();
    expect($shown['clone'])->toMatchArray(['step' => 'sending', 'progress' => 42]);
    wholeFinish($send[0], result: ['stopped' => [], 'bytes' => 31 << 30, 'files' => 412_000, 'seconds' => 1800]);

    $move = MachineMove::query()->sole();
    $shown = $this->actingAs($workspace->owner)->getJson($url.'/moves/'.$move->id)->json();
    expect($shown['state'])->toBe('ready')
        ->and($shown['clone'])->toMatchArray(['step' => 'ready', 'copied' => ['bytes' => 31 << 30, 'files' => 412_000], 'oldName' => 'move-test-a (old)'])
        ->and($shown['clone']['domains'])->toMatchArray(['tunnel' => false, 'cloudflare' => [], 'manual' => ['shop.example.com', 'blog.example.org']])
        ->and($shown['can'])->toMatchArray(['switch' => true, 'cancel' => true, 'rollBack' => false]);

    // The switch-over: the last copy stops the writers first.
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/switch')->assertOk()->assertJsonPath('state', 'switching');
    $final = wholeJobs($from, 'clone_send')[1];
    expect($final->command['job']['final'])->toBeTrue()
        ->and($final->command['timeout_secs'])->toBe(6 * 3600)
        ->and(ActivityLine::describe(Activity::query()->where('action', 'machine.move_switch')->sole(), false)['verb'])->toBe('switched over');
    wholeFinish($final, result: ['stopped' => ['docker.service', 'nginx.service', 'cron.service'], 'bytes' => 2 << 30, 'files' => 900, 'seconds' => 40]);

    // Then the destination puts it in place and restarts.
    $apply = wholeJobs($to, 'clone_apply');
    expect($apply)->toHaveCount(1)
        ->and($apply[0]->command['job'])->toBe(['type' => 'clone_apply', 'reboot' => true])
        ->and($apply[0]->command['timeout_secs'])->toBe(30 * 60);
    wholeFinish($apply[0], result: ['files' => 412_100, 'stopped' => ['docker.service'], 'rebooting' => true]);
    $shown = $this->actingAs($workspace->owner)->getJson($url.'/moves/'.$move->id)->json();
    expect($shown['clone'])->toMatchArray(['step' => 'rebooting', 'stopped' => 3, 'lastCopy' => ['bytes' => 2 << 30, 'files' => 900]])
        ->and($shown['clone']['backBy'])->not->toBeNull();

    // A hello from before the restart doesn't count.
    $this->travel(10)->seconds();
    wholeHello('bbbb2222', $uids['b'], wholeFacts('move-test-b', 1_700_050_000));
    expect($move->refresh()->state)->toBe('switching');

    // Back from the restart: the rows swap, before anything it reports.
    wholeBack($to)->assertJsonPath('machine_id', $uids['b']);
    expect($move->refresh())->state->toBe('switched')->switched_at->not->toBeNull()
        ->and($from->refresh())->name->toBe('move-test-a')->uid->toBe($uids['b'])->certificate_serial->toBe('bbbb2222')->ip_address->toBe('203.0.113.20')
        ->provider->toBe('DigitalOcean')->region->toBe('lon1')
        ->and($to->refresh())->name->toBe('move-test-a (old)')->uid->toBe($uids['a'])->certificate_serial->toBe('aaaa1111')->ip_address->toBe('203.0.113.10')
        ->provider->toBe('Hetzner');
    Event::assertDispatched(MachinesSwapped::class);

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/finish')->assertOk()->assertJsonPath('state', 'completed');
    expect(Machine::query()->whereKey($to->id)->exists())->toBeTrue()
        ->and(MachineMoves::active($from))->toBeNull()
        ->and(ActivityLine::describe(Activity::query()->where('action', 'machine.move_finish')->sole(), false)['verb'])->toBe('finished moving');
});

test('after the swap each daemon finds its own row: the source keeps its name, apps and settings on the new hardware', function () {
    [$workspace, $from, $to, $url, $move] = wholeRestarting();
    $server = IntegrationServer::query()->create([
        'integration_id' => $workspace->integrations()->create([
            'provider' => 'hetzner', 'label' => 'Hetzner', 'credentials' => ['token' => 'x'], 'fingerprint' => 'hetzner-x',
            'meta' => [], 'status' => Integration::CONNECTED,
        ])->id,
        'machine_id' => $from->id, 'server_id' => '42', 'name' => 'move-test-a',
    ]);
    // A job each daemon has when the rows swap, and one the panel still holds for the source.
    $onOld = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $from->id, 'kind' => 'discover', 'state' => 'running', 'command' => ['job' => ['type' => 'discover']]]);
    $held = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $from->id, 'kind' => 'deploy', 'service' => 'shop', 'state' => 'queued', 'held' => true, 'command' => ['job' => ['type' => 'deploy', 'service' => 'shop']]]);
    $uids = ['a' => (string) $from->uid, 'b' => (string) $to->uid];

    wholeBack($to);
    [$from, $to] = [$from->refresh(), $to->refresh()];

    // The source's row: its role, now on the new hardware.
    expect($from)->name->toBe('move-test-a')->uid->toBe($uids['b'])->ip_address->toBe('203.0.113.20')
        ->and($from->app_settings)->toBe(['shop' => ['deploy_on_push' => true]])
        ->and($from->backup_schedule)->toBe('daily')
        ->and($from->inventory['services'][0]['key'])->toBe('docker:web')
        ->and($from->facts['hostname'])->toBe('move-test-b')
        ->and($from->disks)->toBe([['mount' => '/', 'used' => 3 << 30, 'total' => 160 << 30]])
        // Its services' alerts stay; the old disk's alert goes with the old disk.
        ->and($from->alert_state)->toBe(['services' => ['down' => ['docker:web' => 1_700_000_000]]])
        ->and($to->alert_state)->toBe(['disk' => 1_700_000_000])
        ->and(DaemonJob::query()->where('machine_id', $from->id)->where('kind', 'deploy')->where('state', 'succeeded')->exists())->toBeTrue()
        ->and($onOld->refresh()->machine_id)->toBe($to->id)
        ->and($held->refresh()->machine_id)->toBe($from->id)
        ->and($server->refresh()->machine_id)->toBe($to->id)
        ->and($from->rescan_wanted_at)->not->toBeNull()
        // Its policy goes to the daemon it has now.
        ->and(collect(wholeControls('reconfigure'))->pluck('uid')->all())->toContain($uids['b'], $uids['a']);

    // Each daemon's next hello and report land on the row that describes its hardware now.
    wholeHello('bbbb2222', $uids['b'], wholeFacts('move-test-b', 1_700_090_000))->assertJsonPath('machine_id', $uids['b']);
    wholeHello('aaaa1111', $uids['a'], wholeFacts('move-test-a', 1_700_000_000))->assertJsonPath('machine_id', $uids['a']);
    expect($from->refresh()->facts['hostname'])->toBe('move-test-b')
        ->and($to->refresh()->facts['hostname'])->toBe('move-test-a');
    $this->withHeaders(['X-Gateway-Secret' => 'test-gateway-secret'])
        ->postJson('/api/gateway/machines/'.$uids['a'].'/ingest', ['envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => ['job_id' => $onOld->id, 'state' => 'succeeded']]]])
        ->assertOk();
    expect($onOld->refresh()->state)->toBe('succeeded');

    // A job sent to the source now goes to the new hardware's daemon.
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    app(DaemonJobQueue::class)->queue($from, $workspace->owner, 'discover', ['type' => 'discover'], null);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/machines/'.$uids['b']) && ($r->data()['command']['job']['type'] ?? null) === 'discover');
});

test('Cloudflare records of the source point at its new address after the swap, and back on a rollback', function () {
    $cloudflare = null;
    [$workspace, $from, $to, $url, $move] = wholeSwitched(function (Workspace $workspace, Machine $from) use (&$cloudflare) {
        $cloudflare = wholeCloudflare($workspace);
        app(CloudflareDns::class)->point($from, 'shop', ['shop.example.com']);
    });
    expect($cloudflare->recordsNamed('shop.example.com'))->toHaveCount(1)
        ->and($cloudflare->recordsNamed('shop.example.com')[0]['content'])->toBe('203.0.113.20')
        ->and(IntegrationDnsRecord::query()->sole()->machine_id)->toBe($from->id);

    $shown = $this->actingAs($workspace->owner)->getJson($url.'/moves/'.$move->id)->json();
    expect($shown['clone']['domains'])->toBe(['tunnel' => false, 'cloudflare' => ['shop.example.com'], 'manual' => ['blog.example.org']])
        ->and($shown['from']['address'])->toBe('203.0.113.20');

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/rollback')->assertOk();
    expect($cloudflare->recordsNamed('shop.example.com')[0]['content'])->toBe('203.0.113.10');
});

test('a source with a Cloudflare Tunnel needs no DNS change', function () {
    [$workspace, , $to, $url] = wholeSetup();
    Machine::query()->where('name', 'move-test-a')->sole()->forceFill(['tunnel' => ['provider' => 'cloudflare', 'tunnel_id' => 'abc', 'state' => 'connected', 'plain_http' => true, 'since' => now()->toIso8601String()]])->save();

    $check = $this->actingAs($workspace->owner)->postJson($url.'/move-check', ['to' => $to->id])->json();
    expect(implode("\n", $check['machine']['warnings']))->toContain('Cloudflare Tunnel, which moves with everything else, so DNS needs no change')
        ->not->toContain('Point shop.example.com');
});

test('a last copy that fails stops the switch-over with nothing changed, and is sent again on a retry', function () {
    [$workspace, $from, $to, $url, $move] = wholeReady();
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/switch')->assertOk();

    wholeFinish(wholeJobs($from, 'clone_send')[1], 'failed', error: 'rsync: connection unexpectedly closed (code 12)');
    $shown = $this->actingAs($workspace->owner)->getJson($url.'/moves/'.$move->id)->json();
    expect($shown['state'])->toBe('failed')
        ->and($shown['error'])->toContain('The last copy failed: rsync: connection unexpectedly closed (code 12)')
        ->and($shown['error'])->toContain('move-test-a starts what it stopped again, so nothing has changed.')
        ->and($shown['can'])->toMatchArray(['retry' => true, 'rollBack' => true, 'cancel' => false])
        ->and(wholeJobs($to, 'clone_apply'))->toBe([]);

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/retry')->assertOk()->assertJsonPath('state', 'switching');
    $sends = wholeJobs($from, 'clone_send');
    expect($sends)->toHaveCount(3)
        ->and($sends[2]->command['job']['final'])->toBeTrue();

    // Rolled back instead: nothing was stopped or put in place, so the destination only clears the copy.
    wholeFinish($sends[2], 'failed', error: 'rsync: no space left on device');
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/rollback')->assertOk()->assertJsonPath('state', 'rolling_back');
    expect(wholeJobs($from, 'clone_start'))->toBe([])
        ->and(wholeJobs($to, 'clone_stop'))->toBe([]);
    $cleanup = wholeJobs($to, 'clone_cleanup');
    expect($cleanup)->toHaveCount(1)
        ->and($cleanup[0]->command['job'])->toBe(['type' => 'clone_cleanup', 'public_key' => WHOLE_PUBLIC_KEY]);
    wholeFinish($cleanup[0]);
    expect($move->refresh())->state->toBe('rolled_back')->error->toBeNull();
});

test('a destination that doesn’t come back from its restart in time fails the move, which is waited for again on a retry', function () {
    [$workspace, $from, $to, $url, $move] = wholeRestarting();

    $this->travel(11)->minutes();
    app(MachineMoves::class)->tick(CarbonImmutable::now());
    expect($move->refresh())->state->toBe('failed')
        ->and($move->error)->toBe('move-test-b didn’t come back within 10 minutes of restarting. Check it at your provider. Once it’s back, try again, or roll back to start move-test-a’s services again.')
        ->and($from->refresh()->name)->toBe('move-test-a')
        ->and($to->refresh()->name)->toBe('move-test-b');

    // A hello now, while the move has failed, swaps nothing on its own.
    $uid = (string) $to->uid;
    wholeBack($to);
    expect($move->refresh()->state)->toBe('failed')
        ->and($to->refresh()->uid)->toBe($uid);

    // Tried again: it's back, so it takes over.
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/retry')->assertOk()->assertJsonPath('state', 'switched');
    expect($from->refresh()->uid)->toBe($uid)
        ->and($to->refresh()->name)->toBe('move-test-a (old)');
});

test('rolling back before the swap starts what the last copy stopped and stops the new machine', function () {
    [$workspace, $from, $to, $url, $move] = wholeRestarting();
    $uids = ['a' => (string) $from->uid, 'b' => (string) $to->uid];

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/rollback')->assertOk()->assertJsonPath('state', 'rolling_back');

    $start = wholeJobs($from, 'clone_start');
    $stop = wholeJobs($to, 'clone_stop');
    expect($start)->toHaveCount(1)
        ->and($start[0]->command['job'])->toBe(['type' => 'clone_start', 'units' => ['docker.service', 'nginx.service', 'cron.service']])
        ->and($stop)->toHaveCount(1)
        ->and($stop[0]->command['job'])->toBe(['type' => 'clone_stop', 'disable' => true])
        ->and(wholeJobs($to, 'clone_cleanup'))->toHaveCount(1)
        ->and(array_map(fn (DaemonJob $job) => $job->command['timeout_secs'], [$start[0], $stop[0], wholeJobs($to, 'clone_cleanup')[0]]))->toBe([300, 300, 300]);

    wholeFinish($start[0], result: ['started' => ['docker.service', 'nginx.service'], 'failed' => [['unit' => 'cron.service', 'error' => 'Unit cron.service not found.']]]);
    expect($move->refresh()->state)->toBe('rolling_back');
    wholeFinish($stop[0], result: ['stopped' => ['docker.service']]);
    wholeFinish(wholeJobs($to, 'clone_cleanup')[0], result: ['removed' => true]);

    expect($move->refresh())->state->toBe('rolled_back')
        ->and($move->error)->toBe('These didn’t start on move-test-a, so start them yourself: cron.service: Unit cron.service not found.')
        ->and($from->refresh()->uid)->toBe($uids['a'])
        ->and($to->refresh()->uid)->toBe($uids['b'])
        ->and($to->name)->toBe('move-test-b');

    // The new machine, back from its restart later, stays as it is: nothing swaps.
    wholeBack($to);
    expect($to->refresh()->uid)->toBe($uids['b']);
});

test('rolling back after the swap swaps back, starts the old machine and stops the new one', function () {
    [$workspace, $from, $to, $url, $move, $uids] = wholeSwitched();
    expect($from->uid)->toBe($uids['b']);
    // The old machine's daemon kept reporting, to the row it has now.
    $to->forceFill(['last_seen_at' => now()])->save();

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/rollback')->assertOk();

    // The rows are as they were, the destination with its own name again.
    expect($from->refresh())->uid->toBe($uids['a'])->ip_address->toBe('203.0.113.10')->name->toBe('move-test-a')
        ->and($to->refresh())->uid->toBe($uids['b'])->ip_address->toBe('203.0.113.20')->name->toBe('move-test-b');

    // The old machine starts what stopped, through the daemon it has; the new one stops everything.
    $start = wholeJobs($from, 'clone_start')[0];
    $stop = wholeJobs($to, 'clone_stop')[0];
    wholeFinish($start, result: ['started' => ['docker.service', 'nginx.service', 'cron.service'], 'failed' => []]);
    wholeFinish($stop, result: ['stopped' => ['docker.service', 'nginx.service']]);
    wholeFinish(wholeJobs($to, 'clone_cleanup')[0], result: ['removed' => true]);
    expect(collect(Http::recorded())->map(fn ($pair) => $pair[0]->url())->filter(fn (string $u) => str_contains($u, '/machines/'.$uids['a']))->isNotEmpty())->toBeTrue()
        ->and($move->refresh())->state->toBe('rolled_back')->error->toBeNull();
});

test('a rollback while the new machine is offline ends once the old one is back up, and stops the new one when it returns', function () {
    [$workspace, $from, $to, $url, $move] = wholeRestarting();
    $to->forceFill(['disconnected_at' => now()])->save();

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/rollback')->assertOk();
    expect(wholeJobs($to, 'clone_stop'))->toBe([]);
    wholeFinish(wholeJobs($from, 'clone_start')[0], result: ['started' => ['docker.service', 'nginx.service', 'cron.service'], 'failed' => []]);
    expect($move->refresh())->state->toBe('rolled_back')
        ->and($move->error)->toBe('move-test-b is offline. ServerOS stops everything the copy started on it once it’s back.');

    // Its hello brings the stop.
    wholeBack($to);
    $stop = wholeJobs($to, 'clone_stop');
    expect($stop)->toHaveCount(1);
    wholeFinish($stop[0]);
    wholeFinish(wholeJobs($to, 'clone_cleanup')[0]);
    expect($move->refresh())->state->toBe('rolled_back')->error->toBeNull();
});

test('cancelling stops a copy on its way and clears the copy off the destination', function () {
    [$workspace, $from, $to, $url] = wholeSetup();
    $this->actingAs($workspace->owner)->postJson($url.'/moves', ['to' => $to->id])->assertAccepted();
    $move = MachineMove::query()->sole();
    wholeFinish(wholeJobs($to, 'clone_receiver')[0], result: [
        'user' => 'serveros-clone', 'host_key' => WHOLE_HOST_KEY, 'free_bytes' => 157 << 30, 'os' => ['id' => 'ubuntu', 'version_id' => '24.04'], 'arch' => 'x86_64',
    ]);
    $send = wholeJobs($from, 'clone_send')[0];
    $send->forceFill(['state' => 'running', 'acknowledged_at' => now()])->save();

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/cancel')->assertOk()->assertJsonPath('state', 'cancelled');

    expect($send->refresh()->state)->toBe('cancelled')
        ->and(wholeControls('cancel_job'))->toHaveCount(1)
        ->and(wholeControls('cancel_job')[0])->toMatchArray(['uid' => $from->uid, 'job_id' => $send->id]);
    $cleanup = wholeJobs($to, 'clone_cleanup');
    expect($cleanup)->toHaveCount(1)
        ->and($cleanup[0]->command['job'])->toBe(['type' => 'clone_cleanup', 'public_key' => WHOLE_PUBLIC_KEY]);

    // One that fails is sent again on the tick, then left to the person.
    wholeFinish($cleanup[0], 'failed', error: 'rm: cannot remove: Device or resource busy');
    app(MachineMoves::class)->tick(CarbonImmutable::now());
    $again = wholeJobs($to, 'clone_cleanup');
    expect($again)->toHaveCount(2);
    wholeFinish($again[1]);
    expect($move->refresh()->clone['cleanup']['state'])->toBe('done')
        ->and($move->error)->toBeNull()
        ->and(MachineMoves::active($from))->toBeNull();
});

test('a receiver on another OS release or with too little room stops the move before anything is copied', function () {
    [$workspace, $from, $to, $url] = wholeSetup();
    $this->actingAs($workspace->owner)->postJson($url.'/moves', ['to' => $to->id])->assertAccepted();
    $move = MachineMove::query()->sole();

    wholeFinish(wholeJobs($to, 'clone_receiver')[0], result: [
        'user' => 'serveros-clone', 'host_key' => WHOLE_HOST_KEY, 'free_bytes' => 10 << 30, 'os' => ['id' => 'ubuntu', 'version_id' => '24.04'], 'arch' => 'x86_64',
    ]);

    expect($move->refresh())->state->toBe('failed')
        ->and($move->error)->toBe('move-test-b has 10 GB free, and everything on move-test-a takes 30 GB. Pick a machine with more disk.')
        ->and(wholeJobs($from, 'clone_send'))->toBe([]);
});

test('nothing deploys on the destination during the move, or on the source while it switches over', function () {
    [$workspace, $from, $to, $url, $move] = wholeReady();
    $deploy = fn (Machine $machine) => app(DaemonJobQueue::class)->deploy($machine, $workspace->owner, ['type' => 'deploy', 'service' => 'shop', 'repo' => 'https://github.com/acme/shop', 'commit' => str_repeat('b', 40)]);

    expect(fn () => $deploy($to))->toThrow(RuntimeException::class, 'move-test-b is taking everything on move-test-a in a move.');
    // While copying, the source still deploys: the last copy takes it along.
    expect($deploy($from)->kind)->toBe('deploy');

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/switch')->assertOk();
    expect(fn () => $deploy($from))->toThrow(RuntimeException::class, 'move-test-a is switching over to move-test-b in a move.')
        ->and(MachineMoves::scalingRefusal($from, 'shop'))->toBe('move-test-a is switching over to move-test-b in a move. Try again once it has switched over or rolled back.')
        ->and(MachineMoves::busy($to, $from))->toBe('move-test-a is moving to move-test-b. Finish that move first.')
        ->and(MachineMoves::blocksRemoval($to))->not->toBeNull();
});

test('a move of only the apps is still there for a machine that could move whole', function () {
    [$workspace, $from, $to, $url] = wholeSetup();

    $started = $this->actingAs($workspace->owner)->postJson($url.'/moves', ['to' => $to->id, 'mode' => 'apps'])->assertAccepted()->json();

    expect($started)->toMatchArray(['mode' => 'apps', 'state' => 'copying', 'clone' => null])
        ->and(array_column($started['apps'], 'name'))->toBe(['shop'])
        ->and(wholeJobs($to, 'clone_receiver'))->toBe([])
        ->and(DaemonJob::query()->where('machine_id', $to->id)->where('kind', 'deploy')->count())->toBe(1);

    $this->actingAs($workspace->owner)->postJson($url.'/moves', ['to' => $to->id, 'mode' => 'whatever'])->assertJsonValidationErrors('mode');
});

test('a whole-machine move refuses to start when the destination doesn’t qualify', function () {
    [$workspace, , $to, $url] = wholeSetup();
    $to->forceFill(['facts' => wholeFacts('move-test-b', 1, ['os_version' => '22.04'])])->save();

    $this->actingAs($workspace->owner)->postJson($url.'/moves', ['to' => $to->id, 'mode' => 'machine'])
        ->assertStatus(409)->assertJsonPath('error', 'move-test-a runs ubuntu 24.04 x86_64 and move-test-b runs ubuntu 22.04 x86_64. A whole machine moves only to one with the same OS release and architecture.');
    expect(MachineMove::query()->exists())->toBeFalse();
});

test('a long copy isn’t given up on while it’s quiet, only once its own time is up', function () {
    [$workspace, $from, $to, $url] = wholeSetup();
    $this->actingAs($workspace->owner)->postJson($url.'/moves', ['to' => $to->id])->assertAccepted();
    $move = MachineMove::query()->sole();
    wholeFinish(wholeJobs($to, 'clone_receiver')[0], result: [
        'user' => 'serveros-clone', 'host_key' => WHOLE_HOST_KEY, 'free_bytes' => 157 << 30, 'os' => ['id' => 'ubuntu', 'version_id' => '24.04'], 'arch' => 'x86_64',
    ]);
    $send = wholeJobs($from, 'clone_send')[0];
    $send->forceFill(['state' => 'running'])->save();

    // An hour without a word, and the source missed its last poll: still copying.
    $this->travel(1)->hours();
    Machine::query()->whereKey($to->id)->update(['last_seen_at' => now()]);
    app(MachineMoves::class)->tick(CarbonImmutable::now());
    expect($move->refresh()->state)->toBe('copying')
        ->and($send->refresh()->isStale())->toBeFalse();

    // Past its six hours and a margin: the move stops waiting.
    $this->travel(5)->hours();
    $this->travel(16)->minutes();
    Machine::query()->whereKey([$from->id, $to->id])->update(['last_seen_at' => now()]);
    app(MachineMoves::class)->tick(CarbonImmutable::now());

    expect($move->refresh())->state->toBe('failed')
        ->and($move->error)->toContain('move-test-a stopped reporting on the job');
});

test('the copy is sent as the account the receiver names, and a receiver that names none stops the move', function () {
    [$workspace, $from, $to, $url] = wholeSetup();
    $this->actingAs($workspace->owner)->postJson($url.'/moves', ['to' => $to->id])->assertAccepted();
    $move = MachineMove::query()->sole();
    $said = ['host_key' => WHOLE_HOST_KEY, 'free_bytes' => 157 << 30, 'os' => ['id' => 'ubuntu', 'version_id' => '24.04'], 'arch' => 'x86_64'];

    wholeFinish(wholeJobs($to, 'clone_receiver')[0], result: ['user' => 'copy-in', ...$said]);
    expect(wholeJobs($from, 'clone_send')[0]->command['job']['user'])->toBe('copy-in');

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/cancel')->assertOk();
    $this->actingAs($workspace->owner)->postJson($url.'/moves', ['to' => $to->id])->assertAccepted();
    $again = MachineMove::query()->latest('id')->first();
    wholeFinish(wholeJobs($to, 'clone_receiver')[1], result: $said);

    expect($again->refresh())->state->toBe('failed')
        ->and($again->error)->toBe('move-test-b didn’t say which account to send the copy to.')
        ->and(wholeJobs($from, 'clone_send'))->toHaveCount(1);
});

test('what a whole-machine move says comes in the person’s language', function () {
    $source = implode('', array_map(fn (string $file) => file_get_contents(app_path($file)), [
        'Support/Machines/MachineCloneCheck.php', 'Support/Machines/MachineClones.php', 'Support/Machines/MachineMoves.php',
    ]));
    preg_match_all("/(?:self::say|trans_choice|__)\\('([^']+)'/u", $source, $found);
    expect(count($found[1]))->toBeGreaterThan(30);
    foreach (['de', 'es', 'hi', 'zh-CN'] as $code) {
        $strings = json_decode((string) file_get_contents(lang_path("{$code}.json")), true);
        expect(array_values(array_diff($found[1], array_keys($strings))))->toBe([], "lang/{$code}.json doesn’t have every string of a whole-machine move");
    }
});

test('apps deployed on the destination and removed before its last scan don’t stop a whole-machine move', function () {
    [$workspace, $from, $to, $url] = wholeSetup();
    DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $to->id, 'kind' => 'deploy', 'service' => 'blog', 'state' => 'succeeded', 'command' => ['job' => []], 'finished_at' => now()->subDay()]);
    $to->forceFill(['inventory_scanned_at' => now()->subHour()])->save();

    $check = $this->actingAs($workspace->owner)->postJson($url.'/move-check', ['to' => $to->id])->assertOk()->json();

    expect($check['mode'])->toBe('machine')
        ->and($check['machine']['ready'])->toBeTrue();
});

test('a stopped one-shot unit from the provider’s image doesn’t stop a whole-machine move', function () {
    [$workspace, $from, $to, $url] = wholeSetup();
    $to->forceFill(['inventory' => ['services' => [
        ['key' => 'systemd:synteq-net-revision.service', 'name' => 'synteq-net-revision', 'kind' => 'other', 'status' => 'stopped', 'details' => ['origin' => 'user-created unit']],
        ['key' => 'systemd:qemu-guest-agent.service', 'name' => 'qemu-guest-agent', 'kind' => 'other', 'status' => 'running', 'details' => ['origin' => 'distribution package']],
    ]]])->save();

    $check = $this->actingAs($workspace->owner)->postJson($url.'/move-check', ['to' => $to->id])->assertOk()->json();

    expect($check['mode'])->toBe('machine')
        ->and($check['machine']['ready'])->toBeTrue();
});
