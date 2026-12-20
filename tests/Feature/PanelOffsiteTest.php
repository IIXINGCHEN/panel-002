<?php

use App\Models\Activity;
use App\Models\BackupDestination;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\SelfHostedEntitlements;
use App\Support\Monitors\HostResolver;
use App\Support\Updates\PanelBackupCipher;
use App\Support\Updates\PanelBackups;
use App\Support\Updates\PanelOffsite;
use App\Support\Updates\WholeTar;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeS3Bucket;
use Tests\Support\SealedBackups;

beforeEach(function () {
    config()->set('serveros.install.docker', true);
    config(['serveros.edition' => 'self-hosted']);
    app()->forgetInstance(Entitlements::class);
    app()->singleton(Entitlements::class, fn () => new SelfHostedEntitlements);
    DB::table('install_identity')->insertOrIgnore(['id' => 1, 'install_id' => 'install-1', 'created_at' => now()]);
    DB::table('install_identity')->where('id', 1)->update(['set_up_at' => now(), 'install_id' => 'install-1']);
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        protected function addresses(string $host): array
        {
            return ['52.95.150.10'];
        }
    });
    Sleep::fake();
});

function offsiteDestination(Workspace $workspace, string $name = 'Offsite', string $prefix = 'backups'): BackupDestination
{
    $destination = new BackupDestination(['name' => $name, 'type' => 's3', 'settings' => [
        'endpoint' => 'storage.example.com', 'region' => 'auto', 'bucket' => 'panel-test', 'access_key' => 'test-access',
        'secret_key' => 'test-secret', 'path_style' => false, 'prefix' => $prefix,
    ]]);
    $destination->workspace_id = $workspace->id;
    $destination->status = 'ready';
    $destination->save();

    return $destination;
}

function settingsPage(Workspace $workspace): string
{
    return $workspace->url().'/settings/panel-backups';
}

test('only the install’s admin can make or confirm a recovery key', function () {
    $workspace = Workspace::factory()->create();
    $admin = User::factory()->create();
    $workspace->members()->attach($admin, ['role' => 'admin']);

    $this->actingAs($admin)->postJson(settingsPage($workspace).'/key')->assertNotFound();
    $this->actingAs($admin)->postJson(settingsPage($workspace).'/key/confirm', ['key' => 'x'])->assertNotFound();

    config()->set('serveros.install.docker', false);
    $this->actingAs($workspace->owner)->postJson(settingsPage($workspace).'/key')->assertNotFound();

    expect(PanelBackups::offsite())->public_key->toBeNull()->pending_key->toBeNull();
});

/** Whether any saved session holds $needle. The database driver keeps each one base64-encoded. */
function sessionsHold(string $needle): bool
{
    return DB::table('sessions')->pluck('payload')->contains(fn ($payload) => str_contains((string) base64_decode((string) $payload), $needle));
}

test('a new recovery key is used only once it’s pasted back, and is never kept', function () {
    // Tests keep sessions in memory; here they're saved, so the check below can find a key in one.
    config(['session.driver' => 'database']);
    $workspace = Workspace::factory()->create();

    $response = $this->actingAs($workspace->owner)->postJson(settingsPage($workspace).'/key')
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private');
    $key = $response->json('key');
    $secret = substr($key, strlen('serveros-backup-key-1-'));
    $pending = PanelBackups::offsite()['pending_key'];

    expect(PanelBackups::offsite()['public_key'])->toBeNull()
        ->and($response->json('fingerprint'))->toBe(PanelBackupCipher::fingerprint($pending));
    $this->actingAs($workspace->owner)->get($workspace->url().'/settings/general')
        ->assertInertia(fn (Assert $page) => $page->where('panelBackups.offsite.key', null)->where('panelBackups.offsite.pendingKey', PanelBackupCipher::fingerprint($pending)));

    $this->actingAs($workspace->owner)->postJson(settingsPage($workspace).'/key/confirm', ['key' => PanelBackupCipher::makeKey()['key']])
        ->assertUnprocessable()->assertJsonValidationErrors(['key' => 'That isn’t the key that was just made. Paste the one shown when you made it.']);
    $this->actingAs($workspace->owner)->postJson(settingsPage($workspace).'/key/confirm', ['key' => 'not a key'])->assertUnprocessable();
    expect(PanelBackups::offsite()['public_key'])->toBeNull();

    $this->actingAs($workspace->owner)->postJson(settingsPage($workspace).'/key/confirm', ['key' => $key."\n"])
        ->assertOk()->assertJsonPath('fingerprint', PanelBackupCipher::fingerprint($pending));
    expect(PanelBackups::offsite())->public_key->toBe($pending)->pending_key->toBeNull()
        ->and(json_encode(DB::table('install_identity')->get()))->not->toContain($secret)
        ->and(DB::table('sessions')->count())->toBeGreaterThan(0)
        ->and(sessionsHold($secret))->toBeFalse()
        ->and(json_encode(Activity::query()->get()))->not->toContain($secret)
        ->and(SealedBackups::open(SealedBackups::lock('the backup', $pending), $key))->toBe('the backup');
    $this->actingAs($workspace->owner)->postJson(settingsPage($workspace).'/key/confirm', ['key' => $key])
        ->assertJsonValidationErrors(['key' => 'There’s no new key to confirm. Make one first.']);

    // A second key, made twice: only the last one made can be confirmed, and
    // backups keep the first key until then.
    $lost = $this->actingAs($workspace->owner)->postJson(settingsPage($workspace).'/key')->json('key');
    $next = $this->actingAs($workspace->owner)->postJson(settingsPage($workspace).'/key')->json('key');
    expect(PanelBackups::offsite()['public_key'])->toBe($pending);
    $this->actingAs($workspace->owner)->postJson(settingsPage($workspace).'/key/confirm', ['key' => $lost])->assertUnprocessable();
    $this->actingAs($workspace->owner)->postJson(settingsPage($workspace).'/key/confirm', ['key' => $next])->assertOk();
    expect(PanelBackups::offsite()['public_key'])->toBe(PanelBackupCipher::publicKeyOf($next));

    $lines = Activity::query()->whereIn('action', ['panel.backup_key_made', 'panel.backup_key'])->orderBy('id')->get()->map(fn ($a) => ActivityLine::sentence($a))->all();
    expect($lines)->toBe([
        "{$workspace->owner->name} made a recovery key for the backups of ServerOS (not used until it’s confirmed)",
        "{$workspace->owner->name} confirmed a recovery key for the backups of ServerOS",
        "{$workspace->owner->name} made a recovery key for the backups of ServerOS (not used until it’s confirmed)",
        "{$workspace->owner->name} made a recovery key for the backups of ServerOS (not used until it’s confirmed)",
        "{$workspace->owner->name} switched to a new recovery key for the backups of ServerOS",
    ]);

    // The sessions check does find a key that ends up in one.
    $session = app('session')->forgetDrivers()->driver('database');
    $session->start();
    $session->put('pasted', $next);
    $session->save();
    expect(sessionsHold(substr($next, strlen('serveros-backup-key-1-'))))->toBeTrue();
});

test('a key is only switched to while it’s still the one pending, and only from JSON', function () {
    $workspace = Workspace::factory()->create();
    $first = base64_encode(str_repeat("\x01", 32));
    $second = base64_encode(str_repeat("\x02", 32));

    // Another key was made after this one was read: it isn't switched to.
    PanelBackups::savePendingKey($first);
    PanelBackups::savePendingKey($second);
    expect(PanelBackups::confirmKey($first))->toBeFalse()
        ->and(PanelBackups::offsite())->public_key->toBeNull()->pending_key->toBe($second)
        ->and(PanelBackups::confirmKey($second))->toBeTrue()
        ->and(PanelBackups::offsite())->public_key->toBe($second)->pending_key->toBeNull()
        ->and(PanelBackups::confirmKey($second))->toBeFalse();

    // A plain form post, whose failed validation would keep the key in the session, isn't taken.
    PanelBackups::savePendingKey($first);
    $this->actingAs($workspace->owner)->post(settingsPage($workspace).'/key/confirm', ['key' => 'serveros-backup-key-1-abc'])
        ->assertNotFound()
        ->assertSessionMissing('_old_input');
    expect(PanelBackups::offsite()['pending_key'])->toBe($first);
});

test('backups only go to a destination in a workspace the install’s admin owns', function () {
    $own = Workspace::factory()->create();
    $other = Workspace::factory()->create();
    $choose = fn (BackupDestination $destination) => DB::table('install_identity')->where('id', 1)->update(['backup_destination_id' => $destination->id]);

    $choose($theirs = offsiteDestination($other, 'Theirs'));
    expect(PanelBackups::offsite())->destination->toBeNull()->chosen->toBe($theirs->id)->missing->toBeTrue();

    $choose($ours = offsiteDestination($own, 'Ours'));
    expect(PanelBackups::offsite()['destination']?->is($ours))->toBeTrue();

    // Another workspace's owner made an admin: theirs is the admin's own too.
    $other->owner->forceFill(['is_admin' => true])->save();
    $choose($theirs);
    expect(PanelBackups::offsite()['destination']?->is($theirs))->toBeTrue();
});

test('a damaged key shows as no key, and the settings still open', function () {
    $workspace = Workspace::factory()->create();
    DB::table('install_identity')->where('id', 1)->update(['backup_public_key' => 'damaged', 'backup_public_key_pending' => base64_encode('short')]);

    $this->actingAs($workspace->owner)->get($workspace->url().'/settings/general')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('panelBackups.offsite.key', null)->where('panelBackups.offsite.pendingKey', null));
});

test('a backup goes up encrypted, in parts once it’s big, and only this install’s oldest are removed once it’s whole', function () {
    $bucket = FakeS3Bucket::fake();
    $made = PanelBackupCipher::makeKey();
    $settings = offsiteDestination(Workspace::factory()->create(), prefix: 'team')->settings;
    $bucket->objects = [
        'team/serveros-panel/install-1/20261101-031700.tar.enc' => 'old',
        'team/serveros-panel/install-1/20261102-031700.tar.enc' => 'old',
        'team/serveros-panel/install-1/notes.txt' => 'not a backup',
        'team/serveros-panel/install-10/20261101-031700.tar.enc' => 'another install',
        'team/acme/game-box/docker-mc/snapshot.tar.gz' => 'a machine backup',
    ];
    $offsite = new PanelOffsite(app(HostResolver::class), 64 * 1024);

    $tar = SealedBackups::tar('small backup');
    $small = $offsite->send(SealedBackups::stream($tar), $settings, $made['public'], PanelOffsite::folder('install-1'), '20261203-031700');
    expect($small['key'])->toBe('team/serveros-panel/install-1/20261203-031700.tar.enc')
        ->and(SealedBackups::open($bucket->objects[$small['key']], $made['key']))->toBe($tar)
        ->and($bucket->requests)->toBe(['PUT /team/serveros-panel/install-1/20261203-031700.tar.enc'])
        ->and($bucket->objects)->toHaveCount(6);

    expect($offsite->finish($settings, PanelOffsite::folder('install-1'), '20261203-031700', 2))->toBe(1);

    $data = SealedBackups::tar(random_bytes(200 * 1024));
    $big = $offsite->send(SealedBackups::stream($data), $settings, $made['public'], PanelOffsite::folder('install-1'), '20261204-031700');
    expect(SealedBackups::open($bucket->objects[$big['key']], $made['key']))->toBe($data)
        ->and($bucket->requests)->toContain(
            'POST /team/serveros-panel/install-1/20261204-031700.tar.enc?uploads=',
            'PUT /team/serveros-panel/install-1/20261204-031700.tar.enc?partNumber=4&uploadId=upload-0',
            'POST /team/serveros-panel/install-1/20261204-031700.tar.enc?uploadId=upload-0',
        )
        ->and($bucket->requests)->not->toContain('PUT /team/serveros-panel/install-1/20261204-031700.tar.enc?partNumber=5&uploadId=upload-0');
    expect($offsite->finish($settings, PanelOffsite::folder('install-1'), '20261204-031700', 2))->toBe(1)
        ->and(array_keys($bucket->objects))->toEqualCanonicalizing([
            'team/serveros-panel/install-1/20261203-031700.tar.enc',
            'team/serveros-panel/install-1/20261204-031700.tar.enc',
            'team/serveros-panel/install-1/notes.txt',
            'team/serveros-panel/install-10/20261101-031700.tar.enc',
            'team/acme/game-box/docker-mc/snapshot.tar.gz',
        ]);

    // Finishing a backup that isn't there removes nothing.
    expect(fn () => $offsite->finish($settings, PanelOffsite::folder('install-1'), '20261205-031700', 1))
        ->toThrow(RuntimeException::class, '20261205-031700.tar.enc isn’t at the destination, so no older backups were removed.')
        ->and($bucket->objects)->toHaveCount(5);
});

test('a backup that ends early is never sent, so it can’t replace a good one', function () {
    $bucket = FakeS3Bucket::fake();
    $made = PanelBackupCipher::makeKey();
    $settings = offsiteDestination(Workspace::factory()->create())->settings;
    $offsite = new PanelOffsite(app(HostResolver::class), 64 * 1024);
    $whole = SealedBackups::tar(random_bytes(200 * 1024));

    foreach (['cut short' => substr($whole, 0, 100 * 1024 + 7), 'no end blocks' => substr($whole, 0, -1024), 'small' => 'small backup'] as $short) {
        expect(fn () => $offsite->send(SealedBackups::stream($short), $settings, $made['public'], PanelOffsite::folder('install-1'), '20261203-031700'))
            ->toThrow(RuntimeException::class, 'The backup from the server ended early, so it wasn’t sent.');
    }

    // Cut short inside a file's empty blocks: it ends like a whole tar, but the file isn't all there.
    $cut = substr(SealedBackups::tar(random_bytes(2048).str_repeat("\0", 100 * 1024)), 0, 512 + 2048 + 64 * 1024);
    expect(substr($cut, -1024))->toBe(str_repeat("\0", 1024))
        ->and(fn () => $offsite->send(SealedBackups::stream($cut), $settings, $made['public'], PanelOffsite::folder('install-1'), '20261203-031700'))
        ->toThrow(RuntimeException::class, 'The backup from the server ended early, so it wasn’t sent.');

    expect($bucket->objects)->toBe([])
        ->and($bucket->uploads)->toBe([])
        ->and($bucket->requests)->toContain('DELETE /backups/serveros-panel/install-1/20261203-031700.tar.enc?uploadId=upload-0')
        ->and(collect($bucket->requests)->filter(fn ($r) => str_starts_with($r, 'DELETE'))->count())->toBe(count(array_filter($bucket->requests, fn ($r) => str_ends_with($r, '?uploads='))))
        ->and(collect($bucket->requests)->filter(fn ($r) => $r === 'PUT /backups/serveros-panel/install-1/20261203-031700.tar.enc'))->toBeEmpty();
});

test('a tar is whole only once every file and then its end arrived', function () {
    $tar = SealedBackups::tar($dump = random_bytes(2048).str_repeat("\0", 100 * 1024));
    $whole = fn (string $bytes): bool => tap(new WholeTar, fn (WholeTar $check) => array_map($check->add(...), str_split($bytes, 1000)))->whole();

    // The header says how much of database.dump follows, so its empty blocks never end the tar.
    $end = 512 + (int) ceil(strlen($dump) / 512) * 512;
    expect($whole($tar))->toBeTrue()
        ->and($whole($tar.str_repeat("\0", 512)))->toBeTrue()
        ->and(collect(range(0, $end + 512, 512))->contains(fn (int $at) => $whole(substr($tar, 0, $at))))->toBeFalse()
        ->and($whole(substr($tar, 0, $end + 1024)))->toBeTrue()
        ->and($whole(str_repeat("\0", 1024)))->toBeFalse()
        ->and($whole($tar.'more'))->toBeFalse()
        ->and($whole(str_repeat('not a tar', 512)))->toBeFalse();
});

test('finishing an upload is tried again, so the parts already sent aren’t wasted', function () {
    $bucket = FakeS3Bucket::fake();
    $made = PanelBackupCipher::makeKey();
    $offsite = new PanelOffsite(app(HostResolver::class), 64 * 1024);
    $finish = 'POST /backups/serveros-panel/install-1/20261203-031700.tar.enc?uploadId=upload-0';
    // S3 can answer 200 with an error in the body: here the first time only.
    $bucket->fail = fn () => end($bucket->requests) === $finish && count(array_keys($bucket->requests, $finish)) === 1 ? Http::response('<Error><Code>InternalError</Code></Error>') : null;

    $data = SealedBackups::tar(random_bytes(200 * 1024));
    $sent = $offsite->send(SealedBackups::stream($data), offsiteDestination(Workspace::factory()->create())->settings, $made['public'], PanelOffsite::folder('install-1'), '20261203-031700');
    $puts = collect($bucket->requests)->filter(fn ($r) => str_starts_with($r, 'PUT'));
    expect(SealedBackups::open($bucket->objects[$sent['key']], $made['key']))->toBe($data)
        ->and(array_keys($bucket->requests, $finish))->toHaveCount(2)
        ->and(collect($bucket->requests)->filter(fn ($r) => str_starts_with($r, 'DELETE')))->toBeEmpty()
        ->and($puts->count())->toBe($puts->unique()->count());
});

test('starting an upload is tried again, like each part', function () {
    $bucket = FakeS3Bucket::fake();
    $made = PanelBackupCipher::makeKey();
    $offsite = new PanelOffsite(app(HostResolver::class), 64 * 1024);
    $start = 'POST /backups/serveros-panel/install-1/20261203-031700.tar.enc?uploads=';
    $bucket->fail = fn () => end($bucket->requests) === $start && count(array_keys($bucket->requests, $start)) === 1 ? Http::response('<Error><Code>InternalError</Code></Error>', 500) : null;

    $data = SealedBackups::tar(random_bytes(200 * 1024));
    $sent = $offsite->send(SealedBackups::stream($data), offsiteDestination(Workspace::factory()->create())->settings, $made['public'], PanelOffsite::folder('install-1'), '20261203-031700');
    expect(SealedBackups::open($bucket->objects[$sent['key']], $made['key']))->toBe($data)
        ->and(array_keys($bucket->requests, $start))->toHaveCount(2)
        ->and(collect($bucket->requests)->filter(fn ($r) => str_starts_with($r, 'DELETE')))->toBeEmpty();
});

test('an upload that finished while its answer was lost counts as sent, and isn’t called off', function () {
    $bucket = FakeS3Bucket::fake();
    $made = PanelBackupCipher::makeKey();
    $settings = offsiteDestination(Workspace::factory()->create())->settings;
    $offsite = new PanelOffsite(app(HostResolver::class), 64 * 1024);
    $key = 'backups/serveros-panel/install-1/20261203-031700.tar.enc';
    $finish = "POST /{$key}?uploadId=upload-0";
    $bucket->fail = function () use ($bucket, $finish, $key) {
        if (end($bucket->requests) !== $finish || count(array_keys($bucket->requests, $finish)) > 1) {
            return null;
        }
        // The bucket puts the parts together, but its answer never arrives; trying again gets NoSuchUpload.
        $parts = $bucket->uploads['upload-0'];
        ksort($parts);
        $bucket->objects[$key] = implode('', $parts);
        unset($bucket->uploads['upload-0']);

        return Http::failedConnection();
    };

    $data = SealedBackups::tar(random_bytes(200 * 1024));
    $sent = $offsite->send(SealedBackups::stream($data), $settings, $made['public'], PanelOffsite::folder('install-1'), '20261203-031700');
    expect($sent['key'])->toBe($key)
        ->and(SealedBackups::open($bucket->objects[$key], $made['key']))->toBe($data)
        ->and(array_keys($bucket->requests, $finish))->toHaveCount(3)
        ->and(collect($bucket->requests)->contains(fn ($r) => str_starts_with($r, 'GET ')))->toBeTrue()
        ->and(collect($bucket->requests)->filter(fn ($r) => str_starts_with($r, 'DELETE')))->toBeEmpty();

    // Finishing fails every time and the backup isn't there at its size: the upload is called
    // off, with finishing's own error, even when the list fails too.
    $next = 'backups/serveros-panel/install-1/20261204-031700.tar.enc';
    $finishFails = fn (Request $request, array $query) => $request->method() === 'POST' && isset($query['uploadId']) ? Http::response('<Error><Code>InternalError</Code></Error>', 500) : null;
    foreach ([
        [[$next.'.old' => str_repeat('x', strlen($bucket->objects[$key]))], $finishFails],
        [[$next => 'an older one, of another size'], $finishFails],
        [[], fn (Request $request, array $query) => $request->method() === 'GET' ? Http::response('<Error><Code>AccessDenied</Code></Error>', 403) : $finishFails($request, $query)],
    ] as [$there, $fail]) {
        [$bucket->objects, $bucket->requests, $bucket->fail] = [$there, [], $fail];
        expect(fn () => $offsite->send(SealedBackups::stream($data), $settings, $made['public'], PanelOffsite::folder('install-1'), '20261204-031700'))
            ->toThrow(RuntimeException::class, 'The storage answered HTTP 500.');
        expect($bucket->objects)->toBe($there)
            ->and($bucket->requests)->toContain('GET /?list-type=2&prefix='.rawurlencode($next))
            ->and(collect($bucket->requests)->contains(fn ($r) => str_starts_with($r, "DELETE /{$next}?uploadId=")))->toBeTrue()
            ->and($bucket->uploads)->toBe([]);
    }
});

test('discarding a backup is tried again, so one passing error doesn’t leave it there', function () {
    $bucket = FakeS3Bucket::fake();
    $key = 'backups/serveros-panel/install-1/20261203-031700.tar.enc';
    $bucket->objects = [$key => 'a backup'];
    $bucket->fail = fn () => count($bucket->requests) === 1 ? Http::response('<Error><Code>ServiceUnavailable</Code></Error>', 503) : null;

    (new PanelOffsite(app(HostResolver::class)))->discard(offsiteDestination(Workspace::factory()->create())->settings, PanelOffsite::folder('install-1'), '20261203-031700');
    expect($bucket->objects)->toBe([])
        ->and($bucket->requests)->toBe(["DELETE /{$key}", "DELETE /{$key}"]);
});

test('a backup that doesn’t get there removes nothing, and a part that fails, however it fails, calls the upload off', function () {
    $bucket = FakeS3Bucket::fake();
    $made = PanelBackupCipher::makeKey();
    $settings = offsiteDestination(Workspace::factory()->create())->settings;
    $offsite = new PanelOffsite(app(HostResolver::class), 64 * 1024);

    $bucket->fail = fn (Request $request) => $request->method() === 'PUT' ? Http::response('<Error><Code>AccessDenied</Code></Error>', 403) : null;
    expect(fn () => $offsite->send(SealedBackups::stream(SealedBackups::tar('x')), $settings, $made['public'], PanelOffsite::folder('install-1'), '20261203-031700'))
        ->toThrow(RuntimeException::class, 'The keys can\'t write to panel-test.');
    expect($bucket->objects)->toBe([])
        ->and(collect($bucket->requests)->filter(fn ($r) => str_starts_with($r, 'PUT'))->count())->toBe(3);

    $bucket->requests = [];
    $bucket->fail = fn (Request $request, array $query) => ($query['partNumber'] ?? null) === '2' ? throw new LogicException('not an HTTP error') : null;
    expect(fn () => $offsite->send(SealedBackups::stream(SealedBackups::tar(random_bytes(200 * 1024))), $settings, $made['public'], PanelOffsite::folder('install-1'), '20261203-031700'))
        ->toThrow(LogicException::class, 'not an HTTP error');
    expect($bucket->requests)->toContain('DELETE /backups/serveros-panel/install-1/20261203-031700.tar.enc?uploadId=upload-0')
        ->and($bucket->uploads)->toBe([]);

    expect(fn () => $offsite->send(SealedBackups::stream(SealedBackups::tar('x')), $settings, $made['public'], PanelOffsite::folder('install-1'), '../etc'))
        ->toThrow(RuntimeException::class, '../etc isn’t a backup’s name.');
});

test('a backup that was sent is discarded alone, and every other object stays', function () {
    $bucket = FakeS3Bucket::fake();
    $made = PanelBackupCipher::makeKey();
    $settings = offsiteDestination(Workspace::factory()->create(), prefix: 'team')->settings;
    $bucket->objects = [
        'team/serveros-panel/install-1/20261101-031700.tar.enc' => 'an older backup',
        'team/serveros-panel/install-1/notes.txt' => 'not a backup',
        'team/serveros-panel/install-10/20261203-031700.tar.enc' => 'another install, same name',
        'team/acme/game-box/docker-mc/snapshot.tar.gz' => 'a machine backup',
    ];
    $others = $bucket->objects;
    $offsite = new PanelOffsite(app(HostResolver::class), 64 * 1024);
    $folder = PanelOffsite::folder('install-1');

    $kept = SealedBackups::tar('the backup that was read whole');
    $bad = SealedBackups::tar('the backup that wasn’t');
    $offsite->send(SealedBackups::stream($kept), $settings, $made['public'], $folder, '20261202-031700');
    $sent = $offsite->send(SealedBackups::stream($bad), $settings, $made['public'], $folder, '20261203-031700');
    expect($bucket->objects)->toHaveCount(6)->toHaveKey($sent['key']);

    $bucket->requests = [];
    $offsite->discard($settings, $folder, '20261203-031700');

    expect($bucket->requests)->toBe(['DELETE /team/serveros-panel/install-1/20261203-031700.tar.enc'])
        ->and($bucket->objects)->not->toHaveKey($sent['key'])
        ->and(array_keys($bucket->objects))->toEqualCanonicalizing([...array_keys($others), 'team/serveros-panel/install-1/20261202-031700.tar.enc'])
        ->and(array_intersect_key($bucket->objects, $others))->toBe($others)
        ->and(SealedBackups::open($bucket->objects['team/serveros-panel/install-1/20261202-031700.tar.enc'], $made['key']))->toBe($kept);
});

test('discarding a backup that isn’t there removes nothing and isn’t an error', function () {
    $bucket = FakeS3Bucket::fake();
    $settings = offsiteDestination(Workspace::factory()->create())->settings;
    $bucket->objects = [
        'backups/serveros-panel/install-1/20261202-031700.tar.enc' => 'a backup',
        'backups/serveros-panel/install-10/20261203-031700.tar.enc' => 'another install, same name',
    ];
    $before = $bucket->objects;

    // Without a prefix the key starts at the folder, and S3 answers 204 for a key that isn't there.
    $settings['prefix'] = '';
    (new PanelOffsite(app(HostResolver::class)))->discard($settings, PanelOffsite::folder('install-1'), '20261203-031700');
    expect($bucket->requests)->toBe(['DELETE /serveros-panel/install-1/20261203-031700.tar.enc']);

    $settings['prefix'] = 'backups';
    (new PanelOffsite(app(HostResolver::class)))->discard($settings, PanelOffsite::folder('install-1'), '20261203-031700');
    expect($bucket->objects)->toBe($before);
});

test('a backup is only discarded by its own name, and the bucket’s errors are said, not swallowed', function () {
    $bucket = FakeS3Bucket::fake();
    $settings = offsiteDestination(Workspace::factory()->create())->settings;
    $key = 'backups/serveros-panel/install-1/20261203-031700.tar.enc';
    $bucket->objects = [$key => 'a backup'];
    $offsite = new PanelOffsite(app(HostResolver::class));
    $folder = PanelOffsite::folder('install-1');

    // Not a backup's name: nothing is asked of the bucket, so a folder or a path can't be removed.
    foreach (['../etc', '20261203-031700.tar.enc', '20261203', '', '*'] as $stamp) {
        expect(fn () => $offsite->discard($settings, $folder, $stamp))
            ->toThrow(RuntimeException::class, "{$stamp} isn’t a backup’s name.");
    }
    expect($bucket->requests)->toBe([]);

    $bucket->fail = fn (Request $request) => $request->method() === 'DELETE' ? Http::response('<Error><Code>AccessDenied</Code></Error>', 403) : null;
    expect(fn () => $offsite->discard($settings, $folder, '20261203-031700'))
        ->toThrow(RuntimeException::class, 'The keys can\'t write to panel-test.');

    $bucket->fail = fn (Request $request) => $request->method() === 'DELETE' ? Http::response('<Error><Code>NoSuchBucket</Code></Error>', 404) : null;
    expect(fn () => $offsite->discard($settings, $folder, '20261203-031700'))
        ->toThrow(RuntimeException::class, 'There\'s no bucket called panel-test there.');

    $bucket->fail = fn () => throw new ConnectionException('timed out');
    expect(fn () => $offsite->discard($settings, $folder, '20261203-031700'))
        ->toThrow(RuntimeException::class, 'Couldn\'t reach storage.example.com.');

    // Each failed answer left the backup where it was.
    expect($bucket->objects)->toBe([$key => 'a backup']);
});
