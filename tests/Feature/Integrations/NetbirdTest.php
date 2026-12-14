<?php

use App\Models\Activity;
use App\Models\Integration;
use App\Models\Machine;
use App\Models\NetbirdPeer;
use App\Models\Workspace;
use App\Support\Integrations\Netbird\NetbirdDevices;
use App\Support\Monitors\HostResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeNetbird;

beforeEach(function () {
    Sleep::fake();
    $this->withoutDefer();
    config()->set('serveros.edition', 'cloud');
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        protected function addresses(string $host): array
        {
            return ['93.184.215.14'];
        }
    });
    $this->netbird = FakeNetbird::install();
});

function netbirdConnect(Workspace $workspace, string $token = FakeNetbird::TOKEN, ?string $url = null): TestResponse
{
    $credentials = ['token' => $token];
    if ($url !== null) {
        $credentials['url'] = $url;
    }

    return test()->actingAs($workspace->owner)
        ->from($workspace->url('/integrations'))
        ->post($workspace->url('/integrations/connect/netbird'), ['credentials' => $credentials]);
}

function netbirdAccount(Workspace $workspace): Integration
{
    $credentials = ['token' => FakeNetbird::TOKEN, 'url' => 'https://api.netbird.io'];

    return $workspace->integrations()->create([
        'provider' => 'netbird',
        'label' => 'NetBird',
        'credentials' => $credentials,
        'fingerprint' => Integration::fingerprintOf('netbird', $credentials),
        'meta' => ['url' => 'https://api.netbird.io', 'peers' => 0],
        'status' => Integration::CONNECTED,
        'last_checked_at' => now(),
        'created_by' => $workspace->owner_id,
    ]);
}

/** @param  array<string, mixed>  $attributes */
function netbirdMachine(Workspace $workspace, string $name, array $attributes = []): Machine
{
    return Machine::factory()->for($workspace)->create(['name' => $name, 'ip_address' => '198.51.100.4', ...$attributes]);
}

test('connecting with a token lists the account’s peers, and the token never leaves the server', function () {
    $workspace = Workspace::factory()->create();
    $this->netbird->device('web-1', '100.64.0.9');

    netbirdConnect($workspace)->assertRedirect();

    $integration = Integration::query()->sole();
    expect($integration->provider)->toBe('netbird')
        ->and($integration->label)->toBe('NetBird')
        ->and($integration->meta)->toMatchArray(['url' => 'https://api.netbird.io', 'peers' => 1])
        ->and($integration->credential('token'))->toBe(FakeNetbird::TOKEN)
        ->and($integration->credential('url'))->toBe('https://api.netbird.io')
        ->and($this->netbird->called())->toBe(['GET peers'])
        ->and($this->netbird->calls[0]['auth'])->toBe('Token '.FakeNetbird::TOKEN)
        ->and(json_encode(Activity::query()->get()->toArray()))->not->toContain(FakeNetbird::TOKEN);

    $this->actingAs($workspace->owner)->get($workspace->url('/integrations/'.$integration->id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('integration.summary', '1 peer')
            ->where('provider.capabilities.0.key', 'netbird'));
    expect(json_encode($this->get($workspace->url('/integrations/'.$integration->id))->viewData('page')))->not->toContain(FakeNetbird::TOKEN);
});

test('a token NetBird turns down is never saved', function () {
    $workspace = Workspace::factory()->create();

    netbirdConnect($workspace, 'not-the-right-token-at-all')
        ->assertSessionHasErrors(['credentials.token' => 'NetBird turned these details down. Check they’re copied in full and still valid.']);

    expect(Integration::query()->count())->toBe(0);
});

test('a private management URL is refused unless MONITORS_ALLOW_PRIVATE is set', function () {
    $workspace = Workspace::factory()->create();

    netbirdConnect($workspace, url: 'https://10.0.0.5')->assertSessionHasErrors('credentials.url');
    expect(Integration::query()->count())->toBe(0);
    Http::assertNothingSent();

    config()->set(['serveros.edition' => 'self-hosted', 'monitors.allow_private' => true]);
    netbirdConnect($workspace, url: 'https://10.0.0.5')->assertSessionHasNoErrors();

    expect(Integration::query()->sole()->credential('url'))->toBe('https://10.0.0.5')
        ->and($this->netbird->calls[0]['host'])->toBe('10.0.0.5');
});

test('a redirect from the management address is never followed', function () {
    $workspace = Workspace::factory()->create();
    $this->netbird->failNext('GET', 'peers', 302, [], ['Location' => 'https://elsewhere.example/api/peers']);

    netbirdConnect($workspace, url: 'https://netbird.example.com')->assertSessionHasErrors('credentials.url');

    expect(Integration::query()->count())->toBe(0)
        ->and($this->netbird->calls)->toHaveCount(1);
});

test('account page lists peers and matches machines by peer address, connection IP and hostname', function () {
    $workspace = Workspace::factory()->create();
    $account = netbirdAccount($workspace);

    $byAddress = netbirdMachine($workspace, 'web-1', ['facts' => ['hostname' => 'web-1', 'interfaces' => [['name' => 'eth0', 'addresses' => ['100.64.0.11/32']]]]]);
    $byConnection = netbirdMachine($workspace, 'db-1', ['ip_address' => '203.0.113.9', 'facts' => ['hostname' => 'db-1', 'interfaces' => []]]);
    $byHostname = netbirdMachine($workspace, 'cache-1', ['facts' => ['hostname' => 'cache-1', 'interfaces' => []]]);

    $this->netbird->device('web-1', '100.64.0.11', ['connection_ip' => '198.51.100.98']);
    $this->netbird->device('db-host', '100.64.0.12', ['connection_ip' => '203.0.113.9']);
    $this->netbird->device('cache-1', '100.64.0.14', ['connection_ip' => '198.51.100.99']);

    $props = app(NetbirdDevices::class)->accountProps($account);
    $peers = collect($props['peers'])->keyBy('hostname');

    expect($peers)->toHaveCount(3)
        ->and($peers['web-1']['machine']['id'])->toBe($byAddress->id)
        ->and($peers['web-1']['linkedBy'])->toBe(NetbirdPeer::ADDRESS)
        ->and($peers['db-host']['machine']['id'])->toBe($byConnection->id)
        ->and($peers['db-host']['linkedBy'])->toBe(NetbirdPeer::CONNECTION)
        ->and($peers['cache-1']['machine']['id'])->toBe($byHostname->id)
        ->and($peers['cache-1']['linkedBy'])->toBe(NetbirdPeer::HOSTNAME)
        ->and($props['error'])->toBeNull()
        ->and($account->fresh()->meta['peers'])->toBe(3);
});

test('ambiguous peer matches do not link the wrong machine', function () {
    $workspace = Workspace::factory()->create();
    $account = netbirdAccount($workspace);

    $dup = netbirdMachine($workspace, 'dup', ['ip_address' => '198.51.100.5', 'facts' => ['hostname' => 'dup', 'interfaces' => []]]);
    $this->netbird->device('dup', '100.64.0.30', ['connection_ip' => '198.51.100.99']);
    $this->netbird->device('dup', '100.64.0.31', ['connection_ip' => '198.51.100.98']);

    $byAddress = netbirdMachine($workspace, 'address-host', ['facts' => ['hostname' => 'address-host', 'interfaces' => [['name' => 'eth0', 'addresses' => ['100.64.0.21/32']]]]]);
    $byName = netbirdMachine($workspace, 'name-host', ['facts' => ['hostname' => 'name-host', 'interfaces' => []]]);
    $this->netbird->device('name-host', '100.64.0.21', ['connection_ip' => '198.51.100.97']);

    app(NetbirdDevices::class)->sync($account);

    expect(NetbirdPeer::query()->whereNull('machine_id')->count())->toBe(2)
        ->and(NetbirdPeer::query()->where('machine_id', $byAddress->id)->value('linked_by'))->toBe(NetbirdPeer::ADDRESS)
        ->and(NetbirdPeer::query()->where('machine_id', $byName->id)->exists())->toBeFalse()
        ->and(NetbirdPeer::query()->where('machine_id', $dup->id)->exists())->toBeFalse();
});

test('a shared connection IP never takes the machine whose peer address is on it', function () {
    $workspace = Workspace::factory()->create();
    $account = netbirdAccount($workspace);
    $server = netbirdMachine($workspace, 'server', ['ip_address' => '203.0.113.9', 'facts' => ['hostname' => 'server', 'interfaces' => [['name' => 'eth0', 'addresses' => ['100.64.0.11/32']]]]]);

    // The laptop shares the server's public IP and comes first in the list.
    $this->netbird->device('laptop', '100.64.0.50', ['connection_ip' => '203.0.113.9']);
    $this->netbird->device('server', '100.64.0.11', ['connection_ip' => '203.0.113.9']);

    app(NetbirdDevices::class)->sync($account);

    expect(NetbirdPeer::query()->where('hostname', 'server')->value('machine_id'))->toBe($server->id)
        ->and(NetbirdPeer::query()->where('hostname', 'server')->value('linked_by'))->toBe(NetbirdPeer::ADDRESS)
        ->and(NetbirdPeer::query()->where('hostname', 'laptop')->value('machine_id'))->toBeNull();
});

test('a shared connection-IP link is corrected when the peer the machine belongs to appears', function () {
    $workspace = Workspace::factory()->create();
    $account = netbirdAccount($workspace);
    $server = netbirdMachine($workspace, 'server', ['ip_address' => '203.0.113.9', 'facts' => ['hostname' => 'server', 'interfaces' => [['name' => 'eth0', 'addresses' => ['100.64.0.11/32']]]]]);

    $this->netbird->device('laptop', '100.64.0.50', ['connection_ip' => '203.0.113.9']);
    app(NetbirdDevices::class)->sync($account);
    expect(NetbirdPeer::query()->where('hostname', 'laptop')->value('machine_id'))->toBe($server->id)
        ->and(NetbirdPeer::query()->where('hostname', 'laptop')->value('linked_by'))->toBe(NetbirdPeer::CONNECTION);

    $this->netbird->device('server', '100.64.0.11', ['connection_ip' => '203.0.113.9']);
    app(NetbirdDevices::class)->sync($account);

    expect(NetbirdPeer::query()->where('hostname', 'server')->value('machine_id'))->toBe($server->id)
        ->and(NetbirdPeer::query()->where('hostname', 'server')->value('linked_by'))->toBe(NetbirdPeer::ADDRESS)
        ->and(NetbirdPeer::query()->where('hostname', 'laptop')->value('machine_id'))->toBeNull()
        ->and(NetbirdPeer::query()->where('hostname', 'laptop')->value('linked_by'))->toBeNull();
});

test('a connection IP shared with an address-linked peer never links another machine', function () {
    $workspace = Workspace::factory()->create();
    $account = netbirdAccount($workspace);
    $own = netbirdMachine($workspace, 'own', ['facts' => ['hostname' => 'own', 'interfaces' => [['name' => 'eth0', 'addresses' => ['100.64.0.11/32']]]]]);
    $other = netbirdMachine($workspace, 'other', ['ip_address' => '203.0.113.9', 'facts' => ['hostname' => 'other', 'interfaces' => []]]);

    // The laptop is the machine whose address it carries; the desktop shares
    // its NAT, so that public IP says nothing about the other machine either.
    $this->netbird->device('own', '100.64.0.11', ['connection_ip' => '203.0.113.9']);
    $this->netbird->device('desktop', '100.64.0.12', ['connection_ip' => '203.0.113.9']);

    app(NetbirdDevices::class)->sync($account);

    expect(NetbirdPeer::query()->where('hostname', 'own')->value('machine_id'))->toBe($own->id)
        ->and(NetbirdPeer::query()->where('hostname', 'own')->value('linked_by'))->toBe(NetbirdPeer::ADDRESS)
        ->and(NetbirdPeer::query()->where('hostname', 'desktop')->value('machine_id'))->toBeNull()
        ->and(NetbirdPeer::query()->where('hostname', 'desktop')->value('linked_by'))->toBeNull()
        ->and(NetbirdPeer::query()->where('machine_id', $other->id)->exists())->toBeFalse();
});

test('a refresh that finds the same links does not write them again', function () {
    $workspace = Workspace::factory()->create();
    $account = netbirdAccount($workspace);
    $machine = netbirdMachine($workspace, 'web-1', ['facts' => ['hostname' => 'web-1', 'interfaces' => [['name' => 'eth0', 'addresses' => ['100.64.0.11/32']]]]]);
    $this->netbird->device('web-1', '100.64.0.11');

    app(NetbirdDevices::class)->sync($account);

    $dirty = [];
    NetbirdPeer::updating(function (NetbirdPeer $peer) use (&$dirty): void {
        $dirty = [...$dirty, ...array_keys($peer->getDirty())];
    });

    try {
        app(NetbirdDevices::class)->sync($account);
    } finally {
        NetbirdPeer::flushEventListeners();
    }

    expect(NetbirdPeer::query()->sole()->machine_id)->toBe($machine->id)
        ->and($dirty)->not->toContain('machine_id')
        ->and($dirty)->not->toContain('linked_by');
});

test('a reply that is not a JSON peer list is an error and keeps the peers already synced', function () {
    $workspace = Workspace::factory()->create();
    $account = netbirdAccount($workspace);
    $peer = $this->netbird->device('web-1', '100.64.0.11');
    app(NetbirdDevices::class)->sync($account);

    // HTML, an empty JSON object, and an object keyed like a list: only a real
    // JSON array is a peer list.
    foreach (['<!doctype html><title>Sign in</title>', '{}', '{"0":{"id":"'.$peer.'"}}'] as $body) {
        $this->netbird->failNext('GET', 'peers', 200, $body);
        $props = app(NetbirdDevices::class)->accountProps($account);

        expect($props['error'])->toBe('NetBird didn’t answer with a peer list. Check the management address is its API.')
            ->and($props['peers'])->toHaveCount(1)
            ->and(NetbirdPeer::query()->count())->toBe(1)
            ->and($account->fresh()->meta['peers'])->toBe(1);
    }

    $this->netbird->peers = [];
    $props = app(NetbirdDevices::class)->accountProps($account);

    expect($props['error'])->toBeNull()
        ->and($props['peers'])->toBe([])
        ->and(NetbirdPeer::query()->count())->toBe(0)
        ->and($account->fresh()->meta['peers'])->toBe(0);
});

test('a peer list with an entry that has no usable id is refused whole', function () {
    $workspace = Workspace::factory()->create();
    $account = netbirdAccount($workspace);
    $this->netbird->device('web-1', '100.64.0.11');
    app(NetbirdDevices::class)->sync($account);

    $this->netbird->failNext('GET', 'peers', 200, [
        ['id' => 'p000001', 'hostname' => 'web-1'],
        ['hostname' => 'no-id'],
        ['id' => '', 'hostname' => 'blank-id'],
        ['id' => 7, 'hostname' => 'number-id'],
    ]);
    $props = app(NetbirdDevices::class)->accountProps($account);

    expect($props['error'])->toBe('NetBird answered with a peer that has no usable id. Nothing was changed.')
        ->and($props['peers'])->toHaveCount(1)
        ->and($props['peers'][0]['hostname'])->toBe('web-1')
        ->and(NetbirdPeer::query()->count())->toBe(1);
});

test('a management server answering HTML is not connected', function () {
    $workspace = Workspace::factory()->create();
    $this->netbird->failNext('GET', 'peers', 200, '<!doctype html><title>Sign in</title>');

    netbirdConnect($workspace, url: 'https://netbird.example.com')->assertSessionHasErrors('credentials.url');

    expect(Integration::query()->count())->toBe(0);
});

test('a peer another refresh inserted meanwhile is updated instead of failing the refresh', function () {
    $workspace = Workspace::factory()->create();
    $account = netbirdAccount($workspace);
    $peer = $this->netbird->device('web-1', '100.64.0.11');

    $once = true;
    NetbirdPeer::creating(function (NetbirdPeer $row) use (&$once, $account, $peer): void {
        if (! $once) {
            return;
        }
        $once = false;
        // The other request's insert lands between this one's lookup and its insert.
        DB::table('netbird_peers')->insert([
            'integration_id' => $account->id,
            'peer_id' => $peer,
            'name' => 'other',
            'hostname' => 'other',
        ]);
    });

    try {
        app(NetbirdDevices::class)->sync($account);
    } finally {
        NetbirdPeer::flushEventListeners();
    }

    expect(NetbirdPeer::query()->count())->toBe(1)
        ->and(NetbirdPeer::query()->sole()->name)->toBe('web-1');
});

test('vanished peers are removed and a linked peer keeps its machine', function () {
    $workspace = Workspace::factory()->create();
    $account = netbirdAccount($workspace);
    $machine = netbirdMachine($workspace, 'web-1', ['facts' => ['hostname' => 'web-1', 'interfaces' => [['name' => 'eth0', 'addresses' => ['100.64.0.11/32']]]]]);

    $kept = $this->netbird->device('web-1', '100.64.0.11');
    $gone = $this->netbird->device('old', '100.64.0.44');

    app(NetbirdDevices::class)->sync($account);
    expect(NetbirdPeer::query()->count())->toBe(2);

    unset($this->netbird->peers[$gone]);
    $rows = app(NetbirdDevices::class)->sync($account);

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->peer_id)->toBe($kept)
        ->and($rows->first()->machine_id)->toBe($machine->id);
});

test('integration page defers the NetBird peer list', function () {
    $workspace = Workspace::factory()->create();
    $account = netbirdAccount($workspace);
    $this->netbird->device('web-1', '100.64.0.9');

    $props = null;
    $this->actingAs($workspace->owner)->get($workspace->url('/integrations/'.$account->id))
        ->assertOk()
        ->assertInertia(function (Assert $page) use (&$props) {
            $page->loadDeferredProps(function (Assert $reload) use (&$props) {
                $props = $reload->toArray()['props']['netbird'];
            });
        });

    expect($props['peers'])->toHaveCount(1)
        ->and($props['peers'][0]['hostname'])->toBe('web-1')
        ->and(json_encode($props))->not->toContain(FakeNetbird::TOKEN);
});
