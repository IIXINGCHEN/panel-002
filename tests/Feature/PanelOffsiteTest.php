<?php

use App\Models\Activity;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\SelfHostedEntitlements;
use App\Support\Updates\PanelBackupCipher;
use App\Support\Updates\PanelBackups;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\SealedBackups;

beforeEach(function () {
    config()->set('serveros.install.docker', true);
    config(['serveros.edition' => 'self-hosted']);
    app()->forgetInstance(Entitlements::class);
    app()->singleton(Entitlements::class, fn () => new SelfHostedEntitlements);
    DB::table('install_identity')->insertOrIgnore(['id' => 1, 'install_id' => 'install-1', 'created_at' => now()]);
    DB::table('install_identity')->where('id', 1)->update(['set_up_at' => now(), 'install_id' => 'install-1']);
});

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

test('a new recovery key is used only once it’s pasted back, and is never kept', function () {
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
        ->and(json_encode(DB::table('sessions')->get()))->not->toContain($secret)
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
