<?php

use App\Enums\Plan;
use App\Jobs\PointCloudflareDomains;
use App\Models\Activity;
use App\Models\AppDeployHook;
use App\Models\AppRemote;
use App\Models\BackupDestination;
use App\Models\DaemonJob;
use App\Models\DeploySource;
use App\Models\Integration;
use App\Models\IntegrationDnsRecord;
use App\Models\Machine;
use App\Models\MachineMove;
use App\Models\MachineMoveApp;
use App\Models\MachineMoveCopy;
use App\Models\Project;
use App\Models\ProjectNode;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use App\Support\Backups\BackupReceivers;
use App\Support\Backups\ReceiverKey;
use App\Support\DaemonGatewayClient;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\AppScaling;
use App\Support\Deploys\Autoscaler;
use App\Support\Integrations\Cloudflare\CloudflareDns;
use App\Support\Machines\MachineMoves;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeCloudflare;

/** @return array{0: Workspace, 1: Machine, 2: Machine, 3: string} */
function moveSetup(): array
{
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    config()->set('serveros.moves', true);
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);

    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $from = Machine::factory()->for($workspace)->create(['name' => 'old-box']);
    $from->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'daemon_version' => 'v0.1.1-pre.60',
        'facts' => ['arch' => 'x86_64', 'docker_version' => '27.0.1', 'memory_bytes' => 8 << 30],
        'memory_used_mb' => 2048,
        'disks' => [['mount' => '/', 'used' => 30 << 30, 'total' => 80 << 30]],
        'inventory' => ['services' => [
            ['key' => 'docker:web', 'name' => 'serveros-shop-aaaaaaaaaaaa', 'kind' => 'app', 'status' => 'running', 'managed' => true, 'origin' => 'created', 'details' => ['managed' => 'true', 'backup' => 'tar']],
            ['key' => 'docker:pg', 'name' => 'serveros-shopdb-postgres-1', 'kind' => 'database', 'status' => 'running', 'managed' => true, 'origin' => 'created', 'details' => ['managed' => 'true', 'compose_project' => 'serveros-shopdb', 'backup' => 'pg_dumpall']],
            ['key' => 'docker:legacy', 'name' => 'legacy-api', 'kind' => 'app', 'managed' => true, 'origin' => 'adopted', 'details' => ['managed' => 'true']],
            ['key' => 'systemd:nginx.service', 'name' => 'nginx', 'kind' => 'web_server', 'details' => []],
        ], 'scheduled' => [
            ['command' => 'curl -H "Authorization: Bearer s3cret-token" https://example.com/ping', 'schedule' => '0 3 * * *', 'source' => '/etc/crontab', 'user' => 'root'],
            ['command' => '/usr/bin/serverosd backfill', 'schedule' => '*/5 * * * *', 'source' => '/etc/cron.d/serveros', 'user' => 'root'],
        ]],
    ])->save();

    $to = Machine::factory()->for($workspace)->create(['name' => 'new-box']);
    $to->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'ip_address' => '203.0.113.20',
        'daemon_version' => 'v0.1.1-pre.60',
        'facts' => ['arch' => 'x86_64', 'docker_version' => '27.0.1', 'memory_bytes' => 16 << 30],
        'memory_used_mb' => 1024,
        'disks' => [['mount' => '/', 'used' => 5 << 30, 'total' => 160 << 30]],
        'inventory' => ['services' => [], 'listeners' => [['port' => 22, 'address' => '0.0.0.0', 'proto' => 'tcp']], 'firewall' => ['backend' => 'ufw', 'active' => true]],
    ])->save();

    moveDeploy($from, 'shop', [
        'repo' => 'https://github.com/acme/shop', 'commit' => str_repeat('a', 40), 'dockerfile' => 'Dockerfile',
        'env' => ['DB_PASSWORD' => 'hunter2-secret', 'APP_URL' => 'https://shop.example.com'],
        'files' => ['.env.production' => 'API_KEY=file-secret'],
        'domains' => ['shop.example.com'], 'port' => 3000,
        'health' => ['path' => '/up', 'expected_status' => 200, 'timeout_secs' => 30, 'retries' => 5],
    ]);
    moveDeploy($from, 'shopdb', [
        'repo' => '', 'commit' => 'stack', 'compose_file' => 'compose.yaml',
        'env' => ['POSTGRES_PASSWORD' => 'pg-secret'], 'port' => 5433,
    ]);

    return [$workspace, $from, $to, $workspace->url('machines/'.$from->id)];
}

/** @param  array<string, mixed>  $spec */
function moveDeploy(Machine $machine, string $app, array $spec): DaemonJob
{
    return DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'user_id' => $machine->workspace->owner_id,
        'kind' => 'deploy',
        'service' => $app,
        'state' => 'succeeded',
        'command' => ['job' => ['type' => 'deploy', 'service' => $app, ...$spec]],
    ]);
}

/** The machine is found to run something more: a release of an app, unless it's said otherwise. */
function moveFound(Machine $machine, string $app, array $service = []): void
{
    $inventory = $machine->inventory;
    $inventory['services'][] = ['key' => "docker:{$app}", 'name' => "serveros-{$app}-bbbbbbbbbbbb", 'kind' => 'app', 'managed' => true, 'origin' => 'created', 'details' => ['managed' => 'true'], ...$service];
    $machine->forceFill(['inventory' => $inventory])->save();
}

/** @param  list<array<string, mixed>>  $listeners */
function moveListeners(Machine $machine, array $listeners): void
{
    $machine->forceFill(['inventory' => [...$machine->inventory, 'listeners' => $listeners]])->save();
}

/** @return array{ready: bool, apps: list<array<string, mixed>>, blocking: list<string>, warnings: list<string>} */
function moveCheck(Workspace $workspace, string $url, Machine $to): array
{
    return test()->actingAs($workspace->owner)->postJson($url.'/move-check', ['to' => $to->id])->assertOk()->json();
}

test('the machine file describes what ServerOS deployed without any secret values', function () {
    [$workspace, $from, , $url] = moveSetup();

    $response = $this->actingAs($workspace->owner)->get($url.'/machine-file')
        ->assertOk()
        ->assertHeader('Content-Disposition', 'attachment; filename="old-box.serveros.json"');

    $file = $response->json();
    expect($file)->toMatchArray(['kind' => 'serveros-machine', 'version' => 1])
        ->and($file['machine'])->toMatchArray(['name' => 'old-box', 'arch' => 'x86_64', 'daemon_version' => 'v0.1.1-pre.60'])
        ->and(array_column($file['apps'], 'name'))->toBe(['shop', 'shopdb'])
        ->and($file['apps'][0])->toMatchArray([
            'source' => 'git', 'repo' => 'https://github.com/acme/shop', 'env' => ['APP_URL', 'DB_PASSWORD'],
            'files' => ['.env.production'], 'domains' => ['shop.example.com'], 'data' => ['tar'],
            'health' => ['path' => '/up', 'expected_status' => 200, 'timeout_secs' => 30, 'retries' => 5],
        ])
        ->and($file['apps'][0])->not->toHaveKey('services')
        ->and($file['apps'][1])->toMatchArray(['source' => 'stack', 'repo' => null, 'commit' => null, 'port' => 5433, 'data' => ['pg_dumpall']])
        ->and(array_column($file['not_moved'], 'key'))->toBe(['docker:legacy', 'systemd:nginx.service'])
        ->and($file['not_moved'][0]['reason'])->toContain('adopted')
        ->and($file['scheduled'])->toBe([['kind' => 'cron', 'schedule' => '0 3 * * *', 'user' => 'root', 'service' => null]]);

    $raw = $response->getContent();
    foreach (['hunter2-secret', 'file-secret', 'pg-secret', 's3cret-token'] as $secret) {
        expect($raw)->not->toContain($secret);
    }

    $activity = Activity::query()->where('action', 'machine.file')->sole();
    expect($activity->machine_id)->toBe($from->id)
        ->and(ActivityLine::describe($activity, false)['verb'])->toBe('downloaded the machine file of');
});

test('an uploaded app is described without the upload’s secret address', function () {
    [$workspace, $from, , $url] = moveSetup();
    moveDeploy($from, 'shop', ['repo' => 'https://panel.test/api/deploy-sources/'.str_repeat('t', 48).'.git', 'commit' => str_repeat('b', 40)])
        ->forceFill(['created_at' => now()->addMinute()])->save();

    $raw = $this->actingAs($workspace->owner)->get($url.'/machine-file')->assertOk()->getContent();

    expect(json_decode($raw, true)['apps'][0])->toMatchArray(['source' => 'upload', 'repo' => null])
        ->and($raw)->not->toContain(str_repeat('t', 48));
});

test('only people who manage machines can download the file or check a move', function () {
    [$workspace, , $to, $url] = moveSetup();
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);

    $this->actingAs($viewer)->get($url.'/machine-file')->assertForbidden();
    $this->actingAs($viewer)->postJson($url.'/move-check', ['to' => $to->id])->assertForbidden();
    expect(Activity::query()->where('action', 'machine.file')->exists())->toBeFalse();
});

test('a move is checked against a machine in the same workspace only', function () {
    [$workspace, $from, , $url] = moveSetup();
    $elsewhere = Machine::factory()->create();

    $this->actingAs($workspace->owner)->postJson($url.'/move-check', ['to' => $from->id])->assertJsonValidationErrors('to');
    $this->actingAs($workspace->owner)->postJson($url.'/move-check', ['to' => $elsewhere->id])->assertJsonValidationErrors('to');
});

test('a move onto a ready machine has no blockers, and says what won’t move', function () {
    [$workspace, , $to, $url] = moveSetup();

    $check = $this->actingAs($workspace->owner)->postJson($url.'/move-check', ['to' => $to->id])->assertOk()->json();

    expect($check['ready'])->toBeTrue()
        ->and($check['blocking'])->toBe([])
        ->and(array_column($check['apps'], 'name'))->toBe(['shop', 'shopdb'])
        ->and(implode("\n", $check['warnings']))
        ->toContain('shop keeps files outside its container')
        ->toContain('Point shop.example.com at new-box only when you switch over')
        ->toContain('2 services on old-box weren’t deployed by ServerOS')
        ->toContain('1 scheduled task on old-box won’t move');

    expect(DaemonJob::query()->where('kind', '!=', 'deploy')->exists())->toBeFalse();
    Http::assertNothingSent();
});

test('scheduled tasks a stock Ubuntu install and its packages set up don’t count as ones that won’t move', function () {
    [$workspace, $from, $to, $url] = moveSetup();
    $cron = fn (string $source, string $schedule, string $command, string $user = 'root') => compact('source', 'schedule', 'command', 'user');
    $periodic = fn (string $period, string $script) => $cron("/etc/cron.{$period}", "@{$period}", "/etc/cron.{$period}/{$script}");
    $timer = fn (string $unit, string $schedule) => ['source' => 'systemd-timer', 'schedule' => $schedule, 'command' => str_replace('.timer', '.service', $unit), 'unit' => $unit, 'description' => null];
    // What the daemon reports for a fresh Ubuntu 24.04 server with sysstat and PHP, plus one job of the person's own.
    $from->forceFill(['inventory' => [...$from->inventory, 'scheduled' => [
        $cron('/etc/crontab', '17 * * * *', 'cd / && run-parts --report /etc/cron.hourly'),
        $cron('/etc/crontab', '25 6 * * *', 'test -x /usr/sbin/anacron || { cd / && run-parts --report /etc/cron.daily; }'),
        $cron('/etc/crontab', '47 6 * * 7', 'test -x /usr/sbin/anacron || { cd / && run-parts --report /etc/cron.weekly; }'),
        $cron('/etc/crontab', '52 6 1 * *', 'test -x /usr/sbin/anacron || { cd / && run-parts --report /etc/cron.monthly; }'),
        ...array_map(fn (string $script) => $periodic('daily', $script), ['apport', 'apt-compat', 'dpkg', 'logrotate', 'man-db', 'sysstat']),
        $periodic('weekly', 'man-db'),
        $cron('/etc/cron.d/sysstat', '5-55/10 * * * *', 'command -v debian-sa1 > /dev/null && debian-sa1 1 1'),
        $cron('/etc/cron.d/sysstat', '59 23 * * *', 'command -v debian-sa1 > /dev/null && debian-sa1 60 2'),
        $cron('/etc/cron.d/php', '09,39 * * * *', '[ -x /usr/lib/php/sessionclean ] && if [ ! -d /run/systemd/system ]; then /usr/lib/php/sessionclean; fi'),
        $timer('apt-daily.timer', '*-*-* 6,18:00'),
        $timer('apt-daily-upgrade.timer', '*-*-* 6:00'),
        $timer('dpkg-db-backup.timer', 'daily'),
        $timer('e2scrub_all.timer', 'Sun *-*-* 03:10:00'),
        $timer('fstrim.timer', 'weekly'),
        $timer('fwupd-refresh.timer', '*-*-* 6,18:00'),
        $timer('logrotate.timer', 'daily'),
        $timer('man-db.timer', 'daily'),
        $timer('motd-news.timer', '*-*-* 6,18:00:00'),
        $timer('snapd.snap-repair.timer', '*-*-* 05:28'),
        $timer('sysstat-collect.timer', '*:00/10'),
        $timer('sysstat-summary.timer', '*-*-* 00:07:00'),
        $timer('ua-timer.timer', 'OnUnitActiveSec=6h'),
        $timer('update-notifier-download.timer', 'OnUnitActiveSec=1d'),
        $timer('update-notifier-motd.timer', 'OnUnitActiveSec=7d'),
        $cron('/etc/cron.d/serveros', '*/5 * * * *', '/usr/bin/serverosd backfill'),
        $cron('crontab:deploy', '* * * * *', 'cd /srv/shop && php artisan schedule:run >> /dev/null 2>&1', 'deploy'),
    ]]])->save();

    expect($this->actingAs($workspace->owner)->get($url.'/machine-file')->assertOk()->json('scheduled'))
        ->toBe([['kind' => 'cron', 'schedule' => '* * * * *', 'user' => 'deploy', 'service' => null]])
        ->and(implode("\n", moveCheck($workspace, $url, $to)['warnings']))->toContain('1 scheduled task on old-box won’t move.');

    // Only what's known to come with the OS is left out: a script or timer of the person's own,
    // or a run-parts line that runs something more, still counts.
    $from->forceFill(['inventory' => [...$from->inventory, 'scheduled' => [
        ...$from->inventory['scheduled'],
        $periodic('daily', 'backup-db'),
        $timer('backup.timer', 'daily'),
        $cron('/etc/crontab', '30 2 * * *', 'run-parts /etc/cron.daily && /usr/local/bin/sync-offsite'),
    ]]])->save();
    expect(implode("\n", moveCheck($workspace, $url, $to)['warnings']))->toContain('4 scheduled tasks on old-box won’t move.');
});

test('name and port clashes, a missing Docker and an offline machine block a move', function () {
    [$workspace, , $to, $url] = moveSetup();
    $to->forceFill([
        'last_seen_at' => now()->subMinutes(10),
        'facts' => ['arch' => 'aarch64'],
        'inventory' => ['services' => [
            ['key' => 'systemd:shop.service', 'name' => 'serveros-shop-cccccccccccc', 'kind' => 'app', 'details' => []],
        ], 'listeners' => [['port' => 5433, 'address' => '127.0.0.1', 'proto' => 'tcp']]],
    ])->save();

    $check = $this->actingAs($workspace->owner)->postJson($url.'/move-check', ['to' => $to->id])->assertOk()->json();

    expect($check['ready'])->toBeFalse()
        ->and(implode("\n", $check['blocking']))
        ->toContain('new-box is offline')
        ->toContain('Docker isn’t installed on new-box')
        ->toContain('Something called shop is already on new-box')
        ->toContain('Port 5433, which shopdb uses, is already taken on new-box')
        ->and(implode("\n", $check['warnings']))->toContain('old-box is x86_64 and new-box is aarch64');
});

test('a move warns about a smaller or older destination and blocks cleared uploads', function () {
    [$workspace, $from, $to, $url] = moveSetup();
    moveDeploy($from, 'shop', ['repo' => 'https://panel.test/api/deploy-sources/'.str_repeat('c', 48).'.git', 'commit' => str_repeat('b', 40)])
        ->forceFill(['created_at' => now()->addMinute()])->save();
    $to->forceFill([
        'daemon_version' => 'v0.1.1-pre.40',
        'facts' => ['arch' => 'x86_64', 'docker_version' => '27.0.1', 'memory_bytes' => 1 << 30],
        'disks' => [['mount' => '/', 'used' => 15 << 30, 'total' => 20 << 30]],
    ])->save();

    $check = $this->actingAs($workspace->owner)->postJson($url.'/move-check', ['to' => $to->id])->assertOk()->json();

    expect(implode("\n", $check['blocking']))->toContain('The code uploaded for shop has been cleared')
        ->and(implode("\n", $check['warnings']))
        ->toContain('new-box runs an older daemon (v0.1.1-pre.40)')
        ->toContain('new-box has less free memory than old-box uses now')
        ->toContain('new-box has less free disk than old-box uses now')
        ->and(implode("\n", $check['blocking']))->toContain('new-box’s daemon is too old to receive apps’ data');
});

/** An upload of the shop's code, deployed last on the machine. */
function moveUpload(Workspace $workspace, Machine $from, CarbonImmutable $expires): DeploySource
{
    $source = new DeploySource(['token' => Str::random(48), 'filename' => 'shop.zip', 'commit' => str_repeat('b', 40), 'size' => 10, 'received' => 10, 'status' => 'ready', 'expires_at' => $expires]);
    $source->forceFill(['workspace_id' => $workspace->id])->save();
    moveDeploy($from, 'shop', ['repo' => $source->repoUrl(), 'commit' => str_repeat('b', 40), 'dockerfile' => 'Dockerfile'])
        ->forceFill(['created_at' => now()->addMinute()])->save();

    return $source;
}

test('an upload past its expiry that hasn’t been pruned is still there to move', function () {
    [$workspace, $from, $to, $url] = moveSetup();
    $source = moveUpload($workspace, $from, CarbonImmutable::now()->subMinutes(20));
    $cleared = 'The code uploaded for shop has been cleared. Deploy it again on old-box first.';

    expect($source->usable())->toBeFalse()
        ->and(moveCheck($workspace, $url, $to)['blocking'])->not->toContain($cleared);

    // Prune keeps the upload an app was last deployed from.
    $this->artisan('deploy-sources:prune')->assertSuccessful();
    expect($source->fresh()?->usable())->toBeTrue()
        ->and(moveCheck($workspace, $url, $to)['blocking'])->not->toContain($cleared);

    // An upload that has stopped, or that's gone, has been cleared.
    $source->forceFill(['status' => 'failed'])->save();
    expect(moveCheck($workspace, $url, $to)['blocking'])->toContain($cleared);
    $source->delete();
    expect(moveCheck($workspace, $url, $to)['blocking'])->toContain($cleared);
});

test('a move keeps the upload it deploys from, so the destination can fetch it', function () {
    fakeMoveKeys();
    [$workspace, $from, $to, $url] = moveSetup();
    $source = moveUpload($workspace, $from, CarbonImmutable::now()->subMinutes(20));

    $this->actingAs($workspace->owner)->postJson($url.'/moves', ['to' => $to->id])->assertAccepted();

    $deploy = collect(moveJobs($to, 'deploy'))->firstWhere('service', 'shop');
    expect($deploy?->command['job']['repo'])->toBe($source->repoUrl())
        ->and($source->fresh()?->usable())->toBeTrue();
});

test('the settings page offers the workspace’s other machines to move to', function () {
    [$workspace, , $to, $url] = moveSetup();
    Machine::factory()->create(['name' => 'not-ours']);

    $this->actingAs($workspace->owner)->get($url.'/settings')
        ->assertInertia(fn (Assert $page) => $page->where('moveTargets', [['id' => $to->id, 'name' => 'new-box']]));
});

test('people who can’t manage machines aren’t sent the machines to move to', function () {
    [$workspace, , , $url] = moveSetup();
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);

    $this->actingAs($viewer)->get($url.'/settings')
        ->assertInertia(fn (Assert $page) => $page->where('canManage', false)->where('moveTargets', []));
});

test('an image app is described by its image, and takes no port of the machine', function () {
    [$workspace, $from, $to, $url] = moveSetup();
    $digest = 'sha256:'.str_repeat('b', 64);
    moveFound($from, 'hub');
    moveDeploy($from, 'hub', [
        'repo' => '', 'commit' => str_repeat('b', 40), 'dockerfile' => 'Dockerfile', 'port' => 80,
        'files' => ['Dockerfile' => "FROM docker.io/library/nginx:1.27@{$digest}\n"], 'env' => ['TOKEN' => 'image-secret'],
    ]);
    moveFound($from, 'ghcr');
    moveDeploy($from, 'ghcr', [
        'repo' => '', 'commit' => str_repeat('b', 40), 'port' => 80, 'files' => [],
        'build' => ['method' => 'image', 'image' => 'ghcr.io/acme/app:1.4', 'args' => ['KEY' => 'arg-secret']],
        'registries' => [['host' => 'ghcr.io', 'username' => 'acme', 'password' => 'registry-secret']],
    ]);
    moveListeners($to, [['port' => 80, 'address' => '0.0.0.0', 'proto' => 'tcp', 'exe' => '/usr/bin/caddy']]);

    $raw = $this->actingAs($workspace->owner)->get($url.'/machine-file')->assertOk()->getContent();
    $apps = array_column(json_decode($raw, true)['apps'], null, 'name');
    expect($apps['hub'])->toMatchArray(['source' => 'image', 'image' => 'nginx:1.27', 'digest' => $digest, 'repo' => null, 'commit' => null, 'build' => null, 'dockerfile' => null, 'files' => []])
        ->and($apps['ghcr'])->toMatchArray(['source' => 'image', 'image' => 'ghcr.io/acme/app:1.4', 'digest' => null])
        ->and($apps['shopdb'])->toMatchArray(['source' => 'stack', 'image' => null, 'digest' => null, 'build' => null]);
    foreach (['image-secret', 'arg-secret', 'registry-secret', 'FROM '] as $secret) {
        expect($raw)->not->toContain($secret);
    }

    $check = moveCheck($workspace, $url, $to);
    expect($check['ready'])->toBeTrue()
        ->and($check['blocking'])->toBe([])
        ->and(array_column($check['apps'], 'source', 'name'))->toMatchArray(['hub' => 'image', 'ghcr' => 'image']);
});

test('a code app is described with how it’s built, without what its build reads', function () {
    [$workspace, $from, , $url] = moveSetup();
    moveFound($from, 'api');
    moveDeploy($from, 'api', [
        'repo' => 'https://github.com/acme/api', 'commit' => str_repeat('b', 40),
        'build' => ['method' => 'railpack', 'install_command' => 'npm ci', 'build_command' => 'npm run build', 'start_command' => 'node server.js', 'args' => ['NPM_TOKEN' => 'arg-secret']],
    ]);
    moveFound($from, 'site');
    moveDeploy($from, 'site', [
        'repo' => 'https://github.com/acme/site', 'commit' => str_repeat('b', 40), 'dockerfile' => 'docker/web.Dockerfile',
        'build' => ['method' => 'dockerfile', 'target' => 'production'],
    ]);

    $raw = $this->actingAs($workspace->owner)->get($url.'/machine-file')->assertOk()->getContent();
    $apps = array_column(json_decode($raw, true)['apps'], null, 'name');

    expect($apps['api']['build'])->toBe(['method' => 'railpack', 'install_command' => 'npm ci', 'build_command' => 'npm run build', 'start_command' => 'node server.js'])
        ->and($apps['site']['build'])->toBe(['method' => 'dockerfile', 'target' => 'production'])
        ->and($apps['site']['dockerfile'])->toBe('docker/web.Dockerfile')
        ->and($raw)->not->toContain('arg-secret');
});

test('after a rollback the file has the version that’s live', function () {
    [$workspace, $from, , $url] = moveSetup();
    [$old, $new] = ['sha256:'.str_repeat('c', 64), 'sha256:'.str_repeat('d', 64)];
    moveFound($from, 'hub');
    foreach ([[$old, 'c', -2], [$new, 'd', -1]] as [$digest, $digit, $minutes]) {
        moveDeploy($from, 'hub', ['repo' => '', 'commit' => str_repeat($digit, 40), 'dockerfile' => 'Dockerfile', 'files' => ['Dockerfile' => "FROM docker.io/library/nginx:1.27@{$digest}\n"], 'port' => 80])
            ->forceFill(['created_at' => now()->addMinutes(5 + $minutes)])->save();
    }
    moveDeploy($from, 'shop', ['repo' => 'https://github.com/acme/shop', 'commit' => str_repeat('e', 40), 'dockerfile' => 'Dockerfile'])
        ->forceFill(['created_at' => now()->addMinutes(4)])->save();
    foreach (['shop' => 'a', 'hub' => 'c'] as $app => $digit) {
        moveDeploy($from, $app, [])->forceFill(['kind' => 'rollback', 'result' => ['commit' => str_repeat($digit, 12)], 'created_at' => now()->addMinutes(10)])->save();
    }

    $apps = array_column($this->actingAs($workspace->owner)->get($url.'/machine-file')->assertOk()->json('apps'), null, 'name');

    expect($apps['shop']['commit'])->toBe(str_repeat('a', 40))
        ->and($apps['hub']['digest'])->toBe($old);
});

test('copies of another machine’s app aren’t this machine’s to move', function () {
    config()->set('daemon.multi_server_since', '0.1.0');
    [$workspace, $from, $to, $url] = moveSetup();
    $main = Machine::factory()->for($workspace)->create(['name' => 'main-box']);
    AppRemote::query()->create(['machine_id' => $main->id, 'service' => 'shop', 'node_machine_id' => $from->id, 'replicas' => 1, 'target' => 1, 'ports' => [21001], 'state' => 'serving']);

    $file = $this->actingAs($workspace->owner)->get($url.'/machine-file')->assertOk()->json();
    expect(array_column($file['apps'], 'name'))->toBe(['shopdb'])
        ->and($file['copies'])->toBe([['name' => 'shop', 'of_machine' => 'main-box']])
        ->and(array_column($file['not_moved'], 'key'))->toBe(['docker:legacy', 'systemd:nginx.service']);

    $check = moveCheck($workspace, $url, $to);
    expect(array_column($check['apps'], 'name'))->toBe(['shopdb'])
        ->and($check['warnings'])->toContain('shop on old-box is a copy of the app on main-box, so it won’t move.')
        ->and(implode("\n", $check['warnings']))->toContain('2 services on old-box')->not->toContain('shop.example.com');
});

test('a domain another app on the target serves blocks a move, and names it', function () {
    [$workspace, , $to, $url] = moveSetup();
    moveDeploy($to, 'blog', ['repo' => 'https://github.com/acme/blog', 'commit' => str_repeat('b', 40), 'domains' => ['Shop.example.com']]);

    // Only an app that's still there keeps its domain.
    expect(moveCheck($workspace, $url, $to)['ready'])->toBeTrue();

    moveFound($to, 'blog');
    $check = moveCheck($workspace, $url, $to);
    expect($check['ready'])->toBeFalse()
        ->and($check['blocking'])->toBe(['shop.example.com, which shop uses, is already the domain of blog on new-box. Move or remove it there first.']);
});

test('a repository’s Compose file needs its port on the target, and code doesn’t', function () {
    [$workspace, $from, $to, $url] = moveSetup();
    moveListeners($to, [['port' => 8080, 'address' => '0.0.0.0', 'proto' => 'tcp']]);
    $spec = ['repo' => 'https://github.com/acme/tools', 'commit' => str_repeat('b', 40), 'port' => 8080];
    moveFound($from, 'tools', ['name' => 'serveros-tools-web-1', 'details' => ['managed' => 'true', 'compose_project' => 'serveros-tools']]);
    $deploy = moveDeploy($from, 'tools', [...$spec, 'dockerfile' => 'Dockerfile']);

    expect(moveCheck($workspace, $url, $to)['blocking'])->toBe([]);

    $deploy->forceFill(['command' => ['job' => ['type' => 'deploy', 'service' => 'tools', ...$spec, 'compose_file' => 'compose.yaml']]])->save();
    $check = moveCheck($workspace, $url, $to);
    expect(array_column($check['apps'], 'source', 'name'))->toMatchArray(['tools' => 'git'])
        ->and($check['blocking'])->toBe(['Port 8080, which tools uses, is already taken on new-box.']);
});

test('apps with domains need ports 80 and 443 for the target’s proxy', function () {
    config()->set('daemon.external_proxy_since', '0.1.0');
    [$workspace, $from, $to, $url] = moveSetup();
    $listen = fn (string $exe) => moveListeners($to, array_map(fn (int $port) => ['port' => $port, 'address' => '0.0.0.0', 'proto' => 'tcp', 'exe' => $exe], [80, 443]));

    $listen('/usr/bin/caddy');
    expect(moveCheck($workspace, $url, $to)['blocking'])->toBe([]);

    $listen('/usr/sbin/nginx');
    expect(moveCheck($workspace, $url, $to)['blocking'])->toBe([
        'nginx is using port 80 on new-box, which apps with domains need. ServerOS won’t stop it, so free the port first.',
        'nginx is using port 443 on new-box, which apps with domains need. ServerOS won’t stop it, so free the port first.',
    ]);

    // Its own proxy, or none at all.
    foreach (['nginx', 'none'] as $proxy) {
        $to->forceFill(['proxy' => $proxy])->save();
        expect(moveCheck($workspace, $url, $to)['blocking'])->toBe([]);
    }
    config()->set('daemon.external_proxy_since', '9.0.0');
    expect(implode("\n", moveCheck($workspace, $url, $to)['blocking']))->toContain('The daemon on new-box is too old to deploy without a reverse proxy');

    // Without a domain there's nothing for the proxy to serve.
    $to->forceFill(['proxy' => 'caddy'])->save();
    DaemonJob::query()->where('machine_id', $from->id)->where('service', 'shop')->delete();
    expect(moveCheck($workspace, $url, $to)['blocking'])->toBe([]);
});

test('a move takes off the memory the target already uses', function () {
    [$workspace, , $to, $url] = moveSetup();
    $line = 'new-box has less free memory than old-box uses now.';

    expect(moveCheck($workspace, $url, $to)['warnings'])->not->toContain($line);

    // 16 GB, 15 of them used, for an old machine that uses 2.
    $to->forceFill(['memory_used_mb' => 15 * 1024])->save();
    expect(moveCheck($workspace, $url, $to)['warnings'])->toContain($line);
});

test('a move warns when the target has backups off', function () {
    [$workspace, , $to, $url] = moveSetup();
    $line = 'Backups are off on new-box. Turn them on there so what you move is backed up.';

    expect(moveCheck($workspace, $url, $to)['warnings'])->toContain($line);

    $destination = new BackupDestination;
    $destination->forceFill(['workspace_id' => $workspace->id, 'name' => 'Bucket', 'type' => 's3', 'settings' => []])->save();
    $to->forceFill(['backup_schedule' => 'daily', 'backup_destination_id' => $destination->id])->save();
    expect(moveCheck($workspace, $url, $to)['warnings'])->not->toContain($line);
});

test('what a move check says comes in the person’s language', function () {
    $source = implode('', array_map(fn (string $file) => file_get_contents(app_path($file)), [
        'Support/Machines/MachineMoveCheck.php', 'Support/Machines/MachineMoves.php', 'Http/Controllers/MachineMoveController.php',
    ]));
    preg_match_all("/(?:self::say|trans_choice|__)\\('([^']+)'/u", $source, $found);
    expect(count($found[1]))->toBeGreaterThan(20);
    foreach (['de', 'es', 'hi', 'zh-CN'] as $code) {
        $strings = json_decode((string) file_get_contents(lang_path("{$code}.json")), true);
        expect(array_values(array_diff($found[1], array_keys($strings))))->toBe([], "lang/{$code}.json doesn’t have every string of the move check");
    }

    [$workspace, , $to, $url] = moveSetup();
    foreach ([
        'de' => 'Auf new-box sind Backups ausgeschaltet. Schalten Sie sie dort ein',
        'zh-CN' => 'new-box 上的备份已关闭',
    ] as $code => $line) {
        $workspace->owner->forceFill(['locale' => $code])->save();
        expect(implode("\n", moveCheck($workspace, $url, $to)['warnings']))->toContain($line);
    }
});

test('a missing Docker is installed from the dashboard, or by hand on an older daemon', function () {
    [$workspace, , $to, $url] = moveSetup();
    $to->forceFill(['facts' => ['arch' => 'x86_64', 'memory_bytes' => 16 << 30]])->save();

    expect(moveCheck($workspace, $url, $to)['blocking'])
        ->toBe(['Docker isn’t installed on new-box. Install it from the dashboard first (it takes a few minutes), then check the move again.']);

    config()->set('daemon.deploy_build_since', '9.0.0');
    expect(moveCheck($workspace, $url, $to)['blocking'])
        ->toBe(['Docker isn’t installed on new-box. Run `curl -fsSL https://get.docker.com | sh` on it as root, then check the move again.']);
});

test('why a machine can’t take work comes in the person’s language too', function () {
    config(['serveros.hard_paywall' => false]);
    [$workspace, , $to, $url] = moveSetup();
    $workspace->owner->forceFill(['locale' => 'de'])->save();

    $to->forceFill(['last_seen_at' => now()->subMinutes(10)])->save();
    expect(moveCheck($workspace, $url, $to)['blocking'])
        ->toContain('new-box ist offline und kann gerade keine Aufträge annehmen. Prüfen Sie, ob die Maschine eingeschaltet ist und der ServerOS-Daemon läuft.');

    $to->forceFill(['last_seen_at' => now()])->save();
    $workspace->forceFill(['plan' => null, 'billing_interval' => null, 'trial_ends_at' => now()->subDay()])->save();
    expect(moveCheck($workspace, $url, $to)['blocking'])
        ->toContain('Deployments brauchen einen Tarif. Wählen Sie unter Abrechnung einen aus, um wieder zu deployen. Alles, was schon läuft, läuft weiter.');

    config()->set('daemon.commands_enabled', false);
    expect(moveCheck($workspace, $url, $to)['blocking'])
        ->toContain('Das Senden von Aufträgen an Maschinen ist in diesem Panel nicht aktiviert.');

    // Everywhere else it reads as it did.
    expect(app(DaemonJobQueue::class)->unavailable($to->fresh(), 'deploy'))->toBe('Sending work to machines isn’t turned on for this panel.');
    config()->set('daemon.commands_enabled', true);
    $to->forceFill(['last_seen_at' => now()->subMinutes(10)])->save();
    expect(app(DaemonJobQueue::class)->unavailable($to->fresh()))
        ->toBe('new-box is offline, so it can’t take work right now. Check the machine is on and the ServerOS daemon is running.');
});

test('nothing to move is a blocker', function () {
    [$workspace, $from, $to] = moveSetup();
    $to->forceFill(['inventory' => ['services' => []]])->save();

    $check = $this->actingAs($workspace->owner)
        ->postJson($workspace->url('machines/'.$to->id.'/move-check'), ['to' => $from->id])
        ->assertOk()->json();

    expect($check['ready'])->toBeFalse()
        ->and($check['blocking'])->toContain('Nothing on new-box was deployed by ServerOS, so there’s nothing to move.');
});

const MOVE_PUBLIC_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAImovekeymovekeymovekeymovekeymovekeymove serveros-backups';

function fakeMoveKeys(): void
{
    app()->instance(ReceiverKey::class, new class extends ReceiverKey
    {
        public function generate(): array
        {
            return ['private' => "-----BEGIN OPENSSH PRIVATE KEY-----\nmove-private\n-----END OPENSSH PRIVATE KEY-----\n", 'public' => MOVE_PUBLIC_KEY];
        }
    });
}

/** @return list<DaemonJob> */
function moveJobs(Machine $machine, string $kind): array
{
    return DaemonJob::query()->where('machine_id', $machine->id)->where('kind', $kind)->oldest()->get()->all();
}

/** @param  array<string, mixed>  $result */
function finishMoveJob(DaemonJob $job, string $state = 'succeeded', array $result = [], ?string $error = null): void
{
    $job->forceFill(['state' => $state, 'result' => $result, 'error' => $error === null ? null : ['message' => $error], 'finished_at' => now()])->save();
    app(MachineMoves::class)->jobFinished($job->refresh());
}

/** The destination reports its copies of the source's containers. */
function destinationRuns(Machine $to): void
{
    $to->forceFill(['inventory' => ['services' => [
        ['key' => 'docker:web2', 'name' => 'serveros-shop-aaaaaaaaaaaa', 'kind' => 'app', 'status' => 'running', 'details' => ['managed' => 'true', 'backup' => 'tar']],
        ['key' => 'docker:pg2', 'name' => 'serveros-shopdb-postgres-1', 'kind' => 'database', 'status' => 'running', 'details' => ['managed' => 'true', 'compose_project' => 'serveros-shopdb', 'backup' => 'pg_dumpall']],
    ], 'listeners' => [], 'firewall' => ['backend' => 'ufw', 'active' => true]]])->save();
}

/** @param  array<string, mixed>  $job */
function pastJob(Machine $machine, string $kind, array $job, int $minutesAgo): DaemonJob
{
    $record = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $machine->workspace->owner_id,
        'kind' => $kind, 'state' => 'succeeded', 'command' => ['job' => $job],
    ]);
    $record->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();

    return $record;
}

const MOVE_TUNNEL_ID = '0b1c2d3e-4f50-6172-8394-a5b6c7d8e9f0';

function moveTunnelToken(): string
{
    return rtrim(strtr(base64_encode((string) json_encode(['a' => 'account', 't' => MOVE_TUNNEL_ID, 's' => 'tunnel-secret'])), '+/', '-_'), '=');
}

/**
 * Finishes a job the way a machine does: reported to the gateway, which
 * runs everything that follows a finished job (and drops a tunnel's token).
 *
 * @param  array<string, mixed>  $result
 */
function finishThroughGateway(DaemonJob $job, string $state = 'succeeded', array $result = []): void
{
    test()->withHeaders(['X-Gateway-Secret' => 'test-gateway-secret'])
        ->postJson('/api/gateway/machines/'.$job->machine->uid.'/ingest', ['envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => [
            'job_id' => $job->id, 'state' => $state, 'result' => $result,
        ]]]])->assertOk();
}

/** Sends and restores every copy waiting, as both machines would: a restore can wait for others (files after databases). */
function copyEverything(Machine $from, Machine $to, MachineMove $move): void
{
    foreach (range(1, 5) as $pass) {
        $sending = MachineMoveCopy::query()->where('state', 'sending')->get();
        $restoring = MachineMoveCopy::query()->where('state', 'restoring')->get();
        if ($sending->isEmpty() && $restoring->isEmpty()) {
            return;
        }
        foreach ($sending as $copy) {
            finishMoveJob(DaemonJob::query()->findOrFail($copy->backup_job_id), result: [
                'snapshot' => '1700-move'.$copy->round, 'bytes' => 2048,
                'location' => "sftp://203.0.113.20/moves/{$move->id}/{$copy->container}/1700-move{$copy->round}",
            ]);
        }
        foreach ($restoring as $copy) {
            finishMoveJob(DaemonJob::query()->findOrFail($copy->restore_job_id));
        }
    }
}

/** After a rollback's deploys, the destination says what it runs, then stops the move's copies there. */
function stopDestinationCopies(Machine $to): void
{
    $to->forceFill(['inventory_scanned_at' => now()->addSecond(), 'last_seen_at' => now()])->save();
    app(MachineMoves::class)->tick(CarbonImmutable::now());
    finishStops($to);
}

/** The machines finish the switch-over's stops: the source's writers, and what uses the databases on the destination. */
function finishStops(Machine ...$machines): void
{
    foreach ($machines as $machine) {
        foreach (moveJobs($machine, 'service_action') as $job) {
            if ($job->refresh()->state === 'queued' && $job->command['job']['action'] === 'stop') {
                finishMoveJob($job);
            }
        }
    }
}

/** @return array{0: Workspace, 1: Machine, 2: Machine, 3: string, 4: MachineMove} */
function moveToReady(?Closure $before = null): array
{
    fakeMoveKeys();
    [$workspace, $from, $to, $url] = moveSetup();
    if ($before !== null) {
        $before($from, $to);
    }
    test()->actingAs($workspace->owner)->postJson($url.'/moves', ['to' => $to->id])->assertAccepted();
    $move = MachineMove::query()->sole();

    finishMoveJob(moveJobs($to, 'backup_receiver')[0], result: ['host_key' => 'ssh-ed25519 AAAAhostkey']);
    destinationRuns($to);
    foreach (moveJobs($to, 'deploy') as $deploy) {
        finishMoveJob($deploy, result: ['commit' => $deploy->command['job']['commit'] ?? null]);
    }
    copyEverything($from, $to, $move);

    return [$workspace, $from, $to, $url, $move->refresh()];
}

test('a move deploys every app on the destination without its domains, then copies its data over', function () {
    fakeMoveKeys();
    [$workspace, $from, $to, $url] = moveSetup();

    $started = $this->actingAs($workspace->owner)->postJson($url.'/moves', ['to' => $to->id])->assertAccepted()->json();
    expect($started['state'])->toBe('copying')
        ->and(array_column($started['apps'], 'name'))->toBe(['shop', 'shopdb'])
        ->and(json_encode($started))->not->toContain('move-private')->not->toContain('hunter2-secret');

    $receiver = moveJobs($to, 'backup_receiver');
    expect($receiver)->toHaveCount(1)
        ->and($receiver[0]->command['job']['public_keys'])->toBe([MOVE_PUBLIC_KEY]);

    $deploys = moveJobs($to, 'deploy');
    expect(array_map(fn (DaemonJob $j) => $j->service, $deploys))->toBe(['shop', 'shopdb'])
        ->and($deploys[0]->command['job']['domains'])->toBe([])
        ->and($deploys[0]->command['job']['env']['DB_PASSWORD'])->toBe('hunter2-secret')
        ->and(Activity::query()->where('action', 'machine.move_start')->sole()->meta)->toMatchArray(['to' => 'new-box', 'apps' => 2]);

    // Nothing is sent until the receiver is ready and the apps are deployed.
    expect(moveJobs($from, 'backup_to'))->toBe([]);
    finishMoveJob($receiver[0], result: ['host_key' => 'ssh-ed25519 AAAAhostkey']);
    foreach ($deploys as $deploy) {
        finishMoveJob($deploy, result: ['commit' => $deploy->command['job']['commit'] ?? null]);
    }

    $sends = moveJobs($from, 'backup_to');
    $move = MachineMove::query()->sole();
    expect(array_map(fn (DaemonJob $j) => $j->command['job']['service'], $sends))->toBe(['docker:web', 'docker:pg'])
        ->and($sends[0]->command['job'])->toMatchArray(['reason' => 'move', 'prefix' => "moves/{$move->id}"])
        ->and($sends[0]->command['job']['destination'])->toMatchArray(['type' => 'sftp', 'host' => '203.0.113.20', 'user' => 'serveros-backups', 'host_key' => 'ssh-ed25519 AAAAhostkey']);

    // The destination hasn't reported its containers yet, so it's asked to look again.
    copyEverything($from, $to, $move);
    expect(moveJobs($to, 'restore'))->toBe([])
        ->and(moveJobs($to, 'discover'))->not->toBe([]);

    destinationRuns($to);
    app(MachineMoves::class)->tick(CarbonImmutable::now());
    $restores = moveJobs($to, 'restore');
    expect(array_map(fn (DaemonJob $j) => $j->command['job']['service'], $restores))->toBe(['docker:web2', 'docker:pg2'])
        ->and($restores[0]->command['job'])->toMatchArray(['snapshot' => '1700-move1', 'received' => "moves/{$move->id}/serveros-shop-aaaaaaaaaaaa/1700-move1"]);

    copyEverything($from, $to, $move);
    expect($move->refresh()->state)->toBe('ready');

    $shown = $this->actingAs($workspace->owner)->getJson($url.'/moves/'.$move->id)->assertOk()->json();
    expect($shown['can'])->toMatchArray(['switch' => true, 'cancel' => true, 'rollBack' => false])
        ->and($shown['apps'][0]['copies'][0])->toMatchArray(['state' => 'copied', 'bytes' => 2048]);
});

test('switching over stops the source’s writers, copies the data again and gives the apps their domains', function () {
    [$workspace, $from, $to, $url, $move] = moveToReady();

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/switch')->assertOk()->assertJsonPath('state', 'switching');

    // The database keeps running so it can be dumped; the app stops first.
    $stops = moveJobs($from, 'service_action');
    expect($stops)->toHaveCount(1)
        ->and($stops[0]->command['job'])->toMatchArray(['service' => 'docker:web', 'action' => 'stop'])
        ->and(moveJobs($from, 'backup_to'))->toHaveCount(2);

    // On the destination, the app that uses the database stops too, so the restore has the database to itself.
    $quiet = moveJobs($to, 'service_action');
    expect($quiet)->toHaveCount(1)
        ->and($quiet[0]->command['job'])->toMatchArray(['service' => 'docker:web2', 'action' => 'stop']);

    finishMoveJob($stops[0]);
    expect(moveJobs($from, 'backup_to'))->toHaveCount(2);
    finishMoveJob($quiet[0]);
    expect(moveJobs($from, 'backup_to'))->toHaveCount(4);
    copyEverything($from, $to, $move);

    $withDomains = array_values(array_filter(moveJobs($to, 'deploy'), fn (DaemonJob $j) => ($j->command['job']['domains'] ?? []) !== []));
    expect($withDomains)->toHaveCount(1)
        ->and($withDomains[0]->command['job']['domains'])->toBe(['shop.example.com']);

    foreach (MachineMoveApp::query()->where('state', 'deploying_domains')->get() as $app) {
        finishMoveJob(DaemonJob::query()->findOrFail($app->deploy_job_id));
    }
    // The key is taken off, and counts as gone once the destination says so.
    $revoke = collect(moveJobs($to, 'backup_receiver'))->last();
    expect($move->refresh())->state->toBe('switched')->receiver_state->toBe('revoking')
        ->and($revoke->command['job']['public_keys'])->toBe([]);
    finishMoveJob($revoke);
    expect($move->refresh()->receiver_state)->toBe('revoked');

    $shown = $this->actingAs($workspace->owner)->getJson($url.'/moves/'.$move->id)->json();
    expect($shown['domains'])->toBe(['shop.example.com'])
        ->and($shown['to']['address'])->toBe('203.0.113.20');

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/finish')->assertOk()->assertJsonPath('state', 'completed');
    expect(Activity::query()->where('action', 'machine.move_finish')->exists())->toBeTrue()
        ->and(DaemonJob::query()->where('kind', 'service_remove')->exists())->toBeFalse();
});

test('rolling back starts the source’s apps again and takes the domains off the destination', function () {
    [$workspace, $from, $to, $url, $move] = moveToReady();
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/switch')->assertOk();
    finishStops($from, $to);
    copyEverything($from, $to, $move);
    foreach (MachineMoveApp::query()->where('state', 'deploying_domains')->get() as $app) {
        finishMoveJob(DaemonJob::query()->findOrFail($app->deploy_job_id));
    }
    $deploysBefore = count(moveJobs($to, 'deploy'));

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/rollback')->assertOk()->assertJsonPath('state', 'rolling_back');

    $starts = array_values(array_filter(moveJobs($from, 'service_action'), fn (DaemonJob $j) => $j->command['job']['action'] === 'start'));
    $redeploys = array_slice(moveJobs($to, 'deploy'), $deploysBefore);
    expect($starts)->toHaveCount(1)
        ->and($starts[0]->command['job']['service'])->toBe('docker:web')
        ->and(array_map(fn (DaemonJob $j) => [$j->service, $j->command['job']['domains']], $redeploys))->toBe([['shop', []], ['shopdb', []]]);

    // Rolled back once the source's apps have started and the destination's copies lost their domains.
    finishMoveJob($starts[0]);
    expect($move->refresh()->state)->toBe('rolling_back');
    foreach ($redeploys as $redeploy) {
        finishMoveJob($redeploy);
    }
    stopDestinationCopies($move->to);
    expect($move->refresh())->state->toBe('rolled_back')->error->toBeNull()
        ->and(MachineMoves::active($from))->toBeNull()
        ->and(Activity::query()->where('action', 'machine.move_rollback')->exists())->toBeTrue();
});

test('a failed copy stops the move until it’s tried again', function () {
    fakeMoveKeys();
    [$workspace, $from, $to, $url] = moveSetup();
    $this->actingAs($workspace->owner)->postJson($url.'/moves', ['to' => $to->id])->assertAccepted();
    $move = MachineMove::query()->sole();
    finishMoveJob(moveJobs($to, 'backup_receiver')[0], result: ['host_key' => 'k']);
    destinationRuns($to);
    foreach (moveJobs($to, 'deploy') as $deploy) {
        finishMoveJob($deploy, result: ['commit' => $deploy->command['job']['commit'] ?? null]);
    }
    foreach (MachineMoveCopy::query()->get() as $copy) {
        finishMoveJob(DaemonJob::query()->findOrFail($copy->backup_job_id), result: [
            'snapshot' => '1700-move1', 'location' => "sftp://203.0.113.20/moves/{$move->id}/{$copy->container}/1700-move1",
        ]);
    }
    finishMoveJob(moveJobs($to, 'restore')[0], 'failed', error: 'files.tar.gz does not match its checksum; the snapshot is damaged');

    $shown = $this->actingAs($workspace->owner)->getJson($url.'/moves/'.$move->id)->json();
    expect($shown['state'])->toBe('failed')
        ->and($shown['error'])->toContain('does not match its checksum')
        ->and($shown['can'])->toMatchArray(['retry' => true, 'cancel' => true, 'switch' => false]);

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/retry')->assertOk()->assertJsonPath('state', 'copying');
    expect(moveJobs($to, 'restore'))->toHaveCount(3)
        ->and(moveJobs($from, 'backup_to'))->toHaveCount(2);
});

test('the tick picks up a finish it missed and fails a job that’s gone', function () {
    fakeMoveKeys();
    [$workspace, , $to, $url] = moveSetup();
    $this->actingAs($workspace->owner)->postJson($url.'/moves', ['to' => $to->id])->assertAccepted();
    $move = MachineMove::query()->sole();

    $receiver = moveJobs($to, 'backup_receiver')[0];
    $receiver->forceFill(['state' => 'succeeded', 'result' => ['host_key' => 'k'], 'finished_at' => now()])->save();
    DaemonJob::query()->whereKey(moveJobs($to, 'deploy')[0]->id)->delete();

    app(MachineMoves::class)->tick(CarbonImmutable::now());

    expect($move->refresh())->receiver_state->toBe('ready')->state->toBe('failed')
        ->and($move->error)->toContain('The job is gone');
});

test('cancelling takes the key back and removes what the move deployed on the destination, once it has', function () {
    fakeMoveKeys();
    [$workspace, $from, $to, $url] = moveSetup();
    $this->actingAs($workspace->owner)->postJson($url.'/moves', ['to' => $to->id])->assertAccepted();
    $this->actingAs($workspace->owner)->postJson($url.'/moves', ['to' => $to->id])->assertConflict()
        ->assertJsonPath('error', 'A move from old-box is already under way.');
    $move = MachineMove::query()->sole();

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/cancel')->assertOk()->assertJsonPath('state', 'cancelled');
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/switch')->assertConflict();

    expect($move->refresh()->receiver_state)->toBe('revoking')
        ->and(collect(moveJobs($to, 'backup_receiver'))->last()->command['job']['public_keys'])->toBe([])
        ->and(MachineMoves::active($from))->toBeNull()
        ->and($move->apps->pluck('state')->all())->toBe(['removing', 'removing']);

    // The deploys are still on their way, so nothing is removed yet; nothing ever is on the source.
    expect(DaemonJob::query()->where('kind', 'service_remove')->exists())->toBeFalse();
    foreach (moveJobs($to, 'deploy') as $deploy) {
        finishMoveJob($deploy);
    }
    // Then only once the destination has said what it runs since they finished.
    expect(DaemonJob::query()->where('kind', 'service_remove')->exists())->toBeFalse();
    destinationRuns($to);
    $to->forceFill(['inventory_scanned_at' => now()->addSecond()])->save();
    app(MachineMoves::class)->tick(CarbonImmutable::now());

    $removes = moveJobs($to, 'service_remove');
    expect(array_map(fn (DaemonJob $j) => [$j->command['job']['service'], $j->command['job']['delete_data']], $removes))
        ->toBe([['docker:web2', true], ['docker:pg2', true]])
        ->and(moveJobs($from, 'service_remove'))->toBe([])
        ->and($move->refresh()->apps->pluck('state')->all())->toBe(['removing', 'removing']);

    // Removed once the destination says each removal went through.
    foreach ($removes as $remove) {
        finishThroughGateway($remove);
    }
    expect($move->refresh()->apps->pluck('state')->all())->toBe(['removed', 'removed']);
});

test('a removal the destination fails is tried again after its next scan, then left to the user', function () {
    fakeMoveKeys();
    [$workspace, $from, $to, $url] = moveSetup();
    $this->actingAs($workspace->owner)->postJson($url.'/moves', ['to' => $to->id])->assertAccepted();
    $move = MachineMove::query()->sole();
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/cancel')->assertOk();
    foreach (moveJobs($to, 'deploy') as $deploy) {
        finishMoveJob($deploy);
    }
    destinationRuns($to);
    // A minute later the destination reports what it runs.
    $scan = function () use ($to) {
        $this->travel(1)->minutes();
        $to->forceFill(['inventory_scanned_at' => now(), 'last_seen_at' => now()])->save();
        app(MachineMoves::class)->tick(CarbonImmutable::now());
    };
    $shop = fn () => MachineMoveApp::query()->where('name', 'shop')->sole();
    $removesOf = fn () => array_values(array_filter(moveJobs($to, 'service_remove'), fn (DaemonJob $j) => $j->command['job']['service'] === 'docker:web2'));
    $scan();

    foreach (range(1, 3) as $try) {
        expect($removesOf())->toHaveCount($try);
        $this->travel(1)->minutes();
        finishMoveJob($removesOf()[$try - 1], 'failed', error: 'device or resource busy');
        // Not removed: it waits for the destination to say what's left, then tries again.
        expect($shop()->state)->toBe($try < 3 ? 'removing' : 'failed');
        $scan();
    }

    expect($removesOf())->toHaveCount(3)
        ->and($shop()->error)->toBe('shop couldn’t be removed from new-box: device or resource busy Remove it from new-box’s page.');
});

test('a move keeps the destination’s other receiver keys, and is only seen from its own workspace', function () {
    fakeMoveKeys();
    [$workspace, $from, $to, $url] = moveSetup();
    (new BackupDestination)->forceFill([
        'workspace_id' => $workspace->id, 'name' => 'old-box backups', 'type' => 'machine', 'machine_id' => $to->id,
        'public_key' => 'ssh-ed25519 AAAAotherkey', 'status' => 'ready',
    ])->save();

    $this->actingAs($workspace->owner)->postJson($url.'/moves', ['to' => $to->id])->assertAccepted();
    expect(moveJobs($to, 'backup_receiver')[0]->command['job']['public_keys'])->toBe(['ssh-ed25519 AAAAotherkey', MOVE_PUBLIC_KEY]);

    $move = MachineMove::query()->sole();

    // Backups changing the destination's receiver keep the move's key while it sends.
    app(BackupReceivers::class)->sync($to, $workspace->owner);
    expect(collect(moveJobs($to, 'backup_receiver'))->last()->command['job']['public_keys'])->toBe(['ssh-ed25519 AAAAotherkey', MOVE_PUBLIC_KEY]);

    $stranger = Workspace::factory()->onPlan(Plan::Pro)->create();
    $this->actingAs($stranger->owner)->getJson($stranger->url('machines/'.$from->id.'/moves/'.$move->id))->assertNotFound();

    $this->actingAs($workspace->owner)->get($url.'/settings')
        ->assertInertia(fn (Assert $page) => $page->where('move.id', $move->id)->where('move.state', 'copying'));
});

test('ports ServerOS opened on the source are opened on the destination before the move is ready', function () {
    [$workspace, $from, $to, $url, $move] = moveToReady(function (Machine $from) {
        pastJob($from, 'firewall_rule', ['type' => 'firewall_rule', 'action' => 'open', 'rule' => '8080/tcp'], 30);
        pastJob($from, 'firewall_rule', ['type' => 'firewall_rule', 'action' => 'open', 'rule' => '9000/udp'], 20);
        pastJob($from, 'firewall_rule', ['type' => 'firewall_rule', 'action' => 'close', 'rule' => '9000/udp'], 10);
    });

    expect($this->actingAs($workspace->owner)->get($url.'/machine-file')->json('firewall'))->toBe(['opened' => ['8080/tcp']]);

    // Everything else is copied, but the port is still opening.
    $opening = moveJobs($to, 'firewall_rule');
    expect($move->state)->toBe('copying')
        ->and($opening)->toHaveCount(1)
        ->and($opening[0]->command['job'])->toBe(['type' => 'firewall_rule', 'action' => 'open', 'rule' => '8080/tcp']);

    finishMoveJob($opening[0]);
    expect($move->refresh()->state)->toBe('ready')
        ->and(MachineMoves::present($move)['firewall'])->toBe([['rule' => '8080/tcp', 'state' => 'opened', 'error' => null]]);
});

function withMoveTunnel(Machine $from): void
{
    $from->forceFill(['tunnel' => ['provider' => 'cloudflare', 'tunnel_id' => MOVE_TUNNEL_ID, 'state' => 'connected', 'plain_http' => true, 'since' => now()->toIso8601String()]])->save();
    // As the gateway leaves it: the token isn't kept once the tunnel has started.
    pastJob($from, 'tunnel', ['type' => 'tunnel', 'action' => 'up'], 60);
}

test('a Cloudflare Tunnel moves at the switch-over with the token pasted then, and goes back on a rollback', function () {
    fakeMoveKeys();
    [$workspace, $from, $to, $url] = moveSetup();
    withMoveTunnel($from);
    $check = $this->actingAs($workspace->owner)->postJson($url.'/move-check', ['to' => $to->id])->json();
    expect(implode("\n", $check['warnings']))->toContain('Cloudflare Tunnel moves to new-box with its token')->not->toContain('Point shop.example.com')
        ->and($this->actingAs($workspace->owner)->get($url.'/machine-file')->getContent())->toContain(MOVE_TUNNEL_ID);

    [$workspace, $from, $to, $url, $move] = moveToReady(fn (Machine $from) => withMoveTunnel($from));
    expect(MachineMoves::present($move)['asksTunnelToken'])->toBeTrue();

    // No token, or another tunnel's: nothing is stopped.
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/switch')->assertConflict()
        ->assertJsonPath('error', 'Paste the token of old-box’s Cloudflare Tunnel, so the tunnel moves with the apps.');
    $other = rtrim(strtr(base64_encode((string) json_encode(['a' => 'account', 't' => '11111111-2222-3333-4444-555555555555', 's' => 'x'])), '+/', '-_'), '=');
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/switch', ['tunnel_token' => $other])->assertConflict()
        ->assertJsonPath('error', 'That token is for another tunnel, not the one on old-box.');
    expect(moveJobs($from, 'service_action'))->toBe([]);

    // The whole install command works as well as the token.
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/switch', ['tunnel_token' => 'sudo cloudflared service install '.moveTunnelToken()])->assertOk();
    expect($move->refresh()->tunnel_token)->toBe(moveTunnelToken())
        ->and(DB::table('machine_moves')->value('tunnel_token'))->not->toContain(moveTunnelToken());
    finishStops($from, $to);
    copyEverything($from, $to, $move);
    foreach (MachineMoveApp::query()->where('state', 'deploying_domains')->get() as $app) {
        finishMoveJob(DaemonJob::query()->findOrFail($app->deploy_job_id));
    }

    // Started on the destination first, so traffic always has somewhere to go.
    $up = moveJobs($to, 'tunnel');
    expect($move->refresh()->state)->toBe('switching')
        ->and($up)->toHaveCount(1)
        ->and($up[0]->command['job'])->toBe(['type' => 'tunnel', 'action' => 'up', 'token' => moveTunnelToken()])
        ->and(json_encode(MachineMoves::present($move)))->not->toContain('tunnel-secret');
    finishMoveJob($up[0]);
    $down = collect(moveJobs($from, 'tunnel'))->last();
    expect($down->command['job'])->toBe(['type' => 'tunnel', 'action' => 'down']);
    finishMoveJob($down);
    expect($move->refresh())->state->toBe('switched')->tunnel->toEqual(['state' => 'moved', 'job' => null, 'tries' => 0]);

    // Back on the source first, then off the destination, which is waited for.
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/rollback')->assertOk();
    $back = collect(moveJobs($from, 'tunnel'))->last();
    expect($back->command['job'])->toBe(['type' => 'tunnel', 'action' => 'up', 'token' => moveTunnelToken()])
        ->and(moveJobs($to, 'tunnel'))->toHaveCount(1);
    finishMoveJob($back);
    foreach (MachineMoveApp::query()->where('state', 'removing_domains')->get() as $app) {
        finishMoveJob(DaemonJob::query()->findOrFail($app->deploy_job_id));
    }
    $leave = collect(moveJobs($to, 'tunnel'))->last();
    expect($leave->command['job'])->toBe(['type' => 'tunnel', 'action' => 'down'])
        ->and($move->refresh()->tunnel['state'])->toBe('leaving');
    foreach (array_filter(moveJobs($from, 'service_action'), fn (DaemonJob $j) => $j->command['job']['action'] === 'start') as $start) {
        finishMoveJob($start);
    }
    expect($move->refresh()->state)->toBe('rolling_back');

    finishMoveJob($leave);
    stopDestinationCopies($move->to);
    expect($move->refresh())->state->toBe('rolled_back')->error->toBeNull()
        ->and($move->tunnel['state'])->toBe('returned')
        ->and($move->tunnel_token)->toBeNull();
});

test('a tunnel stop the destination fails is tried again, then reported, so the rollback ends', function () {
    [$workspace, $from, $to, $url, $move] = moveSwitched(fn (Machine $from) => withMoveTunnel($from), ['tunnel_token' => moveTunnelToken()]);
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/rollback')->assertOk();
    finishMoveJob(DaemonJob::query()->where('machine_id', $from->id)->where('kind', 'tunnel')->where('state', 'queued')->sole());
    foreach (MachineMoveApp::query()->where('state', 'removing_domains')->get() as $app) {
        finishMoveJob(DaemonJob::query()->findOrFail($app->deploy_job_id));
    }
    foreach (array_filter(moveJobs($from, 'service_action'), fn (DaemonJob $j) => $j->command['job']['action'] === 'start') as $start) {
        finishMoveJob($start);
    }
    $downs = fn () => array_values(array_filter(moveJobs($to, 'tunnel'), fn (DaemonJob $j) => $j->command['job']['action'] === 'down'));

    foreach (range(1, 3) as $try) {
        expect($downs())->toHaveCount($try)
            ->and($move->refresh()->state)->toBe('rolling_back');
        finishMoveJob($downs()[$try - 1], 'failed', error: 'cloudflared is busy');
    }

    stopDestinationCopies($move->to);
    expect($downs())->toHaveCount(3)
        ->and($move->refresh()->state)->toBe('rolled_back')
        ->and($move->error)->toBe('The Cloudflare Tunnel couldn’t be stopped on new-box, so it may still answer for the domains there. Stop it from new-box’s page.');
});

test('a tunnel step that failed is sent again when the move is tried again', function () {
    [$workspace, $from, $to, $url, $move] = moveToReady(fn (Machine $from) => withMoveTunnel($from));
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/switch', ['tunnel_token' => moveTunnelToken()])->assertOk();
    finishStops($from, $to);
    copyEverything($from, $to, $move);
    foreach (MachineMoveApp::query()->where('state', 'deploying_domains')->get() as $app) {
        finishMoveJob(DaemonJob::query()->findOrFail($app->deploy_job_id));
    }
    finishMoveJob(moveJobs($to, 'tunnel')[0], 'failed', error: 'cloudflared failed to start');
    expect($move->refresh())->state->toBe('failed')->error->toContain('cloudflared failed to start');

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/retry')->assertOk()->assertJsonPath('state', 'switching');

    $ups = moveJobs($to, 'tunnel');
    expect($ups)->toHaveCount(2)
        ->and($ups[1]->command['job'])->toBe(['type' => 'tunnel', 'action' => 'up', 'token' => moveTunnelToken()]);
    finishMoveJob($ups[1]);
    finishMoveJob(DaemonJob::query()->where('machine_id', $from->id)->where('kind', 'tunnel')->where('state', 'queued')->sole());
    expect($move->refresh()->state)->toBe('switched');
});

/**
 * Takes a ready move through the switch-over until the destination serves the domains.
 *
 * @param  array<string, mixed>  $switch  what the switch-over is sent with
 */
function moveSwitched(?Closure $before = null, array $switch = []): array
{
    [$workspace, $from, $to, $url, $move] = moveToReady($before);
    test()->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/switch', $switch)->assertOk();
    finishStops($from, $to);
    copyEverything($from, $to, $move);
    foreach (MachineMoveApp::query()->where('state', 'deploying_domains')->get() as $app) {
        finishMoveJob(DaemonJob::query()->findOrFail($app->deploy_job_id));
    }
    // A tunnel moves: started on the destination, then stopped on the source.
    foreach ([$to, $from] as $machine) {
        foreach (moveJobs($machine, 'tunnel') as $job) {
            if ($job->state === 'queued') {
                finishMoveJob($job);
            }
        }
    }
    expect($move->refresh()->state)->toBe('switched');

    return [$workspace, $from, $to, $url, $move];
}

/** The gateway turns down the jobs `$refuse` picks, as it does for a machine that just dropped. */
function refuseJobs(Closure $refuse): void
{
    app()->instance(DaemonGatewayClient::class, new class($refuse) extends DaemonGatewayClient
    {
        public function __construct(private readonly Closure $refuse) {}

        public function dispatch(Machine $machine, string $id, array $command): void
        {
            if (($this->refuse)($command['job'] ?? [])) {
                throw new RuntimeException('The daemon is offline.');
            }
            parent::dispatch($machine, $id, $command);
        }
    });
}

test('people who can’t manage machines can’t start, follow or change a move', function () {
    [$workspace, $from, $to, $url, $move] = moveToReady();
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    $sent = DaemonJob::query()->count();

    $this->actingAs($viewer)->postJson($url.'/moves', ['to' => $to->id])->assertForbidden();
    $this->actingAs($viewer)->getJson($url.'/moves/'.$move->id)->assertForbidden();
    foreach (['switch', 'rollback', 'finish', 'cancel', 'retry'] as $step) {
        $this->actingAs($viewer)->postJson($url.'/moves/'.$move->id.'/'.$step)->assertForbidden();
    }

    expect($move->refresh()->state)->toBe('ready')
        ->and(MachineMove::query()->count())->toBe(1)
        ->and(DaemonJob::query()->count())->toBe($sent);
});

test('a switch-over the source drops halfway through records every stop, fails, and rolls back starting them all', function () {
    [$workspace, $from, $to, $url, $move] = moveToReady(function (Machine $from) {
        $inventory = $from->inventory;
        $inventory['services'][] = ['key' => 'docker:worker', 'name' => 'serveros-shopdb-worker-1', 'kind' => 'app', 'status' => 'running', 'managed' => true, 'origin' => 'created', 'details' => ['managed' => 'true', 'compose_project' => 'serveros-shopdb']];
        $from->forceFill(['inventory' => $inventory])->save();
    });
    refuseJobs(fn (array $job) => ($job['action'] ?? null) === 'stop' && ($job['service'] ?? null) === 'docker:worker');

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/switch')->assertOk();

    // The first stop went out; the second was refused. Both are on record, and the move stopped.
    $stops = moveJobs($from, 'service_action');
    expect(array_map(fn (DaemonJob $j) => [$j->command['job']['service'], $j->state], $stops))->toBe([['docker:web', 'queued'], ['docker:worker', 'refused']])
        ->and($move->refresh()->state)->toBe('failed')
        ->and(array_column($move->stopped, 'key'))->toBe(['docker:web', 'docker:worker'])
        ->and($move->error)->toContain('couldn’t be stopped')
        ->and(MachineMoves::present($move)['can'])->toMatchArray(['rollBack' => true, 'retry' => true, 'switch' => false]);

    refuseJobs(fn () => false);
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/rollback')->assertOk()->assertJsonPath('state', 'rolling_back');
    $starts = fn () => array_values(array_filter(moveJobs($from, 'service_action'), fn (DaemonJob $j) => $j->command['job']['action'] === 'start'));
    // The web stop is still on its way, so only the worker starts now.
    expect(array_map(fn (DaemonJob $j) => $j->command['job']['service'], $starts()))->toBe(['docker:worker']);
    finishMoveJob($stops[0]);
    $starts = $starts();
    expect(array_map(fn (DaemonJob $j) => $j->command['job']['service'], $starts))->toBe(['docker:worker', 'docker:web']);

    foreach ($starts as $start) {
        finishMoveJob($start);
    }
    stopDestinationCopies($move->to);
    expect($move->refresh()->state)->toBe('rolled_back');
});

test('a switch-over that can’t record its stops sends none of them', function () {
    [$workspace, $from, , $url, $move] = moveToReady();
    // Something in the switch-over's transaction fails after the stop was queued.
    MachineMove::saving(function (MachineMove $m) {
        if ($m->state === 'switching') {
            throw new RuntimeException('The database went away.');
        }
    });

    expect(fn () => app(MachineMoves::class)->switchOver($move, $workspace->owner))->toThrow(RuntimeException::class, 'The database went away.');

    expect($move->refresh()->state)->toBe('ready')
        ->and($move->stopped)->toBeNull()
        ->and(moveJobs($from, 'service_action'))->toBe([]);
    Http::assertNotSent(fn ($request) => str_contains((string) $request->body(), '"action":"stop"'));
});

test('a stop the source never answers fails the switch-over instead of waiting for ever', function () {
    [$workspace, $from, , $url, $move] = moveToReady();
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/switch')->assertOk();
    $stop = moveJobs($from, 'service_action')[0];

    app(MachineMoves::class)->tick(CarbonImmutable::now());
    expect($move->refresh()->state)->toBe('switching');

    DaemonJob::query()->whereKey($stop->id)->update(['updated_at' => now()->subMinutes(DaemonJob::STALE_AFTER_MINUTES + 1)]);
    app(MachineMoves::class)->tick(CarbonImmutable::now());
    expect($move->refresh())->state->toBe('failed')->error->toContain('couldn’t be stopped');
});

test('rolling back while the source is offline starts its apps once it’s back', function () {
    [$workspace, $from, $to, $url, $move] = moveSwitched();
    $from->forceFill(['last_seen_at' => now()->subMinutes(10)])->save();

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/rollback')->assertOk()
        ->assertJsonPath('state', 'rolling_back')
        ->assertJsonPath('error', 'old-box is offline. Its apps are started once it’s back.');
    $starts = fn () => array_values(array_filter(moveJobs($from, 'service_action'), fn (DaemonJob $j) => $j->command['job']['action'] === 'start'));
    expect($starts())->toBe([]);
    foreach (MachineMoveApp::query()->where('state', 'removing_domains')->get() as $app) {
        finishMoveJob(DaemonJob::query()->findOrFail($app->deploy_job_id));
    }

    // Still offline: still waiting, and a machine can't be removed or moved again meanwhile.
    app(MachineMoves::class)->tick(CarbonImmutable::now());
    expect($move->refresh()->state)->toBe('rolling_back')
        ->and(MachineMoves::busy($from, $to))->toBe('A move from old-box is already under way.');

    $from->forceFill(['last_seen_at' => now()])->save();
    app(MachineMoves::class)->tick(CarbonImmutable::now());
    expect($starts())->toHaveCount(1);
    finishMoveJob($starts()[0]);
    stopDestinationCopies($move->to);
    expect($move->refresh())->state->toBe('rolled_back')->error->toBeNull();
});

test('a start the source tries and fails is reported, and doesn’t hold the rollback', function () {
    [$workspace, $from, $to, $url, $move] = moveSwitched();
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/rollback')->assertOk();
    foreach (MachineMoveApp::query()->where('state', 'removing_domains')->get() as $app) {
        finishMoveJob(DaemonJob::query()->findOrFail($app->deploy_job_id));
    }
    $start = collect(moveJobs($from, 'service_action'))->last();

    finishMoveJob($start, 'failed', error: 'No such container');

    stopDestinationCopies($move->to);
    expect($move->refresh())->state->toBe('rolled_back')
        ->error->toContain('docker:web: No such container');
});

test('a daemon older than v0.1.1-pre.60 blocks a move with data, and so does a panel that turns the data steps off', function () {
    [$workspace, , $to, $url] = moveSetup();
    // The first release that restores what another machine sent (serveroshq/daemon#33).
    expect(config('daemon.move_since'))->toBe('0.1.1-pre.60');
    $to->forceFill(['daemon_version' => 'v0.1.1-pre.59'])->save();

    $check = $this->actingAs($workspace->owner)->postJson($url.'/move-check', ['to' => $to->id])->json();
    expect($check['ready'])->toBeFalse()
        ->and($check['blocking'])->toContain('new-box’s daemon is too old to receive apps’ data. It updates itself, or run “sudo serverosd update” on it.');
    $this->actingAs($workspace->owner)->postJson($url.'/moves', ['to' => $to->id])->assertConflict()
        ->assertJsonPath('error', 'new-box’s daemon is too old to receive apps’ data. It updates itself, or run “sudo serverosd update” on it.');

    $to->forceFill(['daemon_version' => 'v0.1.1-pre.60'])->save();
    expect($this->actingAs($workspace->owner)->postJson($url.'/move-check', ['to' => $to->id])->json('ready'))->toBeTrue();

    config()->set('daemon.move_since', '');
    expect($this->actingAs($workspace->owner)->postJson($url.'/move-check', ['to' => $to->id])->json('blocking'))
        ->toContain('new-box’s daemon is too old to receive apps’ data. It updates itself, or run “sudo serverosd update” on it.');
    expect(MachineMove::query()->exists())->toBeFalse();
});

test('a machine moves one way at a time, and the database refuses a second move from it', function () {
    fakeMoveKeys();
    [$workspace, $from, $to] = moveSetup();
    $third = Machine::factory()->for($workspace)->create(['name' => 'spare-box']);
    $move = app(MachineMoves::class)->start($from, $to, $workspace->owner);

    expect(MachineMoves::busy($to, $from))->toBe('old-box is moving its apps to new-box. Finish that move first.')
        ->and(MachineMoves::busy($third, $from))->toBe('old-box is moving its apps to new-box. Finish that move first.')
        ->and(MachineMoves::busy($to, $third))->toBe('new-box is receiving apps from old-box. Finish that move first.')
        // One move into a machine at a time, so two can't deploy the same app name or port there.
        ->and(MachineMoves::busy($third, $to))->toBe('new-box is receiving apps from old-box. Finish that move first.')
        ->and($this->actingAs($workspace->owner)->postJson($workspace->url('machines/'.$to->id.'/move-check'), ['to' => $from->id])->json('blocking'))
        ->toContain('old-box is moving its apps to new-box. Finish that move first.');

    // Two starts that both got past the checks: only one row can be under way.
    expect(fn () => DB::transaction(fn () => MachineMove::query()->create(['workspace_id' => $workspace->id, 'from_machine_id' => $from->id, 'to_machine_id' => $third->id, 'state' => 'copying'])))
        ->toThrow(UniqueConstraintViolationException::class);

    app(MachineMoves::class)->cancel($move, $workspace->owner);
    expect($move->refresh()->active_from)->toBeNull()
        ->and(MachineMoves::busy($to, $from))->toBeNull();
});

test('neither machine can be removed while a move between them is under way', function () {
    [$workspace, $from, $to, $url, $move] = moveToReady();

    $this->actingAs($workspace->owner)->delete($workspace->url('machines/'.$to->id))->assertRedirect();
    $this->actingAs($workspace->owner)->delete($workspace->url('machines/'.$from->id))->assertRedirect();

    expect(Machine::query()->whereKey([$from->id, $to->id])->count())->toBe(2)
        ->and($move->refresh()->exists)->toBeTrue()
        ->and(MachineMoves::blocksRemoval($to))->toBe('A move from old-box to new-box is under way. Finish, roll back or cancel it before removing new-box.');

    app(MachineMoves::class)->cancel($move, $workspace->owner);
    $this->actingAs($workspace->owner)->delete($workspace->url('machines/'.$to->id))->assertRedirect();
    expect(Machine::query()->whereKey($to->id)->exists())->toBeFalse();
});

test('pushes and deploy hooks follow the apps to the destination, and come back on a rollback', function () {
    $hooked = null;
    [$workspace, $from, $to, $url, $move] = moveToReady(function (Machine $from) use (&$hooked) {
        $from->forceFill(['app_settings' => ['shop' => ['deploy_on_push' => true, 'branch' => 'main', 'push_only_newest' => false]]])->save();
        $hooked = AppDeployHook::query()->forceCreate(['machine_id' => $from->id, 'service' => 'shop', 'token_hash' => hash('sha256', 'hook'), 'hint' => 'abcd']);
    });

    // While switching, a push can't start the stopped app on the source.
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/switch')->assertOk();
    expect($from->refresh()->app_settings['shop']['deploy_on_push'])->toBeFalse()
        ->and($hooked->refresh()->machine_id)->toBe($from->id);

    finishStops($from, $to);
    copyEverything($from, $to, $move);
    foreach (MachineMoveApp::query()->where('state', 'deploying_domains')->get() as $app) {
        finishMoveJob(DaemonJob::query()->findOrFail($app->deploy_job_id));
    }

    // Switched: the destination answers pushes and the deploy hook.
    expect($move->refresh()->state)->toBe('switched')
        ->and($to->refresh()->app_settings['shop'])->toMatchArray(['deploy_on_push' => true, 'branch' => 'main', 'push_only_newest' => false])
        ->and($hooked->refresh()->machine_id)->toBe($to->id);

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/rollback')->assertOk();
    expect($from->refresh()->app_settings['shop']['deploy_on_push'])->toBeTrue()
        ->and($to->refresh()->app_settings['shop']['deploy_on_push'])->toBeFalse()
        ->and($hooked->refresh()->machine_id)->toBe($from->id);
});

test('a move with a tunnel goes over and back as the machines report to the gateway', function () {
    [$workspace, $from, $to, $url, $move] = moveToReady(fn (Machine $from) => withMoveTunnel($from));
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/switch', ['tunnel_token' => moveTunnelToken()])->assertOk();
    finishThroughGateway(moveJobs($from, 'service_action')[0]);
    finishThroughGateway(moveJobs($to, 'service_action')[0]);
    copyEverything($from, $to, $move);
    foreach (MachineMoveApp::query()->where('state', 'deploying_domains')->get() as $app) {
        finishThroughGateway(DaemonJob::query()->findOrFail($app->deploy_job_id));
    }
    $queuedTunnel = fn (Machine $machine) => DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'tunnel')->where('state', 'queued')->sole();

    // The gateway drops the token from the job it finishes; the move still has it.
    $up = $queuedTunnel($to);
    finishThroughGateway($up, result: ['tunnel' => ['state' => 'connected', 'tunnel_id' => MOVE_TUNNEL_ID, 'plain_http' => true]]);
    expect($up->refresh()->command['job'])->not->toHaveKey('token')
        ->and($move->refresh()->tunnel_token)->toBe(moveTunnelToken());
    finishThroughGateway($queuedTunnel($from));
    expect($move->refresh())->state->toBe('switched')->receiver_state->toBe('revoking');

    $revoke = collect(moveJobs($to, 'backup_receiver'))->last();
    finishThroughGateway($revoke);
    expect($move->refresh()->receiver_state)->toBe('revoked');

    // Back again: the token the move kept starts the tunnel on the source.
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/rollback')->assertOk();
    $back = $queuedTunnel($from);
    expect($back->command['job']['token'])->toBe(moveTunnelToken());
    finishThroughGateway($back);
    foreach (MachineMoveApp::query()->where('state', 'removing_domains')->get() as $app) {
        finishThroughGateway(DaemonJob::query()->findOrFail($app->deploy_job_id));
    }
    foreach (DaemonJob::query()->where('machine_id', $from->id)->where('kind', 'service_action')->where('state', 'queued')->get() as $start) {
        finishThroughGateway($start);
    }
    expect($move->refresh()->state)->toBe('rolling_back');
    finishThroughGateway($queuedTunnel($to));

    stopDestinationCopies($move->to);
    expect($move->refresh())->state->toBe('rolled_back')->error->toBeNull()
        ->and($move->tunnel_token)->toBeNull()
        ->and(DaemonJob::query()->where('kind', 'tunnel')->get()->contains(fn (DaemonJob $j) => isset($j->command['job']['token'])))->toBeFalse();
});

test('moves are off unless the panel turns them on, but the check, the file and a move under way still work', function () {
    [$workspace, $from, $to, $url, $move] = moveToReady();
    config()->set('serveros.moves', false);

    $this->actingAs($workspace->owner)->postJson($workspace->url('machines/'.$to->id.'/moves'), ['to' => $from->id])->assertNotFound();
    expect(fn () => app(MachineMoves::class)->start($to, $from, $workspace->owner))->toThrow(RuntimeException::class, 'Moving apps isn’t turned on for this panel.');
    $this->actingAs($workspace->owner)->postJson($url.'/move-check', ['to' => $to->id])->assertOk();
    $this->actingAs($workspace->owner)->get($url.'/machine-file')->assertOk();
    $this->actingAs($workspace->owner)->get($url.'/settings')
        ->assertInertia(fn (Assert $page) => $page->where('movesEnabled', false)->where('move.id', $move->id));

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/cancel')->assertOk()->assertJsonPath('state', 'cancelled');
    expect(MachineMove::query()->count())->toBe(1);
});

test('with moves set to staff, only the panel’s admins see and start them', function () {
    [$workspace, $from, $to, $url] = moveSetup();
    config()->set('serveros.moves', 'staff');

    $this->actingAs($workspace->owner)->get($url.'/settings')->assertInertia(fn (Assert $page) => $page->where('movesEnabled', false));
    $this->actingAs($workspace->owner)->postJson($url.'/moves', ['to' => $to->id])->assertNotFound();
    expect(fn () => app(MachineMoves::class)->start($from, $to, $workspace->owner))->toThrow(RuntimeException::class, 'Moving apps isn’t turned on for this panel.');

    $workspace->owner->forceFill(['is_admin' => true, 'two_factor_confirmed_at' => now()])->save();
    expect(MachineMoves::enabled($workspace->owner->refresh()))->toBeTrue()
        ->and(MachineMoves::enabled(null))->toBeFalse();
    $this->actingAs($workspace->owner)->get($url.'/settings')->assertInertia(fn (Assert $page) => $page->where('movesEnabled', true));
});

test('moves read the setting as people write it in .env', function (mixed $setting, bool $on) {
    config()->set('serveros.moves', $setting);

    expect(MachineMoves::enabled())->toBe($on);
})->with([
    'true' => [true, true],
    'the word true' => ['true', true],
    'false' => [false, false],
    'unset' => [null, false],
    'the word false' => ['false', false],
]);

test('an app with data the move can’t copy can’t move', function () {
    [$workspace, $from, $to, $url] = moveSetup();
    $inventory = $from->inventory;
    $inventory['services'][] = ['key' => 'docker:mongo', 'name' => 'serveros-shopdb-mongo-1', 'kind' => 'database', 'status' => 'running', 'managed' => true, 'origin' => 'created', 'details' => ['managed' => 'true', 'compose_project' => 'serveros-shopdb', 'backup' => 'mongodump']];
    $from->forceFill(['inventory' => $inventory])->save();

    $check = $this->actingAs($workspace->owner)->postJson($url.'/move-check', ['to' => $to->id])->json();

    expect($check['ready'])->toBeFalse()
        ->and($check['blocking'])->toContain('shopdb keeps data ServerOS can’t copy to another machine yet (mongodump), so it can’t be moved.');
    $this->actingAs($workspace->owner)->postJson($url.'/moves', ['to' => $to->id])->assertConflict();
    expect(MachineMove::query()->exists())->toBeFalse();
});

test('a copy whose container never shows up on the destination fails instead of waiting for ever', function () {
    fakeMoveKeys();
    [$workspace, $from, $to, $url] = moveSetup();
    $this->actingAs($workspace->owner)->postJson($url.'/moves', ['to' => $to->id])->assertAccepted();
    $move = MachineMove::query()->sole();
    finishMoveJob(moveJobs($to, 'backup_receiver')[0], result: ['host_key' => 'k']);
    // The destination runs something else: a container named differently.
    $to->forceFill(['inventory' => ['services' => [], 'listeners' => [], 'firewall' => ['backend' => 'ufw', 'active' => true]]])->save();
    foreach (moveJobs($to, 'deploy') as $deploy) {
        finishMoveJob($deploy);
    }
    foreach (MachineMoveCopy::query()->get() as $copy) {
        finishMoveJob(DaemonJob::query()->findOrFail($copy->backup_job_id), result: [
            'snapshot' => '1700-move1', 'location' => "sftp://203.0.113.20/moves/{$move->id}/{$copy->container}/1700-move1",
        ]);
    }
    expect(MachineMoveCopy::query()->pluck('state')->unique()->all())->toBe(['sent']);

    $this->travel(29)->minutes();
    $to->forceFill(['last_seen_at' => now()])->save();
    app(MachineMoves::class)->tick(CarbonImmutable::now());
    expect($move->refresh()->state)->toBe('copying');

    $this->travel(2)->minutes();
    $to->forceFill(['last_seen_at' => now()])->save();
    app(MachineMoves::class)->tick(CarbonImmutable::now());
    expect($move->refresh())->state->toBe('failed')
        ->error->toContain('never showed up on new-box');
});

test('a key the destination didn’t take off stays on record and is taken off again', function () {
    [$workspace, $from, $to, $url, $move] = moveSwitched();
    $revokes = fn () => array_values(array_filter(moveJobs($to, 'backup_receiver'), fn (DaemonJob $j) => $j->command['job']['public_keys'] === []));
    expect($revokes())->toHaveCount(1);

    finishMoveJob($revokes()[0], 'failed', error: 'authorized_keys is read-only');
    expect($move->refresh()->receiver_state)->toBe('revoking');

    // The destination is offline: nothing is sent until it's back.
    $to->forceFill(['last_seen_at' => now()->subMinutes(10)])->save();
    app(MachineMoves::class)->tick(CarbonImmutable::now());
    expect($revokes())->toHaveCount(1)->and($move->refresh()->receiver_state)->toBe('revoking');

    $to->forceFill(['last_seen_at' => now()])->save();
    app(MachineMoves::class)->tick(CarbonImmutable::now());
    expect($revokes())->toHaveCount(2);
    finishMoveJob($revokes()[1]);
    expect($move->refresh()->receiver_state)->toBe('revoked');

    app(MachineMoves::class)->tick(CarbonImmutable::now());
    expect($revokes())->toHaveCount(2);
});

test('nothing deploys an app on the source while it switches over, and a deploy on its way holds the switch-over', function () {
    [$workspace, $from, $to, $url, $move] = moveToReady();
    $queue = app(DaemonJobQueue::class);
    $spec = moveJobs($from, 'deploy')[0]->command['job'];

    // A deploy still on its way on the source, sent before the move started: the switch-over waits for it.
    $running = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $from->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy',
        'service' => 'shop', 'state' => 'running', 'command' => ['job' => $spec],
    ]);
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/switch')->assertConflict()
        ->assertJsonPath('error', 'shop is being deployed on old-box. Switch over once that has finished.');
    $running->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/switch')->assertOk();
    // A push deploy held in the panel, waiting for the deploy before it.
    $held = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $from->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy',
        'service' => 'shop', 'state' => 'queued', 'held' => true, 'command' => ['job' => $spec],
    ]);

    // A push, a deploy hook or a Docker Hub redeploy all queue a deploy: refused.
    expect(fn () => $queue->deploy($from, $workspace->owner, $spec))
        ->toThrow(RuntimeException::class, 'shop is moving to new-box. Finish or roll back the move before deploying it on old-box.');
    // A deploy held from before is refused once it's let go.
    $queue->release($held->refresh());
    expect($held->refresh()->state)->toBe('refused')
        ->and($held->error['message'])->toBe('shop is moving to new-box. Finish or roll back the move before deploying it on old-box.');
    // The destination and other apps aren't held.
    expect($queue->deploy($to, $workspace->owner, ['service' => 'other', ...array_diff_key($spec, ['service' => true])])->state)->not->toBe('refused');
});

test('nothing deploys an app on the source while the move copies it, so the copies stay of the containers it runs', function () {
    [$workspace, $from, , , $move] = moveToReady();
    $queue = app(DaemonJobQueue::class);
    $spec = moveJobs($from, 'deploy')[0]->command['job'];

    expect(fn () => $queue->deploy($from, $workspace->owner, $spec))
        ->toThrow(RuntimeException::class, 'shop is being copied to new-box for a move. Cancel the move before deploying it on old-box.');

    $this->actingAs($workspace->owner)->postJson($workspace->url('machines/'.$from->id.'/moves/'.$move->id.'/cancel'))->assertOk();
    expect($queue->deploy($from, $workspace->owner, $spec)->state)->not->toBe('refused');
});

test('a switch-over refuses when a container it copies from was replaced since the move started', function () {
    [$workspace, $from, , $url, $move] = moveToReady();
    // A rollback on the source (not a deploy, so nothing refused it) runs another release now.
    $inventory = $from->inventory;
    $inventory['services'][0]['name'] = 'serveros-shop-cccccccccccc';
    $from->forceFill(['inventory' => $inventory])->save();

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/switch')->assertConflict()
        ->assertJsonPath('error', 'serveros-shop-aaaaaaaaaaaa on old-box has changed since the move started, so its data can’t be copied from it. Cancel the move and start it again.');
    expect($move->refresh()->state)->toBe('ready')
        ->and(moveJobs($from, 'service_action'))->toBe([]);
});

test('a job reported twice moves a copy on once', function () {
    fakeMoveKeys();
    [$workspace, $from, $to, $url] = moveSetup();
    $this->actingAs($workspace->owner)->postJson($url.'/moves', ['to' => $to->id])->assertAccepted();
    $move = MachineMove::query()->sole();
    finishMoveJob(moveJobs($to, 'backup_receiver')[0], result: ['host_key' => 'ssh-ed25519 AAAAhostkey']);
    destinationRuns($to);
    foreach (moveJobs($to, 'deploy') as $deploy) {
        finishMoveJob($deploy, result: ['commit' => $deploy->command['job']['commit'] ?? null]);
    }

    $send = moveJobs($from, 'backup_to')[0];
    $result = ['snapshot' => '1700-move1', 'bytes' => 2048, 'location' => "sftp://203.0.113.20/moves/{$move->id}/serveros-shop-aaaaaaaaaaaa/1700-move1"];
    // The gateway and the tick both report it at once: while one has read
    // the copy as sending, the other applies the result and queues the restore.
    $other = false;
    MachineMoveCopy::retrieved(function (MachineMoveCopy $copy) use (&$other, $send) {
        if (! $other && $copy->state === 'sending' && $copy->backup_job_id === $send->id) {
            $other = true;
            app(MachineMoves::class)->jobFinished($send->refresh());
        }
    });
    finishMoveJob($send, result: $result);

    $copy = MachineMoveCopy::query()->where('backup_job_id', $send->id)->sole();
    expect($other)->toBeTrue()
        ->and($copy->state)->toBe('restoring')
        ->and(moveJobs($to, 'restore'))->toHaveCount(1);

    // Reported again later, it changes nothing either.
    app(MachineMoves::class)->jobFinished($send->refresh());
    app(MachineMoves::class)->tick(CarbonImmutable::now());
    expect($copy->refresh()->state)->toBe('restoring')
        ->and(moveJobs($to, 'restore'))->toHaveCount(1);

    // A deploy reported again doesn't deploy the app a second time either.
    $deploy = moveJobs($to, 'deploy')[0];
    app(MachineMoves::class)->jobFinished($deploy->refresh());
    expect(moveJobs($to, 'deploy'))->toHaveCount(2);
});

test('an app in a project can’t move yet', function () {
    [$workspace, $from, $to, $url] = moveSetup();
    $project = new Project(['name' => 'Storefront']);
    $project->forceFill(['workspace_id' => $workspace->id])->save();
    (new ProjectNode(['machine_id' => $from->id, 'name' => 'shop', 'kind' => 'app']))->forceFill(['project_id' => $project->id])->save();

    $check = moveCheck($workspace, $url, $to);
    expect($check['ready'])->toBeFalse()
        ->and($check['blocking'])->toContain('shop is in the project Storefront. Moves don’t take projects along yet, so its links and private network wouldn’t follow it.');
});

test('the destination gets the version the source runs, not a newer deploy it rolled back from', function () {
    fakeMoveKeys();
    [$workspace, $from, $to, $url] = moveSetup();
    // Deployed b, then rolled back to a.
    moveDeploy($from, 'shop', [
        'repo' => 'https://github.com/acme/shop', 'commit' => str_repeat('b', 40), 'dockerfile' => 'Dockerfile',
        'domains' => ['shop.example.com'], 'port' => 3000,
    ])->forceFill(['created_at' => now()->addMinute()])->save();
    DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $from->id, 'user_id' => $workspace->owner_id, 'kind' => 'rollback',
        'service' => 'shop', 'state' => 'succeeded', 'result' => ['commit' => str_repeat('a', 40)], 'command' => ['job' => ['type' => 'rollback', 'service' => 'shop']],
    ])->forceFill(['created_at' => now()->addMinutes(2)])->save();

    $this->actingAs($workspace->owner)->postJson($url.'/moves', ['to' => $to->id])->assertAccepted();

    $shop = collect(moveJobs($to, 'deploy'))->first(fn (DaemonJob $j) => $j->service === 'shop');
    expect($shop->command['job']['commit'])->toBe(str_repeat('a', 40));
});

test('rolling back points Cloudflare records back at the source instead of deleting them', function () {
    $cloudflare = null;
    [$workspace, $from, $to, $url, $move] = moveSwitched(function (Machine $from) use (&$cloudflare) {
        $cloudflare = FakeCloudflare::install(strict: false);
        $cloudflare->zone('example.com');
        $from->workspace->integrations()->create([
            'provider' => 'cloudflare', 'label' => 'Acme', 'credentials' => ['token' => FakeCloudflare::TOKEN],
            'fingerprint' => Integration::fingerprintOf('cloudflare', ['token' => FakeCloudflare::TOKEN]),
            'meta' => ['account' => 'Acme', 'zones' => 1], 'status' => Integration::CONNECTED, 'last_checked_at' => now(),
        ]);
        $from->forceFill(['ip_address' => '203.0.113.10'])->save();
        app(CloudflareDns::class)->point($from, 'shop', ['shop.example.com']);
    });

    // The switch-over pointed the record at the destination.
    expect($cloudflare->recordsNamed('shop.example.com'))->toHaveCount(1)
        ->and($cloudflare->recordsNamed('shop.example.com')[0]['content'])->toBe('203.0.113.20');

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/rollback')->assertOk();
    $redeploy = DaemonJob::query()->findOrFail(MachineMoveApp::query()->where('name', 'shop')->sole()->deploy_job_id);
    expect($redeploy->command['job']['domains'])->toBe([]);

    // The destination finishes deploying without the domain, as the machine reports it.
    $this->withHeaders(['X-Gateway-Secret' => 'test-gateway-secret'])
        ->postJson('/api/gateway/machines/'.$to->uid.'/ingest', ['envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => ['job_id' => $redeploy->id, 'state' => 'succeeded']]]])
        ->assertOk();

    $records = $cloudflare->recordsNamed('shop.example.com');
    expect($records)->toHaveCount(1)
        ->and($records[0]['content'])->toBe('203.0.113.10')
        ->and(IntegrationDnsRecord::query()->sole()->machine_id)->toBe($from->id);
});

/** The workspace has a Cloudflare account connected, as far as the panel knows. */
function moveCloudflare(Workspace $workspace): void
{
    $workspace->integrations()->create([
        'provider' => 'cloudflare', 'label' => 'Acme', 'credentials' => ['token' => FakeCloudflare::TOKEN],
        'fingerprint' => Integration::fingerprintOf('cloudflare', ['token' => FakeCloudflare::TOKEN]),
        'meta' => ['account' => 'Acme', 'zones' => 1], 'status' => Integration::CONNECTED, 'last_checked_at' => now(),
    ]);
}

test('a move that breaks while following a job never stops what else follows that job', function () {
    Exceptions::fake();
    Queue::fake([PointCloudflareDomains::class]);
    [$workspace, $from] = moveSetup();
    moveCloudflare($workspace);
    app()->bind(MachineMoves::class, fn () => new class
    {
        public function jobFinished(DaemonJob $job): void
        {
            throw new RuntimeException('A move bug.');
        }
    });
    $deploy = moveDeploy($from, 'shop', ['repo' => 'https://github.com/acme/shop', 'commit' => str_repeat('a', 40), 'domains' => ['shop.example.com']]);
    $deploy->forceFill(['state' => 'running'])->save();

    finishThroughGateway($deploy);

    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'A move bug.');
    Queue::assertPushed(PointCloudflareDomains::class, fn (PointCloudflareDomains $job) => $job->finishedJobId === $deploy->id);
});

test('a machine a move is under way to or from can’t go to another workspace', function () {
    [$workspace, $from, $to, $url, $move] = moveToReady();

    foreach ([$from, $to] as $machine) {
        $this->actingAs($workspace->owner)->post('/workspaces', ['name' => 'Client B', 'machines' => [$machine->id]])
            ->assertSessionHasErrors(['machines' => "A move from old-box to new-box is under way. Finish, roll back or cancel it before moving {$machine->name} to another workspace."]);
        expect($machine->refresh()->workspace_id)->toBe($workspace->id);
    }
    expect(Workspace::query()->where('name', 'Client B')->exists())->toBeFalse();

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/cancel')->assertOk();
    $this->actingAs($workspace->owner)->post('/workspaces', ['name' => 'Client B', 'machines' => [$from->id]])->assertSessionHasNoErrors();
    expect($from->refresh()->workspace_id)->toBe(Workspace::query()->where('name', 'Client B')->sole()->id);
});

test('rolling back during the switch-over starts an app only once its stop has finished', function () {
    [$workspace, $from, , $url, $move] = moveToReady();
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/switch')->assertOk();
    $stop = moveJobs($from, 'service_action')[0];
    expect($stop->command['job'])->toMatchArray(['action' => 'stop', 'service' => 'docker:web'])->and($stop->state)->toBe('queued');

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/rollback')->assertOk()->assertJsonPath('state', 'rolling_back');
    $starts = fn () => array_values(array_filter(moveJobs($from, 'service_action'), fn (DaemonJob $j) => $j->command['job']['action'] === 'start'));
    app(MachineMoves::class)->tick(CarbonImmutable::now());
    expect($starts())->toBe([])->and($move->refresh()->state)->toBe('rolling_back');

    // The machine finishes the stop, then gets the start.
    finishMoveJob($stop);
    expect($starts())->toHaveCount(1)->and($starts()[0]->command['job']['service'])->toBe('docker:web');
    finishMoveJob($starts()[0]);
    stopDestinationCopies($move->to);
    expect($move->refresh()->state)->toBe('rolled_back');
});

test('with Cloudflare connected, a tunnel’s records stay on the tunnel through the switch-over and a rollback', function () {
    $cloudflare = null;
    [$workspace, $from, $to, $url, $move] = moveToReady(function (Machine $from) use (&$cloudflare) {
        $cloudflare = FakeCloudflare::install(strict: false);
        $cloudflare->zone('example.com');
        moveCloudflare($from->workspace);
        withMoveTunnel($from);
        app(CloudflareDns::class)->point($from, 'shop', ['shop.example.com']);
    });
    $onTunnel = function () use ($cloudflare) {
        $records = $cloudflare->recordsNamed('shop.example.com');
        expect($records)->toHaveCount(1)
            ->and($records[0])->toMatchArray(['type' => 'CNAME', 'content' => MOVE_TUNNEL_ID.'.cfargotunnel.com', 'proxied' => true]);
    };
    $onTunnel();

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/switch', ['tunnel_token' => moveTunnelToken()])->assertOk();
    foreach (moveJobs($from, 'service_action') as $stop) {
        finishThroughGateway($stop);
    }
    foreach (moveJobs($to, 'service_action') as $stop) {
        finishThroughGateway($stop);
    }
    copyEverything($from, $to, $move);
    // The destination deploys with the domains before the tunnel has moved to it.
    foreach (MachineMoveApp::query()->where('state', 'deploying_domains')->get() as $app) {
        finishThroughGateway(DaemonJob::query()->findOrFail($app->deploy_job_id));
    }
    $onTunnel();
    $tunnel = ['tunnel' => ['state' => 'connected', 'tunnel_id' => MOVE_TUNNEL_ID, 'plain_http' => true]];
    finishThroughGateway(moveJobs($to, 'tunnel')[0], result: $tunnel);
    finishThroughGateway(collect(moveJobs($from, 'tunnel'))->last());
    expect($move->refresh()->state)->toBe('switched')
        ->and($from->refresh()->tunnel)->toBeNull();
    $onTunnel();

    // Rolling back: the destination lets go of the domains before the tunnel is back on the source.
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/rollback')->assertOk();
    foreach (MachineMoveApp::query()->where('state', 'removing_domains')->get() as $app) {
        finishThroughGateway(DaemonJob::query()->findOrFail($app->deploy_job_id));
    }
    $onTunnel();
    expect(IntegrationDnsRecord::query()->sole()->machine_id)->toBe($from->id);
});

/** Scaling is on for the machine's daemon, and the shop app scales itself on it. */
function moveAutoscaled(Machine $machine): void
{
    config()->set('daemon.scaling_since', '0.1.1-pre.54');
    $settings = $machine->app_settings ?? [];
    $settings['shop'] = [...($settings['shop'] ?? []), 'scaling' => ['mode' => 'auto', 'min' => 1, 'max' => 4, 'cpu_target' => 60, 'user_id' => $machine->workspace->owner_id]];
    $machine->forceFill(['app_settings' => $settings])->save();
}

/** The machine reports the app's container stopped. */
function moveContainerStopped(Machine $machine, string $key): void
{
    $inventory = $machine->inventory;
    foreach ($inventory['services'] as $i => $service) {
        if ($service['key'] === $key) {
            $inventory['services'][$i]['status'] = 'exited';
        }
    }
    $inventory['complete'] = true;
    $machine->forceFill(['inventory' => $inventory, 'inventory_scanned_at' => now(), 'last_seen_at' => now()])->save();
}

test('the autoscaler and scaling leave an app alone on both machines while a move switches it over, and the source stays stopped after', function () {
    [$workspace, $from, $to, $url, $move] = moveToReady(fn (Machine $from) => moveAutoscaled($from));
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/switch')->assertOk();
    finishMoveJob(moveJobs($from, 'service_action')[0]);
    // Long enough after the last change that a copy gone from the list has stopped.
    $this->travel(3)->minutes();
    moveContainerStopped($from, 'docker:web');

    $decision = app(Autoscaler::class)->decide($from->fresh(), 'shop');
    expect($decision['action'])->toBe('hold')
        ->and($decision['reason']->english())->toBe('Holding steady: a move is taking the app to another machine.');
    app(Autoscaler::class)->run();
    expect(DaemonJob::query()->where('kind', 'scale')->exists())->toBeFalse();

    // Nor by hand, on either machine.
    foreach ([$from, $to] as $machine) {
        expect(fn () => app(DaemonJobQueue::class)->queue($machine->fresh(), $workspace->owner, 'scale', ['type' => 'scale', 'service' => 'shop', 'replicas' => 2], 'shop'))
            ->toThrow(RuntimeException::class, 'shop is moving from old-box to new-box. Its copies can change once the move is finished or rolled back.');
    }

    // Once the move is over, the source's app stays stopped, as if stopped by hand.
    finishStops($to);
    copyEverything($from, $to, $move);
    foreach (MachineMoveApp::query()->where('state', 'deploying_domains')->get() as $app) {
        finishMoveJob(DaemonJob::query()->findOrFail($app->deploy_job_id));
    }
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/finish')->assertOk();
    expect(app(Autoscaler::class)->decide($from->fresh(), 'shop')['reason']->english())->toBe('Holding steady: the app was stopped. Start it again to scale it.')
        ->and($to->fresh()->app_settings['shop'])->not->toHaveKey('stopped');
});

test('a rolled back app is the source’s to scale again', function () {
    [$workspace, $from, $to, $url, $move] = moveSwitched(fn (Machine $from) => moveAutoscaled($from));
    expect(AppScaling::stoppedByHand($from->fresh(), 'shop'))->toBeTrue();

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/rollback')->assertOk();
    foreach (MachineMoveApp::query()->where('state', 'removing_domains')->get() as $app) {
        finishMoveJob(DaemonJob::query()->findOrFail($app->deploy_job_id));
    }
    expect(AppScaling::stoppedByHand($from->fresh(), 'shop'))->toBeTrue();
    foreach (array_filter(moveJobs($from, 'service_action'), fn (DaemonJob $j) => $j->command['job']['action'] === 'start') as $start) {
        finishMoveJob($start);
    }
    stopDestinationCopies($move->to);
    expect($move->refresh()->state)->toBe('rolled_back')
        ->and(AppScaling::stoppedByHand($from->fresh(), 'shop'))->toBeFalse()
        // The copy left on the destination, which took the app's scaling at the switch-over, stays stopped.
        ->and(AppScaling::stoppedByHand($to->fresh(), 'shop'))->toBeTrue();
});

test('the final copy restores the databases with nothing else of the moved apps running on the destination, then the files, then deploys them again', function () {
    [$workspace, $from, $to, $url, $move] = moveToReady();
    $roundOne = count(moveJobs($to, 'restore'));
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/switch')->assertOk();

    // The shop app on the destination uses the database: it stops. The database keeps running to be restored into.
    $quiet = moveJobs($to, 'service_action');
    expect(array_map(fn (DaemonJob $j) => [$j->command['job']['service'], $j->command['job']['action']], $quiet))->toBe([['docker:web2', 'stop']])
        ->and($move->refresh()->destination_stopped)->toBe([['key' => 'docker:web2', 'job' => $quiet[0]->id]]);

    // Nothing is copied until it has stopped.
    finishStops($from);
    expect(count(moveJobs($from, 'backup_to')))->toBe(2);
    finishMoveJob($quiet[0]);
    foreach (MachineMoveCopy::query()->where('state', 'sending')->get() as $copy) {
        finishMoveJob(DaemonJob::query()->findOrFail($copy->backup_job_id), result: [
            'snapshot' => '1700-move2', 'bytes' => 2048, 'location' => "sftp://203.0.113.20/moves/{$move->id}/{$copy->container}/1700-move2",
        ]);
    }

    // The database first; the files, whose restore starts their container again, and the deploys only after.
    $restores = fn () => array_slice(moveJobs($to, 'restore'), $roundOne);
    expect(array_map(fn (DaemonJob $j) => $j->command['job']['service'], $restores()))->toBe(['docker:pg2'])
        ->and(array_filter(moveJobs($to, 'deploy'), fn (DaemonJob $j) => ($j->command['job']['domains'] ?? []) !== []))->toBe([]);
    finishMoveJob($restores()[0]);
    expect(array_map(fn (DaemonJob $j) => $j->command['job']['service'], $restores()))->toBe(['docker:pg2', 'docker:web2']);
    finishMoveJob($restores()[1]);

    // The deploys with the domains start the apps again.
    expect(MachineMoveApp::query()->pluck('state', 'name')->all())->toBe(['shop' => 'deploying_domains', 'shopdb' => 'deploying_domains']);
});

test('a destination stop that didn’t go through fails the switch-over, and is sent again on a retry', function () {
    [$workspace, $from, $to, $url, $move] = moveToReady();
    refuseJobs(fn (array $job) => ($job['action'] ?? null) === 'stop' && ($job['service'] ?? null) === 'docker:web2');
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/switch')->assertOk();
    finishStops($from);

    expect($move->refresh())->state->toBe('failed')
        ->error->toBe('Some of the apps on new-box couldn’t be stopped before the final copy restores their databases. Try again, or roll back.')
        ->and(count(moveJobs($from, 'backup_to')))->toBe(2);

    refuseJobs(fn () => false);
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/retry')->assertOk()->assertJsonPath('state', 'switching');
    $stops = moveJobs($to, 'service_action');
    expect($stops)->toHaveCount(2)->and($stops[1]->command['job'])->toMatchArray(['service' => 'docker:web2', 'action' => 'stop']);
    finishMoveJob($stops[1]);
    expect(count(moveJobs($from, 'backup_to')))->toBe(4);
});

test('a key the destination keeps turning down is tried less often each time, and the move says so', function () {
    [$workspace, $from, $to, $url, $move] = moveSwitched();
    $revokes = fn () => array_values(array_filter(moveJobs($to, 'backup_receiver'), fn (DaemonJob $j) => $j->command['job']['public_keys'] === []));
    $tick = function () use ($to) {
        $to->forceFill(['last_seen_at' => now()])->save();
        app(MachineMoves::class)->tick(CarbonImmutable::now());
    };
    $left = 'new-box hasn’t taken this move’s key off its backup receiver yet. ServerOS keeps trying, less often each time. Check new-box’s daemon is running and up to date.';

    // The first is tried again on the next minute, then 2, then 4 minutes after each.
    finishMoveJob($revokes()[0], 'failed', error: 'authorized_keys is read-only');
    $tick();
    expect($revokes())->toHaveCount(2);
    finishMoveJob($revokes()[1], 'failed', error: 'authorized_keys is read-only');
    $tick();
    expect($revokes())->toHaveCount(2);
    $this->travel(2)->minutes();
    $tick();
    expect($revokes())->toHaveCount(3)->and($move->refresh()->error)->toBeNull();
    finishMoveJob($revokes()[2], 'failed', error: 'authorized_keys is read-only');
    foreach (range(1, 3) as $minute) {
        $this->travel(1)->minutes();
        $tick();
    }
    expect($revokes())->toHaveCount(3);
    $this->travel(1)->minutes();
    $tick();
    expect($revokes())->toHaveCount(4)
        ->and($move->refresh()->error)->toBe($left)
        ->and(MachineMoves::present($move)['error'])->toBe($left);

    // Once it's gone, the move stops saying so.
    finishMoveJob($revokes()[3]);
    expect($move->refresh())->receiver_state->toBe('revoked')->error->toBeNull();
});

/** @return list<DaemonJob> the machine's jobs of the kind that are still on their way */
function queuedMoveJobs(Machine $machine, string $kind): array
{
    return array_values(array_filter(moveJobs($machine, $kind), fn (DaemonJob $j) => $j->refresh()->state === 'queued'));
}

test('rolling back stops the copies on the destination once they’ve let go of the domains, keeps them, and closes the ports the move opened', function () {
    [$workspace, $from, $to, $url, $move] = moveToReady(fn (Machine $from) => pastJob($from, 'firewall_rule', ['type' => 'firewall_rule', 'action' => 'open', 'rule' => '8080/tcp'], 30));
    finishMoveJob(queuedMoveJobs($to, 'firewall_rule')[0]);
    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/switch')->assertOk();
    finishStops($from, $to);
    copyEverything($from, $to, $move);
    foreach (MachineMoveApp::query()->where('state', 'deploying_domains')->get() as $app) {
        finishMoveJob(DaemonJob::query()->findOrFail($app->deploy_job_id));
    }
    expect($move->refresh()->state)->toBe('switched');
    $before = count(moveJobs($to, 'service_action'));

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/rollback')->assertOk();
    $close = queuedMoveJobs($to, 'firewall_rule');
    expect($close)->toHaveCount(1)
        ->and($close[0]->command['job'])->toBe(['type' => 'firewall_rule', 'action' => 'close', 'rule' => '8080/tcp']);
    finishMoveJob($close[0]);
    finishStops($from);
    foreach (queuedMoveJobs($from, 'service_action') as $start) {
        finishMoveJob($start);
    }
    foreach (MachineMoveApp::query()->where('state', 'removing_domains')->get() as $app) {
        finishMoveJob(DaemonJob::query()->findOrFail($app->deploy_job_id));
    }

    // Not until the destination has said what runs there since it let go of the domains.
    expect(count(moveJobs($to, 'service_action')))->toBe($before)
        ->and($move->refresh()->state)->toBe('rolling_back');
    $to->forceFill(['inventory_scanned_at' => now()->addSecond()])->save();
    app(MachineMoves::class)->tick(CarbonImmutable::now());
    $stops = array_slice(moveJobs($to, 'service_action'), $before);
    expect(array_map(fn (DaemonJob $j) => [$j->command['job']['service'], $j->command['job']['action']], $stops))->toBe([['docker:web2', 'stop'], ['docker:pg2', 'stop']])
        ->and($move->refresh()->state)->toBe('rolling_back');

    foreach ($stops as $stop) {
        finishMoveJob($stop);
    }
    expect($move->refresh())->state->toBe('rolled_back')->error->toBeNull()
        ->and(MachineMoves::present($move)['firewall'])->toBe([['rule' => '8080/tcp', 'state' => 'closed', 'error' => null]])
        ->and(moveJobs($to, 'service_remove'))->toBe([]);
});

test('cancelling closes the ports the move opened on the destination, and leaves ones that were open there already', function () {
    [$workspace, $from, $to, $url, $move] = moveToReady(function (Machine $from, Machine $to) {
        pastJob($from, 'firewall_rule', ['type' => 'firewall_rule', 'action' => 'open', 'rule' => '8080/tcp'], 30);
        pastJob($from, 'firewall_rule', ['type' => 'firewall_rule', 'action' => 'open', 'rule' => '9000/tcp'], 25);
        pastJob($to, 'firewall_rule', ['type' => 'firewall_rule', 'action' => 'open', 'rule' => '9000/tcp'], 20);
    });
    $opening = queuedMoveJobs($to, 'firewall_rule');
    expect(array_map(fn (DaemonJob $j) => $j->command['job']['rule'], $opening))->toBe(['8080/tcp']);
    finishMoveJob($opening[0]);
    expect($move->refresh()->state)->toBe('ready');

    $this->actingAs($workspace->owner)->postJson($url.'/moves/'.$move->id.'/cancel')->assertOk();
    $closing = queuedMoveJobs($to, 'firewall_rule');
    expect(array_map(fn (DaemonJob $j) => $j->command['job'], $closing))->toBe([['type' => 'firewall_rule', 'action' => 'close', 'rule' => '8080/tcp']]);
    finishMoveJob($closing[0]);

    expect(MachineMoves::present($move->refresh())['firewall'])->toBe([
        ['rule' => '8080/tcp', 'state' => 'closed', 'error' => null],
        ['rule' => '9000/tcp', 'state' => 'opened', 'error' => null],
    ])->and(queuedMoveJobs($to, 'firewall_rule'))->toBe([]);
});
