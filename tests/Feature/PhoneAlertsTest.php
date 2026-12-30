<?php

use App\Jobs\SendPush;
use App\Models\AccountEvent;
use App\Models\Machine;
use App\Models\PushDevice;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Admin\Impersonation;
use App\Support\Integrations\Chat\ChatAlert;
use App\Support\Monitors\AlertKinds;
use App\Support\Monitors\MonitorAlerts;
use App\Support\Push\Apns;
use App\Support\Push\ApnsBusy;
use App\Support\Push\PushDevices;
use App\Support\Push\PushMessage;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ApnsRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

/** @return array{private: string, public: string} */
function apnsKey(): array
{
    static $pair = null;
    if ($pair === null) {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($key, $private);
        $pair = ['private' => $private, 'public' => openssl_pkey_get_details($key)['key']];
    }

    return $pair;
}

function pushOn(): void
{
    config()->set('push.apns', ['private_key' => base64_encode(apnsKey()['private']), 'key_id' => 'KEY1234567', 'team_id' => 'TEAM123456', 'apps' => ['com.serveros.app', 'com.serveros.app.preview']]);
}

function phoneFor(User $user, string $token = 'ab', array $more = []): PushDevice
{
    $token = str_pad($token, 64, '0');

    return PushDevice::query()->create(['user_id' => $user->id, 'token_hash' => hash('sha256', $token), 'token' => $token, 'app' => 'com.serveros.app', 'sandbox' => false, 'name' => 'iPhone', ...$more]);
}

function offlineAlert(Workspace $workspace, string $event = 'machine.offline', bool $bad = true): void
{
    $machine = $workspace->machines()->first() ?? Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    app(MonitorAlerts::class)->notify($workspace, $event, $bad ? 'web-1 is offline' : 'web-1 is back online', [$bad ? 'It stopped reporting 5 minutes ago.' : 'It’s reporting again.'],
        $workspace->url('/machines/'.$machine->id), $bad, 'Open the machine', ['machine' => ['id' => $machine->id, 'name' => 'web-1']]);
}

beforeEach(function () {
    Notification::fake();
});

test('an alert reaches the phones of the people who get them, signed for Apple, saying nothing private while locked', function () {
    pushOn();
    Http::fake(['api.push.apple.com/*' => Http::response('', 200)]);
    $workspace = Workspace::factory()->create();
    $device = phoneFor($workspace->owner);
    phoneFor(User::factory()->create(), 'cd');

    offlineAlert($workspace);

    Http::assertSentCount(1);
    Http::assertSent(function (ApnsRequest $request) use ($workspace, $device) {
        $machine = $workspace->machines()->first();
        $token = str_replace('bearer ', '', $request->header('Authorization')[0]);
        $claims = JWT::decode($token, new Key(apnsKey()['public'], 'ES256'));
        $body = $request->data();

        expect($request->url())->toBe('https://api.push.apple.com/3/device/'.$device->token)
            ->and($claims->iss)->toBe('TEAM123456')
            ->and(json_decode(JWT::urlsafeB64Decode(explode('.', $token)[0]), true))->toMatchArray(['alg' => 'ES256', 'kid' => 'KEY1234567'])
            ->and($request->header('apns-topic'))->toBe(['com.serveros.app'])
            ->and($request->header('apns-push-type'))->toBe(['alert'])
            ->and($request->header('apns-priority'))->toBe(['10'])
            ->and(strlen($request->header('apns-collapse-id')[0]))->toBeLessThanOrEqual(64)
            ->and($body['aps'])->toMatchArray([
                'alert' => ['title' => 'Machine offline', 'body' => 'web-1 is offline. It stopped reporting 5 minutes ago.'],
                'category' => 'alert', 'sound' => 'default', 'badge' => 1,
            ])
            ->and($body['path'])->toBe(parse_url($workspace->url('/machines/'.$machine->id), PHP_URL_PATH));

        return true;
    });
    expect($device->refresh()->last_sent_at)->not->toBeNull();
});

test('the alert that says it’s fixed takes the place of the one that said it broke, without a sound', function () {
    pushOn();
    Http::fake(['*' => Http::response('', 200)]);
    $workspace = Workspace::factory()->create();
    phoneFor($workspace->owner);

    offlineAlert($workspace);
    offlineAlert($workspace, 'machine.online', false);

    [$broke, $fixed] = Http::recorded()->map(fn (array $pair) => $pair[0])->all();
    expect($fixed->header('apns-collapse-id'))->toBe($broke->header('apns-collapse-id'))
        ->and($fixed->data()['aps'])->toMatchArray(['alert' => ['title' => 'Machine back online', 'body' => 'web-1 is back online. It’s reporting again.'], 'interruption-level' => 'passive'])
        ->and($fixed->data()['aps'])->not->toHaveKey('sound');
});

test('who gets alerts on a phone follows their role, their own choice and what the workspace muted', function (string $role, ?string $choice, array $muted, int $problems, int $fixed) {
    pushOn();
    Queue::fake();
    $workspace = Workspace::factory()->create(['alert_muted' => $muted]);
    $person = User::factory()->create();
    $workspace->members()->attach($person, ['role' => $role, 'alert_phone' => $choice, 'alert_emails' => 'none']);
    phoneFor($person);

    offlineAlert($workspace);
    Queue::assertPushed(SendPush::class, $problems);
    offlineAlert($workspace, 'machine.online', false);
    Queue::assertPushed(SendPush::class, $problems + $fixed);
})->with([
    'an admin' => ['admin', null, [], 1, 1],
    'only problems' => ['admin', 'problems', [], 1, 0],
    'none' => ['admin', 'none', [], 0, 0],
    'a member' => ['member', null, [], 0, 0],
    'the kind is muted' => ['admin', null, ['machines'], 0, 0],
]);

test('nothing goes to phones without Apple’s key, for finished deploys, or for a quiet edit', function () {
    Queue::fake();
    $workspace = Workspace::factory()->create();
    phoneFor($workspace->owner);
    offlineAlert($workspace);
    Queue::assertNothingPushed();

    pushOn();
    app(MonitorAlerts::class)->deployNotice($workspace, 'shop deployed', [], $workspace->url('/activity'), false);
    app(MonitorAlerts::class)->resolvedQuietly($workspace, 'monitor.up', 'Shop is back up', [], $workspace->url('/monitors/1'), 'Open', ['monitor' => ['id' => 1]]);
    Queue::assertNotPushed(SendPush::class);
});

test('a phone whose app is gone is taken off, and one Apple can’t reach just now is tried again', function () {
    pushOn();
    $owner = User::factory()->create();
    $message = new PushMessage('Machine offline', 'web-1 is offline.', '/acme', 'machine:1');

    Http::fake(['*' => Http::sequence()->push(['reason' => 'Unregistered'], 410)->push(['reason' => 'TooManyRequests'], 429)->push(['reason' => 'InvalidProviderToken'], 403)]);
    $gone = phoneFor($owner);
    SendPush::dispatchSync($gone->id, $message);
    expect(PushDevice::query()->count())->toBe(0);

    $kept = phoneFor($owner, 'cd');
    expect(fn () => app(Apns::class)->send($kept, $message))->toThrow(ApnsBusy::class, 'Apple answered 429: TooManyRequests.');
    // The panel's own key being wrong is no reason to drop anyone's phone.
    expect(fn () => app(Apns::class)->send($kept, $message))->toThrow(RuntimeException::class, '403: InvalidProviderToken');
    expect(PushDevice::query()->count())->toBe(1);
});

test('a failure to reach Apple never names the phone’s token', function () {
    pushOn();
    $device = phoneFor(User::factory()->create(), 'ef');
    Http::fake(fn (ApnsRequest $request) => throw new ConnectionException('cURL error 28 for '.$request->url()));

    try {
        app(Apns::class)->send($device, new PushMessage('Hi', 'There.', '/', 'x'));
        $this->fail('It should have thrown.');
    } catch (ApnsBusy $e) {
        expect($e->getMessage())->toBe('Couldn’t reach Apple’s push service.');
    }
});

test('a test build’s phone is reached through Apple’s sandbox', function () {
    pushOn();
    Http::fake(['*' => Http::response('', 200)]);
    app(Apns::class)->send(phoneFor(User::factory()->create(), more: ['sandbox' => true, 'app' => 'com.serveros.app.preview']), new PushMessage('Hi', 'There.', '/', 'x'));

    Http::assertSent(fn (ApnsRequest $r) => str_starts_with($r->url(), 'https://api.sandbox.push.apple.com/3/device/') && $r->header('apns-topic') === ['com.serveros.app.preview']);
});

test('turning alerts on keeps the phone for this sign-in, sends one alert back, and signing out stops them', function () {
    pushOn();
    Http::fake(['*' => Http::response('', 200)]);
    $user = User::factory()->create();
    $phone = ['token' => str_repeat('AB', 32), 'app' => 'com.serveros.app', 'sandbox' => false, 'name' => 'iPhone'];

    $this->actingAs($user)->postJson('/settings/phone-alerts', [...$phone, 'asked' => true])->assertOk()->assertJson(['on' => true]);
    $device = PushDevice::query()->sole();
    expect($device)->user_id->toBe($user->id)->token->toBe(str_repeat('ab', 32))
        ->and(DB::table('push_devices')->value('token'))->not->toContain('abab');
    Http::assertSent(fn (ApnsRequest $r) => $r->data()['aps']['alert']['title'] === 'Alerts are on');

    // The app checks in each time it starts: no second phone, no second alert, nothing more in the account's log.
    $this->postJson('/settings/phone-alerts', $phone)->assertOk();
    expect(PushDevice::query()->count())->toBe(1);
    Http::assertSentCount(1);

    // Apple gave the phone a new token: the old one goes.
    $this->postJson('/settings/phone-alerts', [...$phone, 'token' => str_repeat('cd', 32)])->assertOk();
    expect(PushDevice::query()->sole()->token)->toBe(str_repeat('cd', 32));

    $this->post('/logout');
    expect(PushDevice::query()->count())->toBe(0);
    expect(AccountEvent::query()->where('user_id', $user->id)->where('event', 'phone_alerts.on')->first()->meta)->toMatchArray(['name' => 'iPhone']);
});

test('turning alerts off stops them on this phone only', function () {
    pushOn();
    Http::fake(['*' => Http::response('', 200)]);
    $user = User::factory()->create();
    $other = phoneFor($user, 'ff');
    $this->actingAs($user)->postJson('/settings/phone-alerts', ['token' => str_repeat('ab', 32), 'app' => 'com.serveros.app', 'sandbox' => false])->assertOk();

    $this->deleteJson('/settings/phone-alerts')->assertOk()->assertJson(['on' => false]);
    expect(PushDevice::query()->sole()->id)->toBe($other->id);
    // Off already: nothing to do.
    $this->deleteJson('/settings/phone-alerts')->assertOk();
    expect(AccountEvent::query()->where('event', 'phone_alerts.off')->count())->toBe(1);
});

test('a phone that signs in as someone else gets that person’s alerts, and no longer the first one’s', function () {
    pushOn();
    Http::fake(['*' => Http::response('', 200)]);
    [$first, $second] = User::factory()->count(2)->create();
    $phone = ['token' => str_repeat('ab', 32), 'app' => 'com.serveros.app', 'sandbox' => false];

    $this->actingAs($first)->postJson('/settings/phone-alerts', $phone)->assertOk();
    $old = session(PushDevices::SESSION);
    $this->flushSession();
    $this->actingAs($second)->postJson('/settings/phone-alerts', $phone)->assertOk();
    expect(PushDevice::query()->sole()->user_id)->toBe($second->id);

    // The first person's old sign-in ending later doesn't take the second one's alerts away.
    PushDevices::forgetSession(base64_encode((string) json_encode([PushDevices::SESSION => $old])));
    expect(PushDevice::query()->count())->toBe(1);
});

test('signing a phone out from somewhere else stops its alerts', function () {
    pushOn();
    $user = User::factory()->create();
    $here = phoneFor($user, 'aa');
    $lost = phoneFor($user, 'bb');

    PushDevices::forgetSession(base64_encode((string) json_encode([PushDevices::SESSION => [$lost->id, $user->id]])));
    expect(PushDevice::query()->pluck('id')->all())->toBe([$here->id]);

    // "Sign out everywhere else" keeps the phone it's pressed on.
    phoneFor($user, 'cc');
    $this->actingAs($user)->withSession([PushDevices::SESSION => [$here->id, $user->id]])->delete('/settings/sessions')->assertRedirect();
    expect(PushDevice::query()->pluck('id')->all())->toBe([$here->id]);

    $user->signOutEverywhere();
    expect(PushDevice::query()->count())->toBe(0);
});

test('only a phone with our app can be added, only when the panel can send, and never by staff viewing an account', function () {
    $user = User::factory()->create();
    $phone = ['token' => str_repeat('ab', 32), 'app' => 'com.serveros.app', 'sandbox' => false];
    $this->postJson('/settings/phone-alerts', $phone)->assertUnauthorized();
    $this->actingAs($user)->postJson('/settings/phone-alerts', $phone)->assertNotFound();

    pushOn();
    $this->postJson('/settings/phone-alerts', [...$phone, 'app' => 'com.someone.else'])->assertJsonValidationErrors('app');
    $this->postJson('/settings/phone-alerts', [...$phone, 'token' => '../../3/device/x'])->assertJsonValidationErrors('token');
    $staff = User::factory()->create(['is_admin' => true]);
    $this->withSession([Impersonation::KEY => $staff->id])->postJson('/settings/phone-alerts', $phone)->assertForbidden();
    expect(PushDevice::query()->count())->toBe(0);
});

test('the profile page offers alerts once the panel can send them, and samples until then', function () {
    config()->set('serveros.mobile', true);
    $workspace = Workspace::factory()->create();
    $workspace->owner->forceFill(['dashboard_design' => 'new'])->save();
    $this->withoutVite()->actingAs($workspace->owner);
    $page = fn () => $this->get($workspace->url('/settings/profile'))->assertOk();

    $page()->assertInertia(fn (Assert $p) => $p->where('phoneAlerts', null)->has('pushTests', 5));

    pushOn();
    $page()->assertInertia(fn (Assert $p) => $p->where('phoneAlerts', ['on' => false, 'choice' => 'all'])->where('pushTests', null));

    $this->put($workspace->url('/settings/notifications'), ['alert_emails' => 'all', 'weekly_summary' => true, 'alert_phone' => 'problems'])->assertRedirect();
    $device = phoneFor($workspace->owner);
    $this->withSession([PushDevices::SESSION => [$device->id, $workspace->owner_id]]);
    $page()->assertInertia(fn (Assert $p) => $p->where('phoneAlerts', ['on' => true, 'choice' => 'problems']));

    // Saving the emails alone leaves the phone's choice.
    $this->put($workspace->url('/settings/notifications'), ['alert_emails' => 'none', 'weekly_summary' => true])->assertRedirect();
    $page()->assertInertia(fn (Assert $p) => $p->where('phoneAlerts.choice', 'problems'));
});

test('a phone alert says every kind in words, and only opens pages on the dashboard', function () {
    $workspace = Workspace::factory()->create();
    foreach (AlertKinds::EVENTS as $events) {
        foreach ($events as $event) {
            $title = PushMessage::fromAlert(new ChatAlert($workspace, $event, 'web-1', [], $workspace->url(), true, 'Open'))->title;
            expect($title)->not->toBe('Something needs a look', $event)->not->toContain('web-1');
        }
    }

    $line = PushMessage::fromAlert(ChatAlert::plain($workspace, 'security.vulnerability', 'CVE-2026-1 on web-1. '.$workspace->url('/updates'), $workspace->url('/updates')));
    expect($line->body)->toBe('CVE-2026-1 on web-1.')->and($line->path)->toBe(parse_url($workspace->url('/updates'), PHP_URL_PATH));

    $elsewhere = PushMessage::fromAlert(new ChatAlert($workspace, 'deploy.failed', str_repeat('long ', 200), [], 'https://evil.example/x', true, 'Open'));
    expect($elsewhere->path)->toBe(parse_url($workspace->url(), PHP_URL_PATH))->and(mb_strlen($elsewhere->body))->toBeLessThan(260);
});
