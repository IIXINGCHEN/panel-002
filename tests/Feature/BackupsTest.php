<?php

use App\Actions\Machines\MoveMachines;
use App\Http\Middleware\ThrottlePerRoute;
use App\Models\Activity;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use App\Support\Backups\BackupRunner;
use App\Support\Backups\S3Probe;
use App\Support\Health\WorkspaceHealth;
use App\Support\Monitors\HostResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as GatewayRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/** @return array{0: Workspace, 1: Machine, 2: string} */
function backupWorkspace(?object $storage = null): array
{
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake([
        '127.0.0.1:8090/*' => Http::response(['queued' => true], 202),
        '*' => $storage ?? Http::response('', 200),
    ]);
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        protected function addresses(string $host): array
        {
            return [str_contains($host, 'internal') ? '10.0.0.5' : '52.95.150.10'];
        }
    });

    $workspace = Workspace::factory()->create();
    $machine = onlineMachine($workspace, 'game-box', [
        ['key' => 'docker:mc', 'name' => 'serveros-mc-mc-1', 'kind' => 'game_server', 'ports' => [25565], 'details' => ['managed' => 'true']],
        ['key' => 'systemd:nginx.service', 'name' => 'nginx', 'kind' => 'web_server', 'ports' => [80], 'details' => []],
    ]);

    return [$workspace, $machine, $workspace->url()];
}

/**
 * @param  list<array<string, mixed>>  $services
 */
function onlineMachine(Workspace $workspace, string $name, array $services = []): Machine
{
    $machine = Machine::factory()->for($workspace)->create(['name' => $name, 'ip_address' => '203.0.113.'.random_int(2, 250)]);
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'inventory' => ['services' => $services],
    ])->save();

    return $machine;
}

function s3Destination(Workspace $workspace): BackupDestination
{
    $destination = new BackupDestination(['name' => 'R2', 'type' => 's3', 'settings' => [
        'endpoint' => 'acc.r2.cloudflarestorage.com', 'region' => 'auto', 'bucket' => 'worlds',
        'access_key' => 'AKIA1', 'secret_key' => 'shh-secret', 'path_style' => true, 'prefix' => 'serveros',
    ]]);
    $destination->workspace_id = $workspace->id;
    $destination->save();

    return $destination;
}

/** @return list<array<string, mixed>> */
function commandsSent(): array
{
    return collect(Http::recorded())
        ->map(fn (array $pair) => $pair[0])
        ->filter(fn (GatewayRequest $r) => str_ends_with($r->url(), '/commands'))
        ->map(fn (GatewayRequest $r) => json_decode($r->body(), true))
        ->values()
        ->all();
}

function ingestJob(Machine $machine, DaemonJob $job, array $payload): void
{
    test()->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', [
        'envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => ['job_id' => $job->id, ...$payload]]],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
}

/** Saves a destination number through the real route, then turns the schedule off as the page does. */
function machineWithDestinationKeepOff(Workspace $workspace, Machine $machine, BackupDestination $destination, string $base, int $keep = 5): void
{
    $machine->forceFill([
        'backup_destination_id' => $destination->id,
        'daemon_version' => 'v0.1.1-pre.66',
        'backup_schedule' => 'daily',
    ])->save();
    test()->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", [
        'destination_id' => $destination->id,
        'schedule' => 'daily',
        'destination_keep' => $keep,
        'expected_destination_key' => $destination->keepKey(),
        'expected_destination_keep' => null,
    ])->assertSessionHasNoErrors();
    test()->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", [
        'destination_id' => $destination->id,
        'schedule' => 'off',
        'expected_destination_key' => $destination->keepKey(),
    ])->assertSessionHasNoErrors();

    expect($machine->fresh()->only(['backup_destination_id', 'backup_schedule', 'backup_destination_keep', 'backup_destination_keep_for']))
        ->toBe(['backup_destination_id' => $destination->id, 'backup_schedule' => 'off', 'backup_destination_keep' => $keep, 'backup_destination_keep_for' => $destination->keepKey()]);
}

test('an S3 bucket is checked with a test upload, and its keys are kept encrypted', function () {
    [$workspace, , $base] = backupWorkspace();

    $this->actingAs($workspace->owner)->post($base.'/backup-destinations', [
        'type' => 's3', 'name' => 'Worlds', 'endpoint' => 'https://s3.eu-west-2.amazonaws.com/',
        'region' => 'eu-west-2', 'bucket' => 'my-worlds', 'access_key' => 'AKIA1', 'secret_key' => 'shh-secret',
        'path_style' => false, 'prefix' => '/serveros/',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $destination = BackupDestination::query()->sole();
    expect($destination->settings['endpoint'])->toBe('s3.eu-west-2.amazonaws.com')
        ->and($destination->settings['prefix'])->toBe('serveros')
        ->and($destination->status)->toBe('ready')
        ->and($destination->getRawOriginal('settings'))->not->toContain('shh-secret');

    Http::assertSent(fn (GatewayRequest $r) => $r->method() === 'PUT'
        && $r->url() === 'https://my-worlds.s3.eu-west-2.amazonaws.com/serveros/.serveros-check'
        && str_starts_with($r->header('Authorization')[0], 'AWS4-HMAC-SHA256 Credential=AKIA1/'));
});

test('an S3 endpoint that points into a private network is refused before anything is sent, except on self-hosted', function () {
    [$workspace, , $base] = backupWorkspace();
    $add = fn () => $this->actingAs($workspace->owner)->post($base.'/backup-destinations', [
        'type' => 's3', 'name' => 'LAN', 'endpoint' => 'minio.internal.example:9000', 'region' => 'us-east-1',
        'bucket' => 'worlds', 'access_key' => 'AKIA1', 'secret_key' => 'shh', 'path_style' => true,
    ]);

    $add()->assertSessionHasErrors(['probe' => "Couldn't reach minio.internal.example:9000, or it points into a private network."]);
    Http::assertNotSent(fn (GatewayRequest $r) => $r->method() === 'PUT');

    config()->set('serveros.edition', 'self-hosted');
    $add()->assertSessionHasNoErrors();
    Http::assertSent(fn (GatewayRequest $r) => $r->method() === 'PUT' && $r->url() === 'https://minio.internal.example:9000/worlds/.serveros-check');
    expect(BackupDestination::query()->count())->toBe(1);
});

test('the S3 check connects to the address it vetted and does not follow redirects', function () {
    [$workspace, , $base] = backupWorkspace(Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data/']));
    $options = null;
    Http::globalMiddleware(function (callable $handler) use (&$options) {
        return function ($request, array $o) use ($handler, &$options) {
            if ($request->getMethod() === 'PUT') {
                $options = $o;
            }

            return $handler($request, $o);
        };
    });

    $this->actingAs($workspace->owner)->post($base.'/backup-destinations', [
        'type' => 's3', 'name' => 'Worlds', 'endpoint' => 's3.eu-west-2.amazonaws.com', 'region' => 'eu-west-2',
        'bucket' => 'my-worlds', 'access_key' => 'AKIA1', 'secret_key' => 'shh',
    ])->assertSessionHasErrors(['probe' => 'The storage answered HTTP 302.']);

    expect($options['allow_redirects'] ?? null)->toBeFalse()
        ->and($options['curl'][CURLOPT_RESOLVE] ?? null)->toBe(['my-worlds.s3.eu-west-2.amazonaws.com:443:52.95.150.10']);
    expect(BackupDestination::query()->count())->toBe(0);
});

test('a bucket that turns the keys down is not added, and says why', function () {
    [$workspace, , $base] = backupWorkspace(Http::response('<Error><Code>SignatureDoesNotMatch</Code></Error>', 403));

    $this->actingAs($workspace->owner)->post($base.'/backup-destinations', [
        'type' => 's3', 'name' => 'Worlds', 'endpoint' => 's3.eu-west-2.amazonaws.com', 'region' => 'eu-west-2',
        'bucket' => 'my-worlds', 'access_key' => 'AKIA1', 'secret_key' => 'wrong',
    ])->assertSessionHasErrors(['probe' => 'Those keys were turned down. Check the access key and secret.'])
        ->assertSessionHasInput('bucket', 'my-worlds');

    expect(BackupDestination::query()->count())->toBe(0)
        ->and(session()->getOldInput())->not->toHaveKey('secret_key')->not->toHaveKey('access_key');
});

test('setting a receiver up again makes a new key pair, and is recorded', function () {
    [$workspace, , $base] = backupWorkspace();
    $receiver = onlineMachine($workspace, 'vault');
    $this->actingAs($workspace->owner)->post($base.'/backup-destinations', ['type' => 'machine', 'name' => 'Vault', 'machine_id' => $receiver->id])->assertSessionHasNoErrors();
    $destination = BackupDestination::query()->sole();
    $before = $destination->public_key;

    $this->actingAs($workspace->owner)->post($base."/backup-destinations/{$destination->id}/retry")->assertSessionHasNoErrors();

    expect($destination->fresh()->public_key)->not->toBe($before)
        ->and(DaemonJob::query()->where('kind', 'backup_receiver')->count())->toBe(2)
        ->and(Activity::query()->orderBy('id')->pluck('action')->all())->toBe(['backup_destination.add', 'backup_destination.retry']);
});

test('another machine is set up as a receiver and becomes ready with its host key', function () {
    [$workspace, , $base] = backupWorkspace();
    $receiver = onlineMachine($workspace, 'vault');

    $this->actingAs($workspace->owner)->post($base.'/backup-destinations', [
        'type' => 'machine', 'name' => 'Vault', 'machine_id' => $receiver->id,
    ])->assertSessionHasNoErrors();

    $destination = BackupDestination::query()->sole();
    expect($destination->status)->toBe('setting_up')
        ->and($destination->public_key)->toStartWith('ssh-ed25519 ')
        ->and($destination->private_key)->toContain('OPENSSH PRIVATE KEY');

    $job = DaemonJob::query()->where('kind', 'backup_receiver')->sole();
    expect($job->machine_id)->toBe($receiver->id)
        ->and($job->command['job']['public_key'])->toBe($destination->public_key);

    ingestJob($receiver, $job, ['state' => 'succeeded', 'result' => ['user' => 'serveros-backups', 'host_key' => 'ssh-ed25519 AAAAhost']]);

    expect($destination->fresh()->status)->toBe('ready')
        ->and($destination->fresh()->host_key)->toBe('ssh-ed25519 AAAAhost')
        ->and($destination->fresh()->forDaemon())->toMatchArray([
            'type' => 'sftp', 'host' => $receiver->ip_address, 'user' => 'serveros-backups', 'host_key' => 'ssh-ed25519 AAAAhost',
        ]);
});

test('a receiver is always told every key its destinations use, so a removed one stops working there', function () {
    [$workspace, , $base] = backupWorkspace();
    $receiver = onlineMachine($workspace, 'vault');
    foreach (['Vault', 'Vault 2'] as $name) {
        $this->actingAs($workspace->owner)->post($base.'/backup-destinations', ['type' => 'machine', 'name' => $name, 'machine_id' => $receiver->id])->assertSessionHasNoErrors();
    }
    [$first, $second] = BackupDestination::query()->orderBy('id')->get()->all();

    $sent = DaemonJob::query()->where('kind', 'backup_receiver')->orderBy('created_at')->orderBy('id')->get()->pluck('command.job')->all();
    expect($sent[1])->toMatchArray(['public_key' => $second->public_key, 'public_keys' => [$first->public_key, $second->public_key]]);

    $this->actingAs($workspace->owner)->delete($base."/backup-destinations/{$first->id}")->assertSessionHasNoErrors();

    $last = DaemonJob::query()->where('kind', 'backup_receiver')->orderByDesc('created_at')->orderByDesc('id')->first();
    expect($last->command['job'])->toMatchArray(['public_key' => '', 'public_keys' => [$second->public_key]]);

    $this->actingAs($workspace->owner)->delete($base."/backup-destinations/{$second->id}")->assertSessionHasNoErrors();
    expect(DaemonJob::query()->where('kind', 'backup_receiver')->orderByDesc('created_at')->orderByDesc('id')->first()->command['job']['public_keys'])->toBe([]);
});

test('a receiver that moves workspace takes its destination, and machines left behind lose it and its key', function () {
    [$workspace, , $base] = backupWorkspace();
    $receiver = onlineMachine($workspace, 'vault');
    $mover = onlineMachine($workspace, 'web');
    $stayer = onlineMachine($workspace, 'db');
    $this->actingAs($workspace->owner)->post($base.'/backup-destinations', ['type' => 'machine', 'name' => 'Vault', 'machine_id' => $receiver->id])->assertSessionHasNoErrors();
    $destination = BackupDestination::query()->sole();
    $oldKey = $destination->public_key;
    $mover->forceFill(['backup_destination_id' => $destination->id, 'backup_schedule' => 'daily'])->save();
    $stayer->forceFill(['backup_destination_id' => $destination->id, 'backup_schedule' => 'daily'])->save();
    $to = Workspace::factory()->create(['owner_id' => $workspace->owner_id]);

    $notes = app(MoveMachines::class)->move(collect([$receiver->fresh(), $mover->fresh()]), $to, $workspace->owner);

    expect($destination->fresh()->workspace_id)->toBe($to->id)
        ->and(BackupDestination::query()->count())->toBe(1)
        ->and($mover->fresh()->backup_destination_id)->toBe($destination->id)
        ->and($stayer->fresh()->backup_destination_id)->toBeNull()
        ->and($notes)->toContain("db: its backups went to vault, which moved, so they're off until you pick a destination.")
        ->and($destination->fresh()->public_key)->not->toBe($oldKey);
    $last = DaemonJob::query()->where('kind', 'backup_receiver')->orderByDesc('created_at')->orderByDesc('id')->first();
    expect($last->command['job']['public_keys'])->toBe([$destination->fresh()->public_key]);
});

test('a machine that moves away from a receiver leaves it with a new key', function () {
    [$workspace, , $base] = backupWorkspace();
    $receiver = onlineMachine($workspace, 'vault');
    $mover = onlineMachine($workspace, 'web');
    $this->actingAs($workspace->owner)->post($base.'/backup-destinations', ['type' => 'machine', 'name' => 'Vault', 'machine_id' => $receiver->id])->assertSessionHasNoErrors();
    $destination = BackupDestination::query()->sole();
    $oldKey = $destination->public_key;
    $mover->forceFill(['backup_destination_id' => $destination->id])->save();
    $to = Workspace::factory()->create(['owner_id' => $workspace->owner_id]);

    app(MoveMachines::class)->move(collect([$mover->fresh()]), $to, $workspace->owner);

    expect($destination->fresh()->workspace_id)->toBe($workspace->id)
        ->and($mover->fresh()->backup_destination_id)->toBeNull()
        ->and($destination->fresh()->public_key)->not->toBe($oldKey)
        ->and(DaemonJob::query()->where('kind', 'backup_receiver')->orderByDesc('created_at')->orderByDesc('id')->first()->command['job']['public_keys'])->toBe([$destination->fresh()->public_key]);
});

test('a machine picks a destination and schedule, but never itself', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);

    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => null, 'schedule' => 'daily'])
        ->assertSessionHasErrors('schedule');

    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $destination->id, 'schedule' => 'daily'])
        ->assertSessionHasNoErrors();
    expect($machine->fresh()->backup_destination_id)->toBe($destination->id)
        ->and($machine->fresh()->backup_schedule)->toBe('daily');

    $self = new BackupDestination(['name' => 'Itself', 'type' => 'machine', 'machine_id' => $machine->id]);
    $self->workspace_id = $workspace->id;
    $self->save();
    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $self->id, 'schedule' => 'daily'])
        ->assertSessionHasErrors('destination_id');

    $other = s3Destination(Workspace::factory()->create());
    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $other->id, 'schedule' => 'daily'])
        ->assertSessionHasErrors('destination_id');
});

test('backing up sends each managed service with the destination, and results land in history', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $machine->forceFill(['backup_destination_id' => s3Destination($workspace)->id])->save();

    $this->actingAs($workspace->owner)->postJson($base."/machines/{$machine->id}/backups/run")
        ->assertAccepted()
        ->assertJson(['started' => 1]);

    $sent = commandsSent();
    expect($sent)->toHaveCount(1)
        ->and($sent[0]['command']['job'])->toMatchArray([
            'type' => 'backup_to', 'service' => 'docker:mc', 'reason' => 'manual',
            'prefix' => "serveros/{$workspace->slug}/game-box-{$machine->uid}",
        ])
        ->and($sent[0]['command']['job']['destination'])->toMatchArray(['type' => 's3', 'bucket' => 'worlds', 'secret_key' => 'shh-secret']);

    $backup = Backup::query()->sole();
    $job = DaemonJob::query()->findOrFail($backup->daemon_job_id);
    ingestJob($machine, $job, ['state' => 'succeeded', 'result' => ['bytes' => 123456, 'location' => 's3://worlds/serveros/x/1']]);

    expect($backup->fresh())->state->toBe('succeeded')->bytes->toBe(123456)->location->toBe('s3://worlds/serveros/x/1')
        ->and($machine->fresh()->last_backup_at)->not->toBeNull();

    $this->actingAs($workspace->owner)->get($base.'/backups')
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/Backups')
            ->where('machines.0.services', 1)
            ->where('destinations.0.where', 's3://worlds/serveros')
            ->missing('destinations.0.settings.secretKey')
            ->where('history.0.state', 'succeeded')
            ->etc());
});

test('a container with nothing outside it is skipped, not failed', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $machine->forceFill(['backup_destination_id' => s3Destination($workspace)->id, 'last_backup_at' => null])->save();
    $this->actingAs($workspace->owner)->postJson($base."/machines/{$machine->id}/backups/run")->assertAccepted();

    $backup = Backup::query()->sole();
    ingestJob($machine, DaemonJob::query()->findOrFail($backup->daemon_job_id), [
        'state' => 'failed', 'error' => ['phase' => 'backup', 'message' => 'serveros-mc-mc-1 keeps no data outside its container'],
    ]);

    expect($backup->fresh()->state)->toBe('skipped')
        ->and($machine->fresh()->last_backup_at)->toBeNull();
});

test('a failed backup says why in the tool’s own words, not only its exit code', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $machine->forceFill(['backup_destination_id' => s3Destination($workspace)->id])->save();
    $this->actingAs($workspace->owner)->postJson($base."/machines/{$machine->id}/backups/run")->assertAccepted();

    $backup = Backup::query()->sole();
    ingestJob($machine, DaemonJob::query()->findOrFail($backup->daemon_job_id), [
        'state' => 'failed',
        'error' => ['phase' => 'dump', 'message' => 'pg_dumpall exited 1', 'output_tail' => [
            'pg_dumpall: warning: something minor',
            'pg_dumpall: error: connection to server on socket "/var/run/postgresql/.s.PGSQL.5432" failed: FATAL:  role "root" does not exist',
        ]],
    ]);

    expect($backup->fresh())->state->toBe('failed')
        ->error->toBe('pg_dumpall exited 1: pg_dumpall: error: connection to server on socket "/var/run/postgresql/.s.PGSQL.5432" failed: FATAL:  role "root" does not exist');
});

test('services the daemon says have nothing to copy aren’t backed up', function () {
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    $workspace = Workspace::factory()->create();
    $machine = onlineMachine($workspace, 'box', [
        ['key' => 'systemd:docker.service', 'name' => 'docker', 'kind' => 'other', 'details' => ['managed' => 'true', 'backup' => 'none']],
        ['key' => 'systemd:postgresql.service', 'name' => 'postgresql', 'kind' => 'database', 'details' => ['managed' => 'true', 'backup' => 'pg_dumpall']],
        ['key' => 'docker:old', 'name' => 'old', 'kind' => 'app', 'details' => ['managed' => 'true']],
    ]);

    expect(array_column($machine->backupableServices(), 'key'))->toBe(['systemd:postgresql.service', 'docker:old']);

    $only = onlineMachine($workspace, 'proxy-box', [
        ['key' => 'systemd:caddy.service', 'name' => 'caddy', 'kind' => 'proxy', 'details' => ['managed' => 'true', 'backup' => 'none']],
    ]);
    $only->forceFill(['backup_destination_id' => s3Destination($workspace)->id])->save();
    expect(app(BackupRunner::class)->unavailable($only))->toBe('Nothing ServerOS manages on it has data to back up. Deploy or adopt an app or database first.');
});

test('a service with no data the daemon can copy is skipped, not failed', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $machine->forceFill(['backup_destination_id' => s3Destination($workspace)->id])->save();
    $this->actingAs($workspace->owner)->postJson($base."/machines/{$machine->id}/backups/run")->assertAccepted();

    $backup = Backup::query()->sole();
    ingestJob($machine, DaemonJob::query()->findOrFail($backup->daemon_job_id), [
        'state' => 'failed', 'error' => ['phase' => 'backup', 'message' => 'ServerOS does not know how to snapshot docker'],
    ]);

    expect($backup->fresh())->state->toBe('skipped')->error->toBeNull()
        ->and(Activity::query()->where('action', 'backup.failed')->exists())->toBeFalse();
});

test('backing up needs a destination and something managed', function () {
    [$workspace, $machine, $base] = backupWorkspace();

    $this->actingAs($workspace->owner)->postJson($base."/machines/{$machine->id}/backups/run")
        ->assertConflict()->assertJson(['error' => 'Choose where its backups go first.']);

    $bare = onlineMachine($workspace, 'empty');
    $bare->forceFill(['backup_destination_id' => s3Destination($workspace)->id])->save();
    $this->actingAs($workspace->owner)->postJson($base."/machines/{$bare->id}/backups/run")
        ->assertConflict()->assertJson(['error' => 'Nothing on it is managed by ServerOS yet. Deploy or adopt a service first.']);

    $this->actingAs(User::factory()->create())->postJson($base."/machines/{$machine->id}/backups/run")->assertForbidden();
});

test('scheduled backups run when due and not again until the next one', function () {
    [$workspace, $machine] = backupWorkspace();
    $machine->forceFill(['backup_destination_id' => s3Destination($workspace)->id, 'backup_schedule' => 'daily'])->save();
    $off = onlineMachine($workspace, 'off', [['key' => 'docker:x', 'name' => 'x', 'kind' => 'app', 'ports' => [], 'details' => ['managed' => 'true']]]);

    $this->artisan('backups:run-due')->assertSuccessful();
    $this->artisan('backups:run-due')->assertSuccessful();

    expect(Backup::query()->where('machine_id', $machine->id)->where('trigger', 'scheduled')->count())->toBe(1)
        ->and(Backup::query()->where('machine_id', $off->id)->count())->toBe(0);

    $this->travel(24)->hours();
    $machine->forceFill(['last_seen_at' => now()])->save();
    $this->artisan('backups:run-due')->assertSuccessful();
    expect(Backup::query()->where('machine_id', $machine->id)->count())->toBe(2);
});

test('removing a destination turns off the schedules that used it', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    $machine->forceFill(['backup_destination_id' => $destination->id, 'backup_schedule' => 'daily'])->save();

    $this->actingAs($workspace->owner)->delete($base."/backup-destinations/{$destination->id}")->assertRedirect();

    expect($machine->fresh())->backup_destination_id->toBeNull()->backup_schedule->toBe('off');
});

test('S3 requests are signed the AWS way', function () {
    $headers = app(S3Probe::class)->sign(
        ['region' => 'us-east-1', 'access_key' => 'AKIAIOSFODNN7EXAMPLE', 'secret_key' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY'],
        'examplebucket.s3.amazonaws.com',
        '/test%24file.text',
        '',
        '20130524T000000Z',
    );

    expect($headers['x-amz-content-sha256'])->toBe('e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855')
        ->and($headers['Authorization'])->toStartWith('AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request, SignedHeaders=host;x-amz-content-sha256;x-amz-date, Signature=');
});

function finishedBackup(Machine $machine, string $snapshot, array $extra = []): Backup
{
    $backup = $machine->backups()->create(['service' => 'docker:mc', 'service_name' => 'serveros-mc-mc-1', 'trigger' => 'manual', 'state' => 'succeeded']);
    $backup->forceFill(['snapshot' => $snapshot, 'finished_at' => now(), ...$extra])->save();

    return $backup;
}

/** A backup run from the panel that the daemon finished, as it ran it (with the number to keep, when it can take one). */
function backedUp(Workspace $workspace, Machine $machine, string $base, string $snapshot, string $state = 'succeeded'): Backup
{
    test()->actingAs($workspace->owner)->postJson($base."/machines/{$machine->id}/backups/run")->assertAccepted();
    $backup = Backup::query()->where('machine_id', $machine->id)->where('state', 'queued')->latest('id')->firstOrFail();
    ingestJob($machine, DaemonJob::query()->findOrFail($backup->daemon_job_id), $state === 'succeeded'
        ? ['state' => 'succeeded', 'result' => ['snapshot' => $snapshot]]
        : ['state' => 'failed', 'error' => ['phase' => 'upload', 'message' => 'upload failed']]);

    return $backup->fresh();
}

test('a backup keeps the snapshot the daemon took, so it can be restored', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $machine->forceFill(['backup_destination_id' => s3Destination($workspace)->id])->save();
    $this->actingAs($workspace->owner)->postJson($base."/machines/{$machine->id}/backups/run")->assertAccepted();

    $backup = Backup::query()->sole();
    ingestJob($machine, DaemonJob::query()->findOrFail($backup->daemon_job_id), ['state' => 'succeeded', 'result' => ['snapshot' => '1760000000-manual', 'bytes' => 10, 'location' => 's3://worlds/x']]);

    expect($backup->fresh()->snapshot)->toBe('1760000000-manual');
    $this->actingAs($workspace->owner)->get($base.'/backups')
        ->assertInertia(fn (Assert $page) => $page->where('history.0.cannotRestore', null)->where('history.0.restore', null)->etc());
});

test('restoring needs the service name typed, then sends the snapshot to the machine', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $backup = finishedBackup($machine, '1760000000-manual');

    $this->actingAs($workspace->owner)->postJson($base."/backups/{$backup->id}/restore", ['confirm' => 'nope'])
        ->assertUnprocessable()->assertJsonPath('errors.confirm.0', 'Type the service’s name to confirm.');
    expect(commandsSent())->toBe([]);

    $this->actingAs($workspace->owner)->postJson($base."/backups/{$backup->id}/restore", ['confirm' => 'serveros-mc-mc-1'])
        ->assertAccepted();

    expect(commandsSent()[0]['command']['job'])->toBe(['type' => 'restore', 'service' => 'docker:mc', 'snapshot' => '1760000000-manual'])
        ->and($backup->fresh()->restore_state)->toBe('queued')
        ->and(Activity::query()->where('action', 'backup.restore')->sole()->subject)->toBe('serveros-mc-mc-1');

    $this->actingAs($workspace->owner)->postJson($base."/backups/{$backup->id}/restore", ['confirm' => 'serveros-mc-mc-1'])
        ->assertStatus(409)->assertJsonPath('error', 'serveros-mc-mc-1 is being restored now. Wait for it to finish.');
});

test('a container recreated since its backup is restored under its new key', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $backup = finishedBackup($machine, 'snap');
    $backup->forceFill(['service' => 'docker:gone'])->save();

    $this->actingAs($workspace->owner)->postJson($base."/backups/{$backup->id}/restore", ['confirm' => 'serveros-mc-mc-1'])->assertAccepted();

    expect(commandsSent()[0]['command']['job'])->toMatchArray(['service' => 'docker:mc', 'snapshot' => 'snap']);
});

test('a finished restore adds the snapshot taken before it, which undoes it', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $backup = finishedBackup($machine, '1760000000-manual');
    $this->actingAs($workspace->owner)->postJson($base."/backups/{$backup->id}/restore", ['confirm' => 'serveros-mc-mc-1'])->assertAccepted();
    $job = DaemonJob::query()->findOrFail($backup->fresh()->restore_job_id);

    ingestJob($machine, $job, ['state' => 'running']);
    ingestJob($machine, $job, ['state' => 'succeeded', 'result' => ['restored' => '1760000000-manual', 'pre_restore_snapshot' => '1760009999-prerestore']]);
    ingestJob($machine, $job, ['state' => 'succeeded', 'result' => ['restored' => '1760000000-manual', 'pre_restore_snapshot' => '1760009999-prerestore']]);

    $undo = Backup::query()->where('trigger', 'pre-restore')->sole();
    expect($backup->fresh())->restore_state->toBe('succeeded')->restored_at->not->toBeNull()
        ->and($undo)->snapshot->toBe('1760009999-prerestore')->state->toBe('succeeded')->service->toBe('docker:mc');

    $this->actingAs($workspace->owner)->postJson($base."/backups/{$undo->id}/restore", ['confirm' => 'serveros-mc-mc-1'])->assertAccepted();
    expect(commandsSent()[1]['command']['job']['snapshot'])->toBe('1760009999-prerestore');
});

test('only the backups still kept on the machine can be restored', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $old = finishedBackup($machine, 'old');
    foreach (range(1, 7) as $i) {
        finishedBackup($machine, "new-{$i}");
    }

    $this->actingAs($workspace->owner)->postJson($base."/backups/{$old->id}/restore", ['confirm' => 'serveros-mc-mc-1'])
        ->assertStatus(409)->assertJsonPath('error', fn (string $e) => str_contains($e, 'no longer kept on game-box'));

    $failed = $machine->backups()->create(['service' => 'docker:mc', 'service_name' => 'serveros-mc-mc-1', 'trigger' => 'manual', 'state' => 'failed']);
    $this->actingAs($workspace->owner)->postJson($base."/backups/{$failed->id}/restore", ['confirm' => 'serveros-mc-mc-1'])->assertStatus(409);
});

test('two machines with the same name send their backups to different folders', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $twin = onlineMachine($workspace, 'game-box', $machine->inventory['services']);
    $long = onlineMachine($workspace, str_repeat('é', 255), $machine->inventory['services']);
    $destination = s3Destination($workspace);

    foreach ([$machine, $twin, $long] as $each) {
        $each->forceFill(['backup_destination_id' => $destination->id])->save();
        $this->actingAs($workspace->owner)->postJson($base."/machines/{$each->id}/backups/run")->assertAccepted();
    }

    $prefixes = array_map(fn (array $sent) => $sent['command']['job']['prefix'], commandsSent());
    expect($prefixes)->toBe([
        "serveros/{$workspace->slug}/game-box-{$machine->uid}",
        "serveros/{$workspace->slug}/game-box-{$twin->uid}",
        "serveros/{$workspace->slug}/".str_repeat('é', 100)."-{$long->uid}",
    ]);
});

test('backups in the folder from before it had the machine’s id are still listed and restored, and removing the destination leaves them there', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    $machine->forceFill(['backup_destination_id' => $destination->id])->save();
    $before = "s3://worlds/serveros/{$workspace->slug}/game-box/serveros-mc-mc-1/1760000000-manual";
    $old = finishedBackup($machine, '1760000000-manual');
    $old->forceFill(['backup_destination_id' => $destination->id, 'location' => $before])->save();

    $this->actingAs($workspace->owner)->postJson($base."/machines/{$machine->id}/backups/run")->assertAccepted();
    $new = Backup::query()->latest('id')->first();
    $after = 's3://worlds/'.commandsSent()[0]['command']['job']['prefix'].'/serveros-mc-mc-1/1760000100-manual';
    ingestJob($machine, DaemonJob::query()->findOrFail($new->daemon_job_id), ['state' => 'succeeded', 'result' => ['snapshot' => '1760000100-manual', 'bytes' => 10, 'location' => $after]]);

    $this->actingAs($workspace->owner)->get($base.'/backups/history')
        ->assertInertia(fn (Assert $page) => $page->has('history', 2)
            ->where('history.0.location', $after)->where('history.0.cannotRestore', null)
            ->where('history.1.location', $before)->where('history.1.cannotRestore', null)
            ->etc());

    foreach ([$old, $new] as $backup) {
        $this->actingAs($workspace->owner)->postJson($base."/backups/{$backup->id}/restore", ['confirm' => 'serveros-mc-mc-1'])->assertAccepted();
        $restore = DaemonJob::query()->findOrFail($backup->fresh()->restore_job_id);
        expect($restore->command['job'])->toMatchArray(['type' => 'restore', 'snapshot' => $backup->fresh()->snapshot]);
        ingestJob($machine, $restore, ['state' => 'succeeded', 'result' => []]);
    }

    $sent = count(commandsSent());
    $this->actingAs($workspace->owner)->delete($base."/backup-destinations/{$destination->id}")->assertSessionHasNoErrors();
    expect(BackupDestination::query()->count())->toBe(0)
        ->and($old->fresh()->location)->toBe($before)
        ->and($new->fresh()->location)->toBe($after)
        ->and(commandsSent())->toHaveCount($sent);
    Http::assertNotSent(fn (GatewayRequest $r) => $r->method() === 'DELETE');
});

test('a number to keep at the destination is only sent once chosen, for a bucket, to a daemon that knows it', function (?int $keep, string $version, string $type, ?int $sent) {
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    if ($type === 'machine') {
        $vault = onlineMachine($workspace, 'vault');
        $destination->forceFill(['type' => 'machine', 'machine_id' => $vault->id, 'settings' => null, 'private_key' => 'key', 'host_key' => 'host'])->save();
    }
    $machine->forceFill(['backup_destination_id' => $destination->id, 'daemon_version' => $version, 'backup_destination_keep' => $keep, 'backup_destination_keep_for' => $keep === null ? null : $destination->keepKey()])->save();

    $this->actingAs($workspace->owner)->postJson($base."/machines/{$machine->id}/backups/run")->assertAccepted();

    $job = commandsSent()[0]['command']['job'];
    expect($job['destination_keep'] ?? null)->toBe($sent)
        ->and(array_key_exists('destination_keep', $job))->toBe($sent !== null)
        ->and($job['prefix'])->toEndWith("/game-box-{$machine->uid}");
})->with([
    'nobody chose one' => [null, 'v0.1.1-pre.66', 's3', null],
    'the release before' => [5, 'v0.1.1-pre.65', 's3', null],
    'that release' => [5, 'v0.1.1-pre.66', 's3', 5],
    'another machine as the destination' => [5, 'v0.1.1-pre.66', 'machine', null],
    'never fewer than two' => [1, 'v0.1.1-pre.66', 's3', 2],
]);

test('a number for the destination is refused where it can’t be kept, and never follows the machine to another destination', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    [$first, $second] = [s3Destination($workspace), s3Destination($workspace)];
    $machine->forceFill(['backup_destination_id' => $first->id, 'backup_schedule' => 'daily', 'daemon_version' => 'v0.1.1-pre.65'])->save();
    $save = fn (BackupDestination $to, array $change = []) => $this->actingAs($workspace->owner)
        ->put($base."/machines/{$machine->id}/backups", ['destination_id' => $to->id, 'schedule' => 'daily', 'expected_destination_key' => $machine->fresh()->backupDestination?->keepKey(), ...$change]);
    $kept = fn () => $machine->fresh()->backup_destination_keep;

    $save($first, ['destination_keep' => 5])->assertSessionHasErrors(['destination_keep' => 'game-box’s daemon can’t remove backups at the destination yet, so all of them stay. Update its daemon to choose a number.']);
    expect($kept())->toBeNull();

    $machine->forceFill(['daemon_version' => 'v0.1.1-pre.66'])->save();
    foreach ([0, 1, 91] as $wrong) {
        $save($first, ['destination_keep' => $wrong])->assertSessionHasErrors('destination_keep');
    }
    $save($first, ['destination_keep' => 5])->assertSessionHasNoErrors();
    expect($kept())->toBe(5)
        ->and($machine->fresh()->backup_destination_keep_for)->toBe($first->keepKey())
        ->and(ActivityLine::describe(Activity::query()->where('action', 'backups.schedule')->latest('id')->first(), false)['after'])->toBe('to daily to R2, keeping the last 5 at the destination');
    $save($first)->assertSessionHasNoErrors();
    expect($kept())->toBe(5);

    $save($second)->assertSessionHasNoErrors();
    expect($kept())->toBeNull()
        ->and($machine->fresh()->backup_destination_keep_for)->toBeNull();

    $save($first, ['destination_keep' => 3])->assertSessionHasNoErrors();
    expect($kept())->toBe(3)
        ->and($machine->fresh()->backup_destination_keep_for)->toBe($first->keepKey());
    $save($first, ['destination_keep' => null])->assertSessionHasNoErrors();
    expect($kept())->toBeNull()
        ->and($machine->fresh()->backup_destination_keep_for)->toBeNull();

    $second->forceFill(['type' => 'machine', 'machine_id' => onlineMachine($workspace, 'vault')->id])->save();
    $save($second, ['destination_keep' => 5])->assertSessionHasErrors(['destination_keep' => 'Only an S3 bucket can keep a set number of backups. Everywhere else keeps them all.']);
});

test('editing a destination to another bucket or folder goes back to keeping all there, and new keys or a new name don’t', function (array $change, ?int $kept) {
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    $machine->forceFill(['backup_destination_id' => $destination->id, 'backup_destination_keep' => 5, 'backup_destination_keep_for' => $destination->keepKey()])->save();

    $this->actingAs($workspace->owner)->put($base."/backup-destinations/{$destination->id}", [
        'name' => 'R2', ...$destination->settings, 'secret_key' => '', ...$change,
    ])->assertSessionHasNoErrors();

    expect($destination->fresh()->settings)->toMatchArray(array_diff_key($change, ['name' => true]))
        ->and($machine->fresh()->backup_destination_keep)->toBe($kept)
        ->and($machine->fresh()->backup_destination_keep_for)->toBe($kept === null ? null : $destination->fresh()->keepKey());
})->with([
    'another bucket' => [['bucket' => 'other-worlds'], null],
    'another folder' => [['prefix' => 'elsewhere'], null],
    'another provider' => [['endpoint' => 's3.eu-west-2.amazonaws.com'], null],
    'new keys' => [['access_key' => 'AKIA2', 'secret_key' => 'new-secret'], 5],
    'a new name' => [['name' => 'Off-site'], 5],
]);

test('a stale machine with an edited destination keeps all at the new bucket', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    $machine->forceFill([
        'backup_destination_id' => $destination->id,
        'daemon_version' => 'v0.1.1-pre.66',
        'backup_destination_keep' => 5,
        'backup_destination_keep_for' => $destination->keepKey(),
    ])->save();
    $stale = Machine::query()->findOrFail($machine->id);

    $this->actingAs($workspace->owner)->put($base."/backup-destinations/{$destination->id}", [
        'name' => 'R2', ...$destination->settings, 'secret_key' => '', 'bucket' => 'other-worlds',
    ])->assertSessionHasNoErrors();
    expect($machine->fresh()->backup_destination_keep)->toBeNull()
        ->and($machine->fresh()->backup_destination_keep_for)->toBeNull();

    app(BackupRunner::class)->run($stale, $workspace->owner, 'manual');

    $job = commandsSent()[0]['command']['job'];
    expect($job['destination']['bucket'])->toBe('other-worlds')
        ->and(array_key_exists('destination_keep', $job))->toBeFalse();
});

test('a stale destination object keeps its number with its own bucket and folder', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    $machine->forceFill([
        'backup_destination_id' => $destination->id,
        'daemon_version' => 'v0.1.1-pre.66',
        'backup_destination_keep' => 5,
        'backup_destination_keep_for' => $destination->keepKey(),
    ])->save();
    $stale = Machine::query()->with('backupDestination')->findOrFail($machine->id);

    $this->actingAs($workspace->owner)->put($base."/backup-destinations/{$destination->id}", [
        'name' => 'R2', ...$destination->settings, 'secret_key' => '', 'bucket' => 'other-worlds',
    ])->assertSessionHasNoErrors();
    expect($destination->fresh()->settings['bucket'])->toBe('other-worlds')
        ->and($machine->fresh()->backup_destination_keep_for)->toBeNull();

    app(BackupRunner::class)->run($stale, $workspace->owner, 'manual');

    $job = commandsSent()[0]['command']['job'];
    expect($job['destination']['bucket'])->toBe('worlds')
        ->and($job['prefix'])->toBe("serveros/{$workspace->slug}/game-box-{$machine->uid}")
        ->and($job['destination_keep'] ?? null)->toBe(5);
});

test('a stale page cannot save a number or schedule for a destination the machine no longer uses', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $first = s3Destination($workspace);
    $second = s3Destination($workspace);
    $machine->forceFill([
        'backup_destination_id' => $first->id,
        'backup_schedule' => 'daily',
        'backup_destination_keep' => 5,
        'backup_destination_keep_for' => $first->keepKey(),
    ])->save();

    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", [
        'destination_id' => $second->id, 'schedule' => 'off', 'expected_destination_key' => $first->keepKey(),
    ])->assertSessionHasNoErrors();

    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", [
        'destination_id' => $first->id,
        'schedule' => 'daily',
        'destination_keep' => 3,
        'expected_destination_keep' => 5,
        'expected_destination_key' => $first->keepKey(),
    ])->assertSessionHasErrors('destination_id');
    expect($machine->fresh()->only(['backup_destination_id', 'backup_schedule', 'backup_destination_keep', 'backup_destination_keep_for']))
        ->toBe(['backup_destination_id' => $second->id, 'backup_schedule' => 'off', 'backup_destination_keep' => null, 'backup_destination_keep_for' => null]);
});

test('a stale page cannot save a number after its bucket or folder changed under the same destination', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    $machine->forceFill([
        'backup_destination_id' => $destination->id,
        'daemon_version' => 'v0.1.1-pre.66',
        'backup_destination_keep' => 5,
        'backup_destination_keep_for' => $destination->keepKey(),
    ])->save();
    $staleKey = $destination->keepKey();

    $this->actingAs($workspace->owner)->put($base."/backup-destinations/{$destination->id}", [
        'name' => 'R2', ...$destination->settings, 'secret_key' => '', 'bucket' => 'other-worlds',
    ])->assertSessionHasNoErrors();

    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", [
        'destination_keep' => 3, 'expected_destination_key' => $staleKey,
    ])->assertSessionHasErrors('destination_id');
    expect($machine->fresh()->backup_destination_keep)->toBeNull()
        ->and($machine->fresh()->backup_destination_keep_for)->toBeNull();
});

test('a stale page cannot save a destination number that changed under it', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    $key = $destination->keepKey();
    $set = function (?int $keep) use ($machine, $destination): void {
        $machine->forceFill([
            'backup_destination_id' => $destination->id,
            'backup_schedule' => 'daily',
            'daemon_version' => 'v0.1.1-pre.66',
            'backup_destination_keep' => $keep,
            'backup_destination_keep_for' => $keep === null ? null : $destination->keepKey(),
        ])->save();
    };
    $save = fn (array $change) => $this->actingAs($workspace->owner)
        ->put($base."/machines/{$machine->id}/backups", [
            'destination_keep' => $change['destination_keep'],
            'expected_destination_key' => $key,
            ...array_diff_key($change, ['destination_keep' => true]),
        ]);
    $message = 'The number of backups kept at the destination changed. Refresh and choose again.';
    $state = fn () => $machine->fresh()->only(['backup_destination_id', 'backup_schedule', 'backup_destination_keep', 'backup_destination_keep_for']);
    $logged = fn () => Activity::query()->where('action', 'backups.schedule')->count();

    // The page shows 7 and another tab sets all: choosing 14 is refused and changes nothing.
    $set(null);
    $save(['destination_keep' => 14, 'expected_destination_keep' => 7])
        ->assertSessionHasErrors(['destination_keep' => $message]);
    expect($state())->toBe([
        'backup_destination_id' => $destination->id,
        'backup_schedule' => 'daily',
        'backup_destination_keep' => null,
        'backup_destination_keep_for' => null,
    ])->and($logged())->toBe(0);

    // A stale confirmation dialog: the page showed 14 and another tab sets all, then 7 is confirmed.
    $save(['destination_keep' => 7, 'expected_destination_keep' => 14])
        ->assertSessionHasErrors(['destination_keep' => $message]);
    expect($machine->fresh()->backup_destination_keep)->toBeNull()
        ->and($logged())->toBe(0);

    // The reverse: the page shows all and another tab sets 7.
    $set(7);
    $save(['destination_keep' => 14, 'expected_destination_keep' => null])
        ->assertSessionHasErrors(['destination_keep' => $message]);
    expect($state())->toBe([
        'backup_destination_id' => $destination->id,
        'backup_schedule' => 'daily',
        'backup_destination_keep' => 7,
        'backup_destination_keep_for' => $key,
    ])->and($logged())->toBe(0);

    // The number the page showed is the number in force: it saves.
    $save(['destination_keep' => 14, 'expected_destination_keep' => 7])
        ->assertSessionHasNoErrors();
    expect($machine->fresh()->backup_destination_keep)->toBe(14)
        ->and($machine->fresh()->backup_destination_keep_for)->toBe($key)
        ->and($logged())->toBe(1);

    // Keeping all matches when the page and the destination both say all.
    $set(null);
    $save(['destination_keep' => 3, 'expected_destination_keep' => null])
        ->assertSessionHasNoErrors();
    expect($machine->fresh()->backup_destination_keep)->toBe(3)
        ->and($logged())->toBe(2);

    // Requests without the new field work as before.
    $set(null);
    $save(['destination_keep' => 14])->assertSessionHasNoErrors();
    expect($machine->fresh()->backup_destination_keep)->toBe(14)
        ->and($logged())->toBe(3);
});

test('a machine moving to another workspace goes back to all at the destination', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    $machine->forceFill([
        'backup_destination_id' => $destination->id,
        'backup_schedule' => 'daily',
        'daemon_version' => 'v0.1.1-pre.66',
        'backup_destination_keep' => 5,
        'backup_destination_keep_for' => $destination->keepKey(),
    ])->save();
    $to = Workspace::factory()->create(['owner_id' => $workspace->owner_id]);

    app(MoveMachines::class)->move(collect([$machine->fresh()]), $to, $workspace->owner);

    $moved = $machine->fresh();
    expect($moved->workspace_id)->toBe($to->id)
        ->and($moved->backup_destination_id)->toBe($destination->id)
        ->and($moved->backup_destination_keep)->toBeNull()
        ->and($moved->backup_destination_keep_for)->toBeNull();

    app(BackupRunner::class)->run($moved, $workspace->owner, 'manual');
    $job = commandsSent()[0]['command']['job'];
    expect($job['prefix'])->toBe("serveros/{$to->slug}/game-box-{$moved->uid}")
        ->and(array_key_exists('destination_keep', $job))->toBeFalse();
});

test('a machine moved away from a shared destination starts with all at its copy', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $stayer = onlineMachine($workspace, 'stayer', $machine->inventory['services']);
    $destination = s3Destination($workspace);
    // Keep the fresh workspace out of the shared destination's original path check.
    $fromSlug = $workspace->slug;
    foreach ([$machine, $stayer] as $each) {
        $each->forceFill([
            'backup_destination_id' => $destination->id,
            'backup_schedule' => 'daily',
            'daemon_version' => 'v0.1.1-pre.66',
            'backup_destination_keep' => 5,
            'backup_destination_keep_for' => $destination->keepKey(),
        ])->save();
    }
    $to = Workspace::factory()->create(['owner_id' => $workspace->owner_id, 'slug' => 'moved-space']);

    app(MoveMachines::class)->move(collect([$machine->fresh()]), $to, $workspace->owner);

    $moved = $machine->fresh();
    expect($fromSlug)->not->toBe($to->slug)
        ->and($moved->backup_destination_id)->not->toBe($destination->id)
        ->and(BackupRunner::destinationKeeps($moved))->toBeNull()
        ->and($stayer->fresh()->backup_destination_keep)->toBe(5);

    app(BackupRunner::class)->run($moved, $workspace->owner, 'manual');
    $job = commandsSent()[0]['command']['job'];
    expect($job['destination']['bucket'])->toBe('worlds')
        ->and($job['prefix'])->toBe("serveros/moved-space/game-box-{$moved->uid}")
        ->and(array_key_exists('destination_keep', $job))->toBeFalse();
});

test('choosing the same destination number again after its fingerprint stopped matching records the change', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    $machine->forceFill([
        'backup_destination_id' => $destination->id,
        'backup_schedule' => 'daily',
        'daemon_version' => 'v0.1.1-pre.66',
        'backup_destination_keep' => 5,
        'backup_destination_keep_for' => 'old-fingerprint',
    ])->save();

    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", [
        'destination_keep' => 5,
        'expected_destination_key' => $destination->keepKey(),
    ])->assertSessionHasNoErrors();

    $activity = Activity::query()->where('action', 'backups.schedule')->where('subject', $machine->name)->sole();
    expect($machine->fresh()->backup_destination_keep_for)->toBe($destination->keepKey())
        ->and($activity->meta)->toMatchArray(['destinationKeep' => 5])
        ->and(ActivityLine::describe($activity, false)['after'])->toBe('to daily to R2, keeping the last 5 at the destination');

    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", [
        'destination_keep' => 5,
        'expected_destination_key' => $destination->keepKey(),
    ])->assertSessionHasNoErrors();
    expect(Activity::query()->where('action', 'backups.schedule')->where('subject', $machine->name)->count())->toBe(1);
});

test('only the backups a machine removed from its own folder are marked removed, and they can still be restored from the machine', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $twin = onlineMachine($workspace, 'game-box', $machine->inventory['services']);
    $destination = s3Destination($workspace);
    $machine->forceFill(['backup_destination_id' => $destination->id, 'daemon_version' => 'v0.1.1-pre.66', 'backup_destination_keep' => 2, 'backup_destination_keep_for' => $destination->keepKey()])->save();
    $root = "s3://worlds/serveros/{$workspace->slug}/game-box";
    $at = fn (Machine $of, string $folder, string $id) => finishedBackup($of, $id, ['backup_destination_id' => $destination->id, 'bytes' => 100, 'location' => "{$folder}/serveros-mc-mc-1/{$id}"]);
    $before = $at($machine, $root, '100-manual');
    $other = $at($twin, "{$root}-{$twin->uid}", '100-manual');
    $gone = $at($machine, "{$root}-{$machine->uid}", '100-manual');
    $stays = $at($machine, "{$root}-{$machine->uid}", '200-manual');

    $this->actingAs($workspace->owner)->postJson($base."/machines/{$machine->id}/backups/run")->assertAccepted();
    $sent = Backup::query()->latest('id')->first();
    ingestJob($machine, DaemonJob::query()->findOrFail($sent->daemon_job_id), ['state' => 'succeeded', 'result' => [
        'snapshot' => '300-manual', 'bytes' => 100, 'location' => "{$root}-{$machine->uid}/serveros-mc-mc-1/300-manual",
        'removed_at_destination' => ['100-manual'], 'destination_prune_failed' => 'the storage answered 403',
    ]]);

    expect($gone->fresh()->removed_from_destination_at)->not->toBeNull();
    foreach ([$before, $other, $stays, $sent] as $backup) {
        expect($backup->fresh()->removed_from_destination_at)->toBeNull();
    }
    expect($sent->fresh())->state->toBe('succeeded')->prune_error->toBe('the storage answered 403')
        ->and(app(BackupRunner::class)->cannotRestore($gone->fresh()))->toBeNull();

    $this->actingAs($workspace->owner)->get($base.'/backups')->assertInertia(fn (Assert $page) => $page
        ->where('destinations.0.stored', 400)->where('machines.0.canKeepAtDestination', true)->etc());
    $this->actingAs($workspace->owner)->get($base.'/backups/history')->assertInertia(fn (Assert $page) => $page
        ->where('history.0.pruneError', 'the storage answered 403')->where('history.2.removedFromDestination', true)->etc());
});

test('while no daemon release can keep another number, the page doesn’t offer one and a request says it can’t be chosen yet', function () {
    // Set empty: no release named.
    config()->set('daemon.backup_keep_since', null);
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    $machine->forceFill(['backup_destination_id' => $destination->id, 'daemon_version' => '0.1.1-pre.53'])->save();

    expect($machine->fresh()->backup_keep)->toBe(7);
    $this->actingAs($workspace->owner)->get($base.'/backups')
        ->assertInertia(fn (Assert $page) => $page->where('keepReleased', false)->where('machines.0.keep', 7)->where('machines.0.canChooseKeep', false)->etc());

    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $destination->id, 'schedule' => 'daily', 'keep' => 14])
        ->assertSessionHasErrors(['keep' => 'game-box keeps the last 7 backups of each service. The number can’t be chosen yet.']);
    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $destination->id, 'schedule' => 'daily', 'keep' => 7])
        ->assertSessionHasNoErrors();
    expect($machine->fresh()->backup_keep)->toBe(7);

    $this->actingAs($workspace->owner)->postJson($base."/machines/{$machine->id}/backups/run")->assertAccepted();
    expect(commandsSent()[0]['command']['job'])->not->toHaveKey('keep');

    // A number saved while the daemon could take it isn't the one in force now.
    $machine->forceFill(['backup_keep' => 14])->save();
    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $destination->id, 'schedule' => 'daily', 'keep' => 7])
        ->assertSessionHasNoErrors();
    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $destination->id, 'schedule' => 'daily', 'keep' => 14])
        ->assertSessionHasErrors('keep');
    expect($machine->fresh()->backup_keep)->toBe(14);
});

test('once a daemon release can, a machine on an older daemon is told to update it', function () {
    config()->set('daemon.backup_keep_since', '0.1.1-pre.60');
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    $machine->forceFill(['backup_destination_id' => $destination->id, 'daemon_version' => '0.1.1-pre.55'])->save();

    $this->actingAs($workspace->owner)->get($base.'/backups')
        ->assertInertia(fn (Assert $page) => $page->where('keepReleased', true)->where('machines.0.keep', 7)->where('machines.0.canChooseKeep', false)->etc());
    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $destination->id, 'schedule' => 'daily', 'keep' => 14])
        ->assertSessionHasErrors(['keep' => 'game-box keeps the last 7 backups of each service. Update its daemon to choose a different number.']);
    expect($machine->fresh()->backup_keep)->toBe(7);
});

test('unless told otherwise, the panel takes v0.1.1-pre.59 as the first daemon release that keeps another number', function (string $version, bool $canChoose) {
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    $machine->forceFill(['backup_destination_id' => $destination->id, 'daemon_version' => $version])->save();

    $this->actingAs($workspace->owner)->get($base.'/backups')
        ->assertInertia(fn (Assert $page) => $page->where('keepReleased', true)->where('machines.0.canChooseKeep', $canChoose)->etc());
    $response = $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $destination->id, 'schedule' => 'daily', 'keep' => 2]);
    $canChoose ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors(['keep' => 'game-box keeps the last 7 backups of each service. Update its daemon to choose a different number.']);
    expect($machine->fresh()->backup_keep)->toBe($canChoose ? 2 : 7);
})->with([
    'the release before' => ['v0.1.1-pre.58', false],
    'that release' => ['v0.1.1-pre.59', true],
]);

test('the oldest backup a machine keeps can’t be restored on a daemon whose pre-restore snapshot would remove it', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $kept = array_map(fn (int $i) => finishedBackup($machine, "snap-{$i}"), range(1, 7));

    $this->actingAs($workspace->owner)->get($base.'/backups/history')
        ->assertInertia(fn (Assert $page) => $page
            ->where('history.5.cannotRestore', null)
            ->where('history.6.cannotRestore', fn (string $why) => str_contains($why, 'oldest backup game-box keeps'))
            ->etc());

    $this->actingAs($workspace->owner)->postJson($base."/backups/{$kept[0]->id}/restore", ['confirm' => 'serveros-mc-mc-1'])
        ->assertStatus(409)->assertJsonPath('error', 'It’s the oldest backup game-box keeps of this service, and the snapshot taken just before a restore would remove it first. Restore a newer one.');
    expect(commandsSent())->toBe([]);

    $this->actingAs($workspace->owner)->postJson($base."/backups/{$kept[1]->id}/restore", ['confirm' => 'serveros-mc-mc-1'])->assertAccepted();
    expect(commandsSent()[0]['command']['job'])->toMatchArray(['type' => 'restore', 'snapshot' => 'snap-2'])
        ->and(commandsSent()[0]['command']['job'])->not->toHaveKey('keep');

});

test('keeping more never offers backups the machine already removed, even after a second raise', function () {
    config()->set('daemon.backup_keep_since', '0.1.1-pre.60');
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    $machine->forceFill(['backup_destination_id' => $destination->id, 'daemon_version' => '0.1.1-pre.60'])->save();
    $ids = array_map(fn (int $i) => finishedBackup($machine, "snap-{$i}")->id, range(1, 10));
    $kept = fn () => BackupRunner::keptOnMachine($machine->fresh(), 'docker:mc');
    $keep = fn (int $n) => $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $destination->id, 'schedule' => 'daily', 'keep' => $n])->assertSessionHasNoErrors();
    expect($kept())->toBe(array_reverse(array_slice($ids, 3)));

    // 7 were kept; going to 10, then 14, removes nothing more but brings
    // back none of the 3 already removed.
    $keep(10);
    $keep(14);
    expect($machine->fresh()->backup_kept_from)->toBe(['docker:mc' => $ids[3]])
        ->and($kept())->toBe(array_reverse(array_slice($ids, 3)));
    $this->actingAs($workspace->owner)->postJson($base."/backups/{$ids[2]}/restore", ['confirm' => 'serveros-mc-mc-1'])
        ->assertStatus(409)->assertJsonPath('error', fn (string $e) => str_contains($e, 'no longer kept on game-box'));

    // New backups fill the higher number, up to 14.
    $new = [...array_map(fn (int $i) => finishedBackup($machine, "new-{$i}")->id, range(1, 8)), backedUp($workspace, $machine, $base, 'new-9')->id];
    expect($kept())->toBe(array_reverse([...array_slice($ids, 5), ...$new]));

    // Lowering then raising again before a backup prunes is safe too: it
    // counts what the lower number left.
    $keep(3);
    $keep(14);
    expect($kept())->toBe(array_reverse(array_slice($new, 6)));
});

test('a machine keeps fewer only once each service has backed up on a daemon that was sent the number', function () {
    config()->set('daemon.backup_keep_since', '0.1.1-pre.60');
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    $machine->forceFill(['backup_destination_id' => $destination->id, 'daemon_version' => '0.1.1-pre.55'])->save();

    // Before the update: one good backup, then six whose uploads failed. The
    // old daemon counted all seven, and the new one can't tell them apart.
    $good = backedUp($workspace, $machine, $base, 'good');
    foreach (range(1, 6) as $i) {
        expect(backedUp($workspace, $machine, $base, "failed-{$i}", 'failed')->keep)->toBeNull();
    }
    $machine->forceFill(['daemon_version' => '0.1.1-pre.60'])->save();
    $restorable = fn () => app(BackupRunner::class)->cannotRestore($good->fresh());
    expect($restorable())->toBeNull();

    $why = 'Back up serveros-mc-mc-1 once more before game-box keeps fewer. Its daemon can’t tell failed uploads from before its update apart from good ones, so a lower number now could remove the only backup that worked.';
    $keep = fn (int $n) => $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $destination->id, 'schedule' => 'daily', 'keep' => $n]);
    $keep(3)->assertSessionHasErrors(['keep' => $why]);
    $this->actingAs($workspace->owner)->get($base.'/backups')
        ->assertInertia(fn (Assert $page) => $page->where('machines.0.cannotKeepFewer', $why)->etc());

    // Keeping more is still fine, and keeping fewer than that isn't.
    $keep(14)->assertSessionHasNoErrors();
    $keep(10)->assertSessionHasErrors(['keep' => $why]);

    // A failed upload on the new daemon doesn't count, so it doesn't help.
    expect(backedUp($workspace, $machine, $base, 'failed', 'failed')->keep)->toBe(14);
    $keep(3)->assertSessionHasErrors(['keep' => $why]);

    // At 14 the machine still has all 8 that count, the good one included.
    $new = backedUp($workspace, $machine, $base, 'new');
    expect($restorable())->toBeNull();
    $this->actingAs($workspace->owner)->get($base.'/backups')
        ->assertInertia(fn (Assert $page) => $page->where('machines.0.cannotKeepFewer', null)->etc());

    // At 3 it keeps the new one and the two newest failed uploads, so the
    // good one is no longer offered: the daemon removes it at its next prune.
    $keep(3)->assertSessionHasNoErrors();
    expect($machine->fresh()->backup_keep)->toBe(3)
        ->and(BackupRunner::keptOnMachine($machine->fresh(), 'docker:mc'))->toBe([$new->id])
        ->and($restorable())->toContain('no longer kept on game-box');
});

/** Runs a backup from the panel and has the machine answer its job with $payload. */
function backupAnswered(Workspace $workspace, Machine $machine, string $base, array $payload): Backup
{
    test()->actingAs($workspace->owner)->postJson($base."/machines/{$machine->id}/backups/run")->assertAccepted();
    $backup = Backup::query()->where('machine_id', $machine->id)->where('state', 'queued')->latest('id')->firstOrFail();
    ingestJob($machine, DaemonJob::query()->findOrFail($backup->daemon_job_id), $payload);

    return $backup->fresh();
}

test('a refused run, or one that failed before its snapshot, takes no place', function () {
    $this->withoutMiddleware(ThrottlePerRoute::class);
    [$workspace, $machine, $base] = backupWorkspace();
    $machine->forceFill(['backup_destination_id' => s3Destination($workspace)->id])->save();
    $good = backedUp($workspace, $machine, $base, 'good');
    $restorable = fn () => app(BackupRunner::class)->cannotRestore($good->fresh());

    foreach (range(1, 7) as $i) {
        expect(backupAnswered($workspace, $machine, $base, ['state' => 'refused', 'error' => ['phase' => 'busy', 'message' => 'another job is running']]))
            ->state->toBe('failed')->failed_after_snapshot->toBeFalse();
    }
    foreach (['backup', 'prepare', 'disk', 'dump', 'checksum'] as $phase) {
        expect(backupAnswered($workspace, $machine, $base, ['state' => 'failed', 'error' => ['phase' => $phase, 'message' => 'it broke']]))
            ->failed_after_snapshot->toBeFalse();
    }
    expect($restorable())->toBeNull();

    // A failed upload did leave a snapshot, which the daemon counts: six of
    // them fill the places ahead of the good one.
    foreach (range(1, 6) as $i) {
        expect(backedUp($workspace, $machine, $base, "failed-{$i}", 'failed')->failed_after_snapshot)->toBeTrue();
    }
    expect($restorable())->toContain('oldest backup game-box keeps');
});

test('the migration marks the failed runs from before that may have left a snapshot', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $machine->forceFill(['backup_destination_id' => s3Destination($workspace)->id])->save();
    $upload = backedUp($workspace, $machine, $base, 'a', 'failed');
    $refused = backupAnswered($workspace, $machine, $base, ['state' => 'refused', 'error' => ['phase' => 'busy', 'message' => 'busy']]);
    $early = backupAnswered($workspace, $machine, $base, ['state' => 'failed', 'error' => ['phase' => 'prepare', 'message' => 'no space']]);
    $timedOut = backupAnswered($workspace, $machine, $base, ['state' => 'timed_out']);
    $gone = backedUp($workspace, $machine, $base, 'b', 'failed');
    DaemonJob::query()->whereKey($gone->daemon_job_id)->delete();

    Schema::table('backups', fn (Blueprint $table) => $table->dropColumn('failed_after_snapshot'));
    (require base_path('database/migrations/2026_12_31_010900_add_failed_after_snapshot_to_backups.php'))->up();

    expect(Backup::query()->whereIn('id', [$upload->id, $refused->id, $early->id, $timedOut->id, $gone->id])->orderBy('id')->pluck('failed_after_snapshot')->all())
        ->toBe([true, false, false, true, true]);
});

test('a restore queued before keeping more offers what its own prune left, and its snapshot', function () {
    config()->set('daemon.backup_keep_since', '0.1.1-pre.60');
    [$workspace, $machine, $base] = backupWorkspace();
    $machine->forceFill(['daemon_version' => '0.1.1-pre.60', 'backup_keep' => 2])->save();
    $a = finishedBackup($machine, 'a');
    $b = finishedBackup($machine, 'b');

    $this->actingAs($workspace->owner)->postJson($base."/backups/{$a->id}/restore", ['confirm' => 'serveros-mc-mc-1'])->assertAccepted();
    $job = DaemonJob::query()->findOrFail($a->fresh()->restore_job_id);
    expect($job->command['job']['keep'])->toBe(2);
    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['schedule' => 'off', 'keep' => 14])->assertSessionHasNoErrors();

    // daemon#49 prunes when it takes the pre-restore snapshot, while that one
    // is still marked restore-unfinished and doesn't count: with keep 2, A and
    // B stay. A restore that works only removes the mark and prunes nothing,
    // so the machine has all three, and the next prune keeps 14.
    ingestJob($machine, $job, ['state' => 'running']);
    ingestJob($machine, $job, ['state' => 'succeeded', 'result' => ['restored' => 'a', 'pre_restore_snapshot' => 'p']]);

    $p = Backup::query()->where('trigger', 'pre-restore')->sole();
    expect(BackupRunner::keptOnMachine($machine->fresh(), 'docker:mc'))->toBe([$p->id, $b->id, $a->id])
        ->and(app(BackupRunner::class)->cannotRestore($a->fresh()))->toBeNull();
});

test('a restore on a daemon that wasn’t sent the number counts its snapshot at once', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $kept = array_map(fn (int $i) => finishedBackup($machine, "snap-{$i}")->id, range(1, 7));

    $this->actingAs($workspace->owner)->postJson($base."/backups/{$kept[1]}/restore", ['confirm' => 'serveros-mc-mc-1'])->assertAccepted();
    $job = DaemonJob::query()->findOrFail(Backup::query()->findOrFail($kept[1])->restore_job_id);
    expect($job->command['job'])->not->toHaveKey('keep');

    // That daemon counts the pre-restore snapshot as soon as it's taken and
    // keeps 7, leaving out the one restored: the oldest goes.
    ingestJob($machine, $job, ['state' => 'running']);
    ingestJob($machine, $job, ['state' => 'succeeded', 'result' => ['restored' => 'snap-2', 'pre_restore_snapshot' => 'p']]);

    $p = Backup::query()->where('trigger', 'pre-restore')->sole();
    expect(BackupRunner::keptOnMachine($machine->fresh(), 'docker:mc'))->toBe([$p->id, ...array_reverse(array_slice($kept, 1))])
        ->and(app(BackupRunner::class)->cannotRestore(Backup::query()->findOrFail($kept[0])))->toContain('no longer kept on game-box')
        ->and(app(BackupRunner::class)->cannotRestore(Backup::query()->findOrFail($kept[1])))->toContain('oldest backup game-box keeps');
});

test('a failed upload on a daemon that wasn’t sent the number takes one of the places kept', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $machine->forceFill(['backup_destination_id' => s3Destination($workspace)->id])->save();
    $good = array_map(fn (int $i) => backedUp($workspace, $machine, $base, "good-{$i}")->id, range(1, 6));
    backedUp($workspace, $machine, $base, 'failed', 'failed');
    // One the panel couldn't even send to the machine never took a place.
    $machine->backups()->create(['service' => 'docker:mc', 'service_name' => 'serveros-mc-mc-1', 'trigger' => 'manual', 'state' => 'failed']);

    // 7 places: the failed upload and the 6 good ones. The oldest of those
    // goes with the snapshot taken before a restore.
    expect(BackupRunner::keptOnMachine($machine->fresh(), 'docker:mc'))->toBe(array_reverse($good))
        ->and(app(BackupRunner::class)->cannotRestore(Backup::query()->findOrFail($good[0])))->toContain('oldest backup game-box keeps')
        ->and(app(BackupRunner::class)->cannotRestore(Backup::query()->findOrFail($good[1])))->toBeNull();

    backedUp($workspace, $machine, $base, 'good-7');
    expect(app(BackupRunner::class)->cannotRestore(Backup::query()->findOrFail($good[0])))->toContain('no longer kept on game-box');
});

test('remembering where a service’s backups start never drops another service’s', function () {
    config()->set('daemon.backup_keep_since', '0.1.1-pre.60');
    [, $machine] = backupWorkspace();
    $machine->forceFill(['daemon_version' => '0.1.1-pre.60'])->save();
    $first = finishedBackup($machine, 'snap-1');
    finishedBackup($machine, 'snap-2');

    // Loaded before another request saved a place for a different service.
    $stale = $machine->fresh();
    DB::table('machines')->where('id', $machine->id)->update(['backup_kept_from' => json_encode(['docker:db' => 42])]);
    BackupRunner::keep($stale, 14);

    expect($machine->fresh()->backup_kept_from)->toBe(['docker:db' => 42, 'docker:mc' => $first->id])
        ->and($stale->backup_kept_from)->toBe(['docker:db' => 42, 'docker:mc' => $first->id])
        ->and($stale->isDirty('backup_kept_from'))->toBeFalse();
});

test('a backup queued before keeping more still prunes to the number it was sent', function () {
    config()->set('daemon.backup_keep_since', '0.1.1-pre.60');
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    $machine->forceFill(['backup_destination_id' => $destination->id, 'daemon_version' => '0.1.1-pre.60', 'backup_keep' => 3])->save();
    $ids = array_map(fn (int $i) => finishedBackup($machine, "snap-{$i}")->id, range(1, 3));

    $this->actingAs($workspace->owner)->postJson($base."/machines/{$machine->id}/backups/run")->assertAccepted();
    $running = Backup::query()->where('state', 'queued')->sole();
    expect(commandsSent()[0]['command']['job'])->toMatchArray(['keep' => 3]);

    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $destination->id, 'schedule' => 'daily', 'keep' => 14])
        ->assertSessionHasNoErrors();
    ingestJob($machine, DaemonJob::query()->findOrFail($running->daemon_job_id), ['state' => 'succeeded', 'result' => ['snapshot' => 'snap-4']]);

    expect(BackupRunner::keptOnMachine($machine->fresh(), 'docker:mc'))->toBe([$running->id, $ids[2], $ids[1]]);
});

test('History reloaded after the number kept changes says which backups can still be restored', function () {
    config()->set('daemon.backup_keep_since', '0.1.1-pre.60');
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    $machine->forceFill(['backup_destination_id' => $destination->id, 'daemon_version' => '0.1.1-pre.60'])->save();
    array_map(fn (int $i) => finishedBackup($machine, "snap-{$i}"), range(1, 4));
    backedUp($workspace, $machine, $base, 'snap-5');

    $version = (string) $this->actingAs($workspace->owner)->get($base.'/backups')->viewData('page')['version'];
    $reload = function () use ($workspace, $base, $version) {
        return $this->actingAs($workspace->owner)
            ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => $version, 'X-Inertia-Partial-Component' => 'workspace/Backups', 'X-Inertia-Partial-Data' => 'machines,destinations,summary,history'])
            ->get($base.'/backups')
            ->assertOk();
    };
    expect(collect($reload()->json('props.history'))->pluck('cannotRestore')->filter()->all())->toBe([]);

    $this->flushHeaders()->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $destination->id, 'schedule' => 'daily', 'keep' => 3])
        ->assertSessionHasNoErrors();
    expect(collect($reload()->json('props.history'))->map(fn (array $b) => $b['cannotRestore'] === null)->all())->toBe([true, true, true, false, false]);
});

test('only people who manage machines change how many backups are kept', function () {
    config()->set('daemon.backup_keep_since', '0.1.1-pre.60');
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    $machine->forceFill(['backup_destination_id' => $destination->id, 'daemon_version' => '0.1.1-pre.60'])->save();
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);

    $this->actingAs($viewer)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $destination->id, 'schedule' => 'off', 'keep' => 30])
        ->assertForbidden();
    expect($machine->fresh()->backup_keep)->toBe(7);
});

test('a daemon that can keeps the number chosen, which decides what can still be restored', function () {
    config()->set('daemon.backup_keep_since', '0.1.1-pre.60');
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    $machine->forceFill(['backup_destination_id' => $destination->id, 'daemon_version' => '0.1.1-pre.60'])->save();

    foreach ([0, 1, 91, 'all'] as $wrong) {
        $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $destination->id, 'schedule' => 'daily', 'keep' => $wrong])
            ->assertSessionHasErrors('keep');
    }
    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $destination->id, 'schedule' => 'daily', 'keep' => 3])
        ->assertSessionHasNoErrors();
    $activity = Activity::query()->where('action', 'backups.schedule')->latest('id')->first();
    expect($machine->fresh()->backup_keep)->toBe(3)
        ->and($activity->meta)->toMatchArray(['schedule' => 'daily', 'keep' => 3, 'keptBefore' => 7])
        ->and(ActivityLine::describe($activity, false)['after'])->toBe('to daily to R2, keeping the last 3');
    app()->setLocale('zh-CN');
    expect(ActivityLine::describe($activity, false)['after'])->toBe('改为 每天，目标为 R2，保留最近 3 个');
    $manual = (new Activity)->forceFill(['action' => 'backups.schedule', 'subject' => 'game-box', 'meta' => ['schedule' => 'off', 'keep' => 3]]);
    app()->setLocale('es');
    expect(ActivityLine::describe($manual, false)['after'])->toBe('a solo manual, conservando las últimas 3');
    app()->setLocale('en');
    expect(ActivityLine::describe($manual, false)['after'])->toBe('to manual only, keeping the last 3');

    $this->actingAs($workspace->owner)->put($base."/machines/{$machine->id}/backups", ['destination_id' => $destination->id, 'schedule' => 'weekly'])
        ->assertSessionHasNoErrors();
    expect($machine->fresh()->only(['backup_schedule', 'backup_keep']))->toBe(['backup_schedule' => 'weekly', 'backup_keep' => 3])
        ->and(Activity::query()->where('action', 'backups.schedule')->latest('id')->first()->meta)->not->toHaveKey('keep');

    $this->actingAs($workspace->owner)->postJson($base."/machines/{$machine->id}/backups/run")->assertAccepted();
    expect(commandsSent()[0]['command']['job'])->toMatchArray(['type' => 'backup_to', 'service' => 'docker:mc', 'keep' => 3]);

    Backup::query()->delete();
    $old = finishedBackup($machine, 'old');
    $kept = array_map(fn (int $i) => finishedBackup($machine, "new-{$i}"), range(1, 3));

    $this->actingAs($workspace->owner)->postJson($base."/backups/{$old->id}/restore", ['confirm' => 'serveros-mc-mc-1'])
        ->assertStatus(409)->assertJsonPath('error', fn (string $e) => str_contains($e, 'which keeps the last 3 per service'));
    $this->actingAs($workspace->owner)->postJson($base."/backups/{$kept[0]->id}/restore", ['confirm' => 'serveros-mc-mc-1'])->assertAccepted();
    expect(collect(commandsSent())->last()['command']['job'])->toMatchArray(['type' => 'restore', 'snapshot' => 'new-1', 'keep' => 3]);

    $this->actingAs($workspace->owner)->get($base.'/backups')
        ->assertInertia(fn (Assert $page) => $page->where('machines.0.keep', 3)->where('machines.0.canChooseKeep', true)->etc());
});

test('a failed restore’s pre-restore snapshot never counts, so retrying it still finds the backup', function () {
    config()->set('daemon.backup_keep_since', '0.1.1-pre.60');
    [$workspace, $machine, $base] = backupWorkspace();
    $machine->forceFill(['daemon_version' => '0.1.1-pre.60', 'backup_keep' => 2])->save();
    $a = finishedBackup($machine, 'a');
    $b = finishedBackup($machine, 'b');
    $restoreA = function () use ($workspace, $base, $a) {
        $this->actingAs($workspace->owner)->postJson($base."/backups/{$a->id}/restore", ['confirm' => 'serveros-mc-mc-1'])->assertAccepted();

        return DaemonJob::query()->findOrFail($a->fresh()->restore_job_id);
    };

    // The daemon keeps a failed restore's snapshot but leaves it uncounted,
    // and the panel doesn't list it, so A stays one of the 2 kept.
    foreach (['pre-1', 'pre-2'] as $pre) {
        ingestJob($machine, $restoreA(), ['state' => 'failed', 'error' => ['phase' => 'restore', 'message' => "import failed; the data from before the restore is in pre-restore snapshot {$pre}"]]);
        expect(Backup::query()->where('trigger', 'pre-restore')->exists())->toBeFalse()
            ->and(app(BackupRunner::class)->cannotRestore($a->fresh()))->toBeNull();
    }

    $retry = $restoreA();
    ingestJob($machine, $retry, ['state' => 'running']);
    ingestJob($machine, $retry, ['state' => 'succeeded', 'result' => ['restored' => 'a', 'pre_restore_snapshot' => 'pre-3']]);
    expect(collect(commandsSent())->pluck('command.job')->all())->each->toMatchArray(['type' => 'restore', 'snapshot' => 'a', 'keep' => 2]);

    // Only the restore that worked counts: its snapshot and B are the 2 kept.
    $undo = Backup::query()->where('trigger', 'pre-restore')->sole();
    expect($undo->snapshot)->toBe('pre-3')
        ->and(BackupRunner::keptOnMachine($machine->fresh(), 'docker:mc'))->toBe([$undo->id, $b->id])
        ->and(app(BackupRunner::class)->cannotRestore($b->fresh()))->toBeNull()
        ->and(app(BackupRunner::class)->cannotRestore($a->fresh()))->toContain('no longer kept on game-box');
});

test('a restore the machine can’t find says why, in the activity too', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $backup = finishedBackup($machine, 'gone');
    $this->actingAs($workspace->owner)->postJson($base."/backups/{$backup->id}/restore", ['confirm' => 'serveros-mc-mc-1'])->assertAccepted();

    ingestJob($machine, DaemonJob::query()->findOrFail($backup->fresh()->restore_job_id), [
        'state' => 'failed', 'error' => ['phase' => 'restore', 'message' => 'snapshot gone not found'],
    ]);

    expect($backup->fresh())->restore_state->toBe('failed')->restore_error->toContain('no longer kept on game-box')
        ->and(Activity::query()->where('action', 'backup.restore_failed')->exists())->toBeTrue();
});

test('only people who manage machines can restore, and only in their workspace', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $backup = finishedBackup($machine, 'snap');
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    $other = Workspace::factory()->create();

    $this->actingAs($viewer)->postJson($base."/backups/{$backup->id}/restore", ['confirm' => 'serveros-mc-mc-1'])->assertForbidden();
    $this->actingAs($other->owner)->postJson($other->url()."/backups/{$backup->id}/restore", ['confirm' => 'serveros-mc-mc-1'])->assertNotFound();
    expect(commandsSent())->toBe([]);
});

test('AI apps restore with the name typed back, and see what can be restored', function () {
    [$workspace, $machine] = backupWorkspace();
    $backup = finishedBackup($machine, 'snap');
    $key = mcpKey($workspace);

    $listed = mcpCall($workspace, $key, 'list_backups');
    expect($listed['data']['backups'][0])->toMatchArray(['canRestore' => true, 'cannotRestore' => null]);

    expect(mcpCall($workspace, $key, 'restore_backup', ['backup' => $backup->id])['text'])->toContain('pass confirm set to “serveros-mc-mc-1”');
    expect(commandsSent())->toBe([]);

    $result = mcpCall($workspace, $key, 'restore_backup', ['backup' => $backup->id, 'confirm' => 'serveros-mc-mc-1']);
    expect($result['error'])->toBeFalse()
        ->and(commandsSent()[0]['command']['job']['type'])->toBe('restore');
});

test('the Backups page sums up coverage, the last day and what each destination holds', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    $machine->forceFill(['backup_destination_id' => $destination->id, 'backup_schedule' => 'daily', 'inventory' => ['services' => [
        ['key' => 'docker:mc', 'name' => 'serveros-mc-mc-1', 'kind' => 'game_server', 'details' => ['managed' => 'true', 'compose_project' => 'serveros-mc']],
    ]]])->save();
    $idle = onlineMachine($workspace, 'spare-box');
    $old = finishedBackup($machine, 'snap-1', ['backup_destination_id' => $destination->id, 'bytes' => 1_000_000, 'restore_state' => 'succeeded', 'restored_at' => now()->subDay()]);
    $old->forceFill(['created_at' => now()->subDays(2)])->save();
    $failed = $machine->backups()->create(['service' => 'docker:mc', 'service_name' => 'serveros-mc-mc-1', 'trigger' => 'scheduled', 'state' => 'failed', 'backup_destination_id' => $destination->id]);
    $failed->forceFill(['error' => 'The bucket said no.', 'created_at' => now()->subHour()])->save();

    $this->actingAs($workspace->owner)->get($base.'/backups')->assertInertia(fn (Assert $page) => $page
        ->component('workspace/Backups')
        ->where('summary.machines', 2)
        ->where('summary.covered', 1)
        ->where('summary.services', 1)
        ->where('summary.stored', 1_000_000)
        ->where('summary.restores', 1)
        ->where('summary.succeededRate', 50)
        ->where('summary.day.failed', 1)
        ->where('summary.day.done', 0)
        ->where('summary.day.shown.0.service', 'mc')
        ->where('summary.day.shown.0.state', 'failed')
        ->where('destinations.0.stored', 1_000_000)
        ->where('destinations.0.machines', 1)
        ->where('machines.0.name', 'game-box')
        ->where('machines.0.lastRun.state', 'failed')
        ->where('machines.0.lastRun.error', 'The bucket said no.')
        ->where('machines.0.serviceList.0.key', 'docker:mc')
        ->where('machines.0.serviceList.0.name', 'mc')
        ->where('machines.0.serviceList.0.last.id', $failed->id)
        ->where('machines.0.serviceList.0.last.serviceName', 'serveros-mc-mc-1')
        ->where('machines.1.name', 'spare-box')
        ->where('machines.1.lastRun', null)
        ->where('history.0.serviceLabel', 'mc')
        ->etc());

    expect($idle->fresh()->backup_destination_id)->toBeNull();
});

test('copies taken before a deploy don’t count as backups that succeeded', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    finishedBackup($machine, 'snap-1', ['trigger' => 'pre-deploy']);

    $this->actingAs($workspace->owner)->get($base.'/backups')->assertInertia(fn (Assert $page) => $page
        ->where('summary.succeededRate', null)
        ->where('summary.lastRunAt', null));
});

test('a new destination, or one press, backs up the machines that weren’t', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $web = onlineMachine($workspace, 'web-1', [['key' => 'docker:db', 'name' => 'db', 'kind' => 'database', 'ports' => [], 'details' => ['managed' => 'true']]]);
    $weekly = onlineMachine($workspace, 'weekly-1');
    $weekly->forceFill(['backup_schedule' => 'weekly'])->save();
    $theirs = onlineMachine(Workspace::factory()->create(), 'theirs');
    $bucket = ['type' => 's3', 'name' => 'R2', 'endpoint' => 'acc.r2.cloudflarestorage.com', 'region' => 'auto', 'bucket' => 'worlds', 'access_key' => 'AKIA1', 'secret_key' => 'shh', 'path_style' => true];

    $this->actingAs($workspace->owner)->post($base.'/backup-destinations', [...$bucket, 'machines' => [$theirs->id]])->assertSessionHasErrors('machines.0');
    expect($workspace->backupDestinations()->count())->toBe(0);

    $this->actingAs($workspace->owner)->post($base.'/backup-destinations', [...$bucket, 'machines' => [$machine->id, $weekly->id]])->assertSessionHasNoErrors();
    $destination = $workspace->backupDestinations()->sole();
    expect($machine->refresh()->only(['backup_schedule', 'backup_destination_id']))->toBe(['backup_schedule' => 'daily', 'backup_destination_id' => $destination->id])
        ->and($weekly->refresh()->only(['backup_schedule', 'backup_destination_id']))->toBe(['backup_schedule' => 'weekly', 'backup_destination_id' => null])
        ->and($web->refresh()->backup_schedule)->toBe('off');

    $cover = "{$base}/backup-destinations/{$destination->id}/machines";
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    $this->actingAs($viewer)->post($cover, ['machines' => [$web->id]])->assertForbidden();
    $this->actingAs($theirs->workspace->owner)->post($theirs->workspace->url()."/backup-destinations/{$destination->id}/machines", ['machines' => [$theirs->id]])->assertNotFound();
    expect($web->refresh()->backup_schedule)->toBe('off');

    $this->actingAs($workspace->owner)->post($cover, ['machines' => [$web->id, $weekly->id]])->assertRedirect();
    expect($web->refresh()->backup_schedule)->toBe('daily')->and($weekly->refresh()->backup_schedule)->toBe('weekly')
        ->and(Activity::query()->where('action', 'backups.schedule')->pluck('subject')->all())->toBe(['game-box', 'web-1']);

    // A machine can't keep its own backups.
    $vault = onlineMachine($workspace, 'vault');
    $own = $workspace->backupDestinations()->create(['name' => 'Vault', 'type' => 'machine', 'machine_id' => $vault->id]);
    $this->actingAs($workspace->owner)->post("{$base}/backup-destinations/{$own->id}/machines", ['machines' => [$vault->id]])->assertRedirect();
    expect($vault->refresh()->backup_schedule)->toBe('off');
});

test('a service that holds data says nothing backs it up, until backups are on or the reminder is dismissed', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $notBackedUp = fn (string $key) => $this->actingAs($workspace->owner)->get("{$base}/machines/{$machine->id}/services/".rawurlencode($key))
        ->assertOk()->viewData('page')['props']['notBackedUp'];

    expect($notBackedUp('docker:mc'))->toBeTrue()->and($notBackedUp('systemd:nginx.service'))->toBeFalse();

    app(WorkspaceHealth::class)->dismiss($workspace, ["backup-{$machine->id}-off"]);
    expect($notBackedUp('docker:mc'))->toBeFalse();

    $workspace->refresh()->forceFill(['dismissed_issues' => null])->save();
    $machine->forceFill(['backup_schedule' => 'daily'])->save();
    expect($notBackedUp('docker:mc'))->toBeFalse();
});

test('one press keeps a saved destination number when it turns backups back on for the same destination', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    machineWithDestinationKeepOff($workspace, $machine, $destination, $base);

    $this->actingAs($workspace->owner)->post("{$base}/backup-destinations/{$destination->id}/machines", ['machines' => [$machine->id]])->assertRedirect();

    expect($machine->fresh()->only(['backup_destination_id', 'backup_schedule', 'backup_destination_keep', 'backup_destination_keep_for']))
        ->toBe(['backup_destination_id' => $destination->id, 'backup_schedule' => 'daily', 'backup_destination_keep' => 5, 'backup_destination_keep_for' => $destination->keepKey()]);

    $this->actingAs($workspace->owner)->postJson("{$base}/machines/{$machine->id}/backups/run")->assertAccepted();
    $job = commandsSent()[0]['command']['job'];
    expect($job['destination_keep'] ?? null)->toBe(5);
});

test('turning one machine back on by hand keeps a saved destination number too', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $destination = s3Destination($workspace);
    machineWithDestinationKeepOff($workspace, $machine, $destination, $base);

    $this->actingAs($workspace->owner)->put("{$base}/machines/{$machine->id}/backups", [
        'destination_id' => $destination->id,
        'schedule' => 'daily',
        'expected_destination_key' => $destination->keepKey(),
    ])->assertSessionHasNoErrors();

    expect($machine->fresh()->only(['backup_destination_id', 'backup_schedule', 'backup_destination_keep', 'backup_destination_keep_for']))
        ->toBe(['backup_destination_id' => $destination->id, 'backup_schedule' => 'daily', 'backup_destination_keep' => 5, 'backup_destination_keep_for' => $destination->keepKey()]);

    $this->actingAs($workspace->owner)->postJson("{$base}/machines/{$machine->id}/backups/run")->assertAccepted();
    $job = commandsSent()[0]['command']['job'];
    expect($job['destination_keep'] ?? null)->toBe(5);
});

test('one press moves a machine to another destination with all of them, not its old number', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $first = s3Destination($workspace);
    $second = s3Destination($workspace);
    machineWithDestinationKeepOff($workspace, $machine, $first, $base);

    $this->actingAs($workspace->owner)->post("{$base}/backup-destinations/{$second->id}/machines", ['machines' => [$machine->id]])->assertRedirect();

    expect($machine->fresh()->only(['backup_destination_id', 'backup_schedule', 'backup_destination_keep', 'backup_destination_keep_for']))
        ->toBe(['backup_destination_id' => $second->id, 'backup_schedule' => 'daily', 'backup_destination_keep' => null, 'backup_destination_keep_for' => null]);

    $activity = Activity::query()->where('action', 'backups.schedule')->where('subject', $machine->name)->latest('id')->firstOrFail();
    expect($activity->meta)->toMatchArray(['schedule' => 'daily', 'destination' => $second->name, 'destinationKeep' => 'all']);

    $this->actingAs($workspace->owner)->postJson("{$base}/machines/{$machine->id}/backups/run")->assertAccepted();
    $job = commandsSent()[0]['command']['job'];
    expect(array_key_exists('destination_keep', $job))->toBeFalse();
});

test('pressing one press back to the old destination does not revive its old number', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $first = s3Destination($workspace);
    $second = s3Destination($workspace);
    machineWithDestinationKeepOff($workspace, $machine, $first, $base);

    $this->actingAs($workspace->owner)->post("{$base}/backup-destinations/{$second->id}/machines", ['machines' => [$machine->id]])->assertRedirect();
    $this->actingAs($workspace->owner)->put("{$base}/machines/{$machine->id}/backups", [
        'destination_id' => $second->id,
        'schedule' => 'off',
        'expected_destination_key' => $second->keepKey(),
    ])->assertSessionHasNoErrors();
    $this->actingAs($workspace->owner)->post("{$base}/backup-destinations/{$first->id}/machines", ['machines' => [$machine->id]])->assertRedirect();

    $this->actingAs($workspace->owner)->postJson("{$base}/machines/{$machine->id}/backups/run")->assertAccepted();
    $job = commandsSent()[0]['command']['job'];
    expect($job['destination_keep'] ?? null)->toBeNull();

    expect($machine->fresh()->only(['backup_destination_id', 'backup_schedule', 'backup_destination_keep', 'backup_destination_keep_for']))
        ->toBe(['backup_destination_id' => $first->id, 'backup_schedule' => 'daily', 'backup_destination_keep' => null, 'backup_destination_keep_for' => null]);
});

test('one press to a new destination after the old one was removed goes back to all of them', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $first = s3Destination($workspace);
    $second = s3Destination($workspace);
    machineWithDestinationKeepOff($workspace, $machine, $first, $base);

    $this->actingAs($workspace->owner)->delete("{$base}/backup-destinations/{$first->id}")->assertRedirect();
    expect($machine->fresh()->only(['backup_destination_id', 'backup_schedule']))
        ->toBe(['backup_destination_id' => null, 'backup_schedule' => 'off']);

    $this->actingAs($workspace->owner)->post("{$base}/backup-destinations/{$second->id}/machines", ['machines' => [$machine->id]])->assertRedirect();

    expect($machine->fresh()->only(['backup_destination_id', 'backup_schedule', 'backup_destination_keep', 'backup_destination_keep_for']))
        ->toBe(['backup_destination_id' => $second->id, 'backup_schedule' => 'daily', 'backup_destination_keep' => null, 'backup_destination_keep_for' => null]);

    $this->actingAs($workspace->owner)->postJson("{$base}/machines/{$machine->id}/backups/run")->assertAccepted();
    $job = commandsSent()[0]['command']['job'];
    expect(array_key_exists('destination_keep', $job))->toBeFalse();
});

test('creating a destination with an off machine sends it there with all of them, not its old number', function () {
    [$workspace, $machine, $base] = backupWorkspace();
    $first = s3Destination($workspace);
    machineWithDestinationKeepOff($workspace, $machine, $first, $base);

    $this->actingAs($workspace->owner)->post("{$base}/backup-destinations", [
        'type' => 's3',
        'name' => 'New bucket',
        'endpoint' => 'acc.r2.cloudflarestorage.com',
        'region' => 'auto',
        'bucket' => 'new-worlds',
        'access_key' => 'AKIA1',
        'secret_key' => 'shh-secret',
        'path_style' => true,
        'machines' => [$machine->id],
    ])->assertSessionHasNoErrors();

    $second = $workspace->backupDestinations()->where('name', 'New bucket')->sole();
    expect($machine->fresh()->only(['backup_destination_id', 'backup_schedule', 'backup_destination_keep', 'backup_destination_keep_for']))
        ->toBe(['backup_destination_id' => $second->id, 'backup_schedule' => 'daily', 'backup_destination_keep' => null, 'backup_destination_keep_for' => null]);

    $this->actingAs($workspace->owner)->postJson("{$base}/machines/{$machine->id}/backups/run")->assertAccepted();
    $job = commandsSent()[0]['command']['job'];
    expect(array_key_exists('destination_keep', $job))->toBeFalse();
});
