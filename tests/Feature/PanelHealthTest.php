<?php

use App\Jobs\RecordQueueHeartbeat;
use App\Models\Activity;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\SelfHostedEntitlements;
use App\Support\Health\PanelDisk;
use App\Support\Health\PanelHealth;
use App\Support\Health\TlsCertificates;
use App\Support\Heartbeat;
use App\Support\SchedulerHeartbeat;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

const TUNNEL_READY = 'http://cloudflared:20241/ready';

beforeEach(function () {
    $this->freezeTime();
    config(['serveros.edition' => 'self-hosted', 'app.url' => 'https://panel.example.com', 'daemon.install_ready' => true, 'daemon.gateway_host' => 'panel.example.com:8443', 'daemon.gateway_probe_host' => null, 'serveros.tunnel' => null]);
    app()->forgetInstance(Entitlements::class);
    app()->singleton(Entitlements::class, fn () => new SelfHostedEntitlements);
    DB::table('install_identity')->where('id', 1)->update(['set_up_at' => now()]);
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Heartbeat::Scheduler->record();
    $this->disk = new class extends PanelDisk
    {
        public ?int $percent = 89;

        public function usedPercent(): ?int
        {
            return $this->percent;
        }
    };
    app()->instance(PanelDisk::class, $this->disk);
    $this->certs = fakeCertificate(now()->addDays(60), 'Let’s Encrypt');
});

/** @return object{asked: list<array{string, int}>} */
function fakeCertificate(?DateTimeInterface $expires, ?string $issuer = null): object
{
    $fake = new class extends TlsCertificates
    {
        /** @var list<array{string, int}> */
        public array $asked = [];

        public ?array $answer = null;

        public ?array $gateway = null;

        public ?string $connectHost = null;

        public function fetch(string $host, int $port, ?string $connectHost = null): ?array
        {
            $this->asked[] = [$host, $port];

            $this->connectHost = $connectHost;

            if ($host !== 'panel.example.com' || $port !== 443) {
                return $this->gateway === null ? null : $this->gateway + ['matchesHost' => true];
            }

            return $this->answer;
        }
    };
    $fake->answer = $expires === null ? null : ['expiresAt' => $expires->getTimestamp(), 'issuer' => $issuer];
    $fake->gateway = $fake->answer;
    app()->instance(TlsCertificates::class, $fake);

    return $fake;
}

function healthUrl(Workspace $workspace): string
{
    return $workspace->url().'/settings/general';
}

test('only the install’s admins see the panel’s health', function () {
    $workspace = Workspace::factory()->create();
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'admin']);

    $this->actingAs($member)->get(healthUrl($workspace))
        ->assertInertia(fn (Assert $page) => $page->where('panelHealth', null));
    expect($this->certs->asked)->toBe([]);
    $this->artisan('panel:check-health')->assertSuccessful();

    $this->actingAs($workspace->owner)->get(healthUrl($workspace))
        ->assertInertia(fn (Assert $page) => $page
            ->where('panelHealth.certificate.status', 'ok')
            ->where('panelHealth.certificate.host', 'panel.example.com')
            ->where('panelHealth.certificate.daysLeft', 60)
            ->where('panelHealth.certificate.issuer', 'Let’s Encrypt')
            ->where('panelHealth.disk.percent', 89)
            ->where('panelHealth.disk.low', false)
            ->where('panelHealth.scheduler.ok', true)
            ->where('panelHealth.worker', null)
            ->where('panelHealth.gateway.host', 'panel.example.com:8443')
            ->where('panelHealth.gateway.status', 'ok')
            ->where('panelHealth.gateway.daysLeft', 60)
            ->where('panelHealth.gateway.issuer', 'Let’s Encrypt')
            ->where('panelHealth.tunnel', null));
    expect($this->certs->asked)->toBe([['panel.example.com', 443], ['panel.example.com', 8443]]);

    config(['serveros.edition' => 'cloud']);
    $this->actingAs($workspace->owner)->get(healthUrl($workspace))
        ->assertInertia(fn (Assert $page) => $page->where('panelHealth', null));
});

test('the certificate is read once an hour, not on every visit', function () {
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)->get(healthUrl($workspace))->assertOk();
    $this->actingAs($workspace->owner)->get(healthUrl($workspace))->assertOk();
    expect($this->certs->asked)->toHaveCount(1);

    $this->travel(61)->minutes();
    $this->actingAs($workspace->owner)->get(healthUrl($workspace))->assertOk();
    expect($this->certs->asked)->toHaveCount(2);
});

test('a certificate with fewer than 14 days left warns the admins once a day', function () {
    $workspace = Workspace::factory()->create();
    $other = Workspace::factory()->create();
    $this->certs->answer = ['expiresAt' => now()->addDays(9)->addHour()->getTimestamp(), 'issuer' => 'Let’s Encrypt'];

    $this->artisan('panel:check-health')->expectsOutputToContain('Fewer than 14 days left.')->assertFailed();
    $this->artisan('panel:check-health')->assertFailed();

    $warning = Activity::query()->where('action', 'panel.certificate_expiring')->sole();
    expect($warning->workspace_id)->toBe($workspace->id)
        ->and(ActivityLine::sentence($warning))->toBe('panel.example.com has an HTTPS certificate that expires in 9 days')
        ->and(PanelHealth::certificate()['status'])->toBe('expiring')
        ->and(Activity::query()->where('workspace_id', $other->id)->exists())->toBeFalse();

    $this->travel(25)->hours();
    $this->artisan('panel:check-health')->assertFailed();
    expect(Activity::query()->where('action', 'panel.certificate_expiring')->count())->toBe(2);
});

test('an expired certificate says so', function () {
    $this->certs->answer = ['expiresAt' => now()->subDay()->getTimestamp(), 'issuer' => 'Let’s Encrypt'];
    Workspace::factory()->create();

    $this->artisan('panel:check-health')->assertFailed();

    expect(PanelHealth::certificate())->toMatchArray(['status' => 'expired', 'daysLeft' => 0])
        ->and(ActivityLine::sentence(Activity::query()->where('action', 'panel.certificate_expiring')->sole()))
        ->toBe('panel.example.com has an expired HTTPS certificate');
});

test('a healthy certificate, Caddy’s short local one or none at all doesn’t warn', function (?array $answer, string $status) {
    Workspace::factory()->create();
    $this->certs->answer = $answer;

    $this->artisan('panel:check-health')->assertSuccessful();

    expect(PanelHealth::certificate()['status'])->toBe($status)
        ->and(Activity::query()->where('action', 'panel.certificate_expiring')->exists())->toBeFalse();
})->with([
    'valid for months' => [fn () => ['expiresAt' => now()->addDays(80)->getTimestamp(), 'issuer' => 'Let’s Encrypt'], 'ok'],
    'local' => [fn () => ['expiresAt' => now()->addHours(11)->getTimestamp(), 'issuer' => 'Caddy Local Authority - ECC Intermediate'], 'local'],
    'unreachable' => [null, 'unreachable'],
]);

test('a panel on plain http has no certificate to read', function () {
    config(['app.url' => 'http://panel.example.com']);

    expect(PanelHealth::certificate(fresh: true)['status'])->toBe('plain')
        ->and($this->certs->asked)->toBe([]);
});

test('behind a Cloudflare Tunnel, Cloudflare does HTTPS and cloudflared says whether it’s connected', function () {
    config(['serveros.tunnel' => 'cloudflare', 'daemon.gateway_host' => 'gateway.example.com:9443']);
    $workspace = Workspace::factory()->create();
    Http::fake([TUNNEL_READY => Http::response(['status' => 200, 'readyConnections' => 4, 'connectorId' => 'a54c7280'])]);

    $this->artisan('panel:check-health')->assertSuccessful();
    $this->actingAs($workspace->owner)->get(healthUrl($workspace))
        ->assertInertia(fn (Assert $page) => $page
            ->where('panelHealth.certificate.status', 'cloudflare')
            ->where('panelHealth.gateway.status', 'ok')
            ->where('panelHealth.gateway.host', 'gateway.example.com:9443')
            ->where('panelHealth.tunnel.status', 'connected')
            ->where('panelHealth.tunnel.connections', 4));
    expect($this->certs->asked)->toBe([['gateway.example.com', 9443]]);
    Http::assertSentCount(1);
});

test('a tunnel with no connections is down, and an unreachable cloudflared is unknown', function () {
    config(['serveros.tunnel' => 'cloudflare']);

    // What cloudflared answers while it can't reach Cloudflare.
    Http::fake([TUNNEL_READY => Http::response(['status' => 503, 'readyConnections' => 0, 'connectorId' => 'a54c7280'], 503)]);
    expect(PanelHealth::tunnel(fresh: true))->toMatchArray(['status' => 'down', 'connections' => 0]);

    Http::swap(new Factory);
    Http::fake([TUNNEL_READY => fn () => throw new ConnectionException('Could not resolve host: cloudflared')]);
    expect(PanelHealth::tunnel(fresh: true))->toMatchArray(['status' => 'unknown', 'connections' => null]);

    Http::swap(new Factory);
    Http::fake([TUNNEL_READY => Http::response('Not found', 404)]);
    expect(PanelHealth::tunnel(fresh: true)['status'])->toBe('unknown');
});

test('the check runs every hour on self-hosted installs only', function () {
    $scheduled = fn () => collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains((string) $event->command, 'panel:check-health'));

    // The test app boots as ServerOS Cloud, so the schedule has no check yet.
    expect($scheduled())->toBeEmpty();

    require base_path('routes/console.php');

    expect($scheduled())->toHaveCount(1)
        ->and($scheduled()->first()->expression)->toBe('47 * * * *');
});

test('each host warning reaches only install admins once a day, even with an expiring certificate', function () {
    $owner = Workspace::factory()->create();
    $admin = Workspace::factory()->create(['owner_id' => User::factory()->create(['is_admin' => true])]);
    $other = Workspace::factory()->create();
    config(['queue.default' => 'database']);
    $this->disk->percent = 90;
    fakeCertificate(now()->addDays(5));
    $this->travel(3)->minutes();

    $this->actingAs($owner->owner)->get(healthUrl($owner))
        ->assertInertia(fn (Assert $page) => $page
            ->where('panelHealth.disk.percent', 90)
            ->where('panelHealth.disk.low', true)
            ->where('panelHealth.scheduler.ok', false)
            ->where('panelHealth.scheduler.last_run', now()->subMinutes(3)->toIso8601String())
            ->where('panelHealth.worker', null));

    $this->artisan('panel:check-health')->assertFailed();
    $this->travel(23)->hours();
    $this->artisan('panel:check-health')->assertFailed();

    $warnings = [
        'panel.disk_full' => 'ServerOS is running out of disk 90% full',
        'panel.scheduler_stopped' => 'ServerOS has no recent scheduler heartbeat',
    ];
    foreach ($warnings as $action => $sentence) {
        $entries = Activity::query()->where('action', $action)->get();
        expect($entries->pluck('workspace_id')->all())->toEqualCanonicalizing([$owner->id, $admin->id])
            ->and(ActivityLine::sentence($entries->first()))->toBe($sentence);
    }
    expect(Activity::query()->where('workspace_id', $other->id)->exists())->toBeFalse();

    $this->travel(2)->hours();
    $this->artisan('panel:check-health')->assertFailed();
    foreach (array_keys($warnings) as $action) {
        expect(Activity::query()->where('action', $action)->count())->toBe(4);
    }
});

test('a live worker and scheduler do not warn, including when disk usage is unavailable', function (?int $percent) {
    Workspace::factory()->create();
    config(['queue.default' => 'database']);
    $this->disk->percent = $percent;
    (new RecordQueueHeartbeat)->handle();
    $this->travel(179)->seconds();

    $this->artisan('panel:check-health')->assertSuccessful();
    expect(PanelHealth::host()['worker']['ok'])->toBeTrue()
        ->and(Activity::query()->whereLike('action', 'panel.%')->exists())->toBeFalse();
})->with([89, null]);

test('minute ticks leave one pending queue heartbeat while the worker is stopped', function () {
    config(['queue.default' => 'database']);
    $events = fn () => collect(app(Schedule::class)->events())->where('description', 'queue-heartbeat');
    expect($events())->toBeEmpty();
    require base_path('routes/console.php');

    $job = $events()->sole();
    expect($job->expression)->toBe('* * * * *');
    $job->run(app());
    $this->travel(1)->minute();
    $job->run(app());
    $this->travel(28)->minutes();
    $job->run(app());
    expect(json_decode(DB::table('jobs')->sole()->payload, true)['displayName'])->toBe(RecordQueueHeartbeat::class);
});

test('a cleared queue gets a new heartbeat before the worker would count as stopped', function () {
    config(['queue.default' => 'database']);
    require base_path('routes/console.php');
    $job = collect(app(Schedule::class)->events())->where('description', 'queue-heartbeat')->sole();

    $job->run(app());
    DB::table('jobs')->delete();
    $this->travel(29)->minutes();
    $job->run(app());
    expect(DB::table('jobs')->count())->toBe(0);

    $this->travel(2)->minutes();
    $job->run(app());
    expect(DB::table('jobs')->count())->toBe(1);
});

test('queues without a worker skip probes and ignore stale worker heartbeats', function (string $connection) {
    config(['queue.default' => $connection, 'queue.connections.failover.connections' => ['sync', 'database']]);
    Workspace::factory()->create();
    Heartbeat::Worker->record();
    $this->travel(1)->hour();
    Heartbeat::Scheduler->record();

    require base_path('routes/console.php');
    expect(collect(app(Schedule::class)->events())->where('description', 'queue-heartbeat'))->toBeEmpty()
        ->and(PanelHealth::host()['worker'])->toBeNull();
    $this->artisan('panel:check-health')->assertSuccessful();
    expect(Activity::query()->where('action', 'panel.worker_stopped')->exists())->toBeFalse();
})->with(['sync', 'deferred', 'background', 'failover']);

test('prefetching General returns scheduler health without warning admins', function () {
    $owner = Workspace::factory()->create();
    $this->travel(1)->hour();
    $this->actingAs($owner->owner)->get(healthUrl($owner), ['Purpose' => 'prefetch'])
        ->assertInertia(fn (Assert $page) => $page->where('panelHealth.scheduler.ok', false));
    expect(Activity::query()->where('action', 'panel.scheduler_stopped')->exists())->toBeFalse();

    $this->get(healthUrl($owner))->assertOk();
    expect(Activity::query()->where('action', 'panel.scheduler_stopped')->count())->toBe(1);
});

test('a busy worker gets 45 minutes and is only assessed while the scheduler is running', function () {
    Workspace::factory()->create();
    config(['queue.default' => 'failover']);
    (new RecordQueueHeartbeat)->handle();
    $this->travel(44)->minutes();
    Heartbeat::Scheduler->record();
    $this->artisan('panel:check-health')->assertSuccessful();

    $this->travel(3)->minutes();
    $this->artisan('panel:check-health')->assertFailed();
    expect(PanelHealth::host()['worker'])->toBeNull()
        ->and(Activity::query()->whereLike('action', 'panel.%')->sole()->action)->toBe('panel.scheduler_stopped');

    Heartbeat::Scheduler->record();
    $this->artisan('panel:check-health')->expectsOutputToContain('No recent queue worker heartbeat.')->assertFailed();
    $this->artisan('panel:check-health')->assertFailed();
    $warning = Activity::query()->where('action', 'panel.worker_stopped')->sole();
    expect(ActivityLine::sentence($warning))->toBe('ServerOS has no recent queue worker heartbeat');

    (new RecordQueueHeartbeat)->handle();
    $this->artisan('panel:check-health')->assertSuccessful();
});

test('a worker that never processes its first heartbeat is detected after 45 minutes', function () {
    Workspace::factory()->create();
    config(['queue.default' => 'failover']);
    require base_path('routes/console.php');
    $job = collect(app(Schedule::class)->events())->where('description', 'queue-heartbeat')->sole();
    $job->run(app());
    expect(DB::table('jobs')->count())->toBe(1);
    $this->travel(44)->minutes();
    $job->run(app());
    Heartbeat::Scheduler->record();
    $this->artisan('panel:check-health')->assertSuccessful();
    $this->travel(1)->minute();
    $this->artisan('panel:check-health')->assertFailed();
    expect(Activity::query()->whereLike('action', 'panel.%')->sole()->action)->toBe('panel.worker_stopped');
});

test('idle workers check the scheduler once every five minutes across workers', function () {
    $owner = Workspace::factory()->create();
    $this->travel(1)->hour();
    event(new Looping('database', 'default'));
    $warnings = Activity::query()->where('action', 'panel.scheduler_stopped');
    expect($warnings->sole()->workspace_id)->toBe($owner->id);

    $admin = Workspace::factory()->create(['owner_id' => User::factory()->create(['is_admin' => true])]);
    $this->travel(4)->minutes();
    event(new Looping('database', 'other'));
    expect($warnings->count())->toBe(1);

    $this->travel(1)->minute();
    event(new Looping('database', 'other'));
    expect($warnings->pluck('workspace_id')->all())->toEqualCanonicalizing([$owner->id, $admin->id]);
});

test('hosted workers skip the scheduler check', function () {
    Workspace::factory()->create();
    config(['serveros.edition' => 'cloud']);
    $this->travel(1)->hour();
    event(new Looping('database', 'default'));

    expect(Cache::has('panel-health:check-scheduler'))->toBeFalse()
        ->and(Activity::query()->where('action', 'panel.scheduler_stopped')->exists())->toBeFalse();
});

test('only workspaces whose warning failed get a retry', function () {
    $owner = Workspace::factory()->create();
    $admin = Workspace::factory()->create(['owner_id' => User::factory()->create(['is_admin' => true])]);
    $fail = true;
    Activity::creating(function (Activity $activity) use ($admin, &$fail) {
        if ($fail && $activity->workspace_id === $admin->id) {
            $fail = false;
            throw new RuntimeException('Activity insert failed');
        }
    });

    PanelHealth::warnAdmins('panel.disk_full');
    $warnings = Activity::query()->where('action', 'panel.disk_full');
    expect($warnings->sole()->workspace_id)->toBe($owner->id);

    PanelHealth::warnAdmins('panel.disk_full');
    expect($warnings->pluck('workspace_id')->all())->toEqualCanonicalizing([$owner->id, $admin->id]);
});

test('a restart gives a worker time to send its first heartbeat even if monitoring started earlier', function () {
    config(['queue.default' => 'database']);
    Heartbeat::Worker->startMonitoring();
    $this->travel(1)->hour();
    $original = storage_path();
    $disk = Storage::fake('panel-startup');
    $disk->makeDirectory('framework');
    app()->useStoragePath($disk->path(''));
    try {
        touch(storage_path('framework/panel-started'), now()->timestamp);
        expect(Heartbeat::Worker->monitoredStatus())->toBeNull();
        Heartbeat::Worker->record();
        expect(Heartbeat::Worker->monitoredStatus()['ok'])->toBeTrue();
    } finally {
        app()->useStoragePath($original);
    }
});

test('visiting General warns once about a stopped scheduler even without the hourly check', function () {
    $owner = Workspace::factory()->create();
    $this->travel(1)->hour();
    $this->actingAs($owner->owner)->get(healthUrl($owner))->assertOk();
    $this->get(healthUrl($owner))->assertOk();
    expect(Activity::query()->whereLike('action', 'panel.%')->sole()->action)->toBe('panel.scheduler_stopped');
    $this->artisan('panel:check-health')->assertFailed();
    expect(Activity::query()->where('action', 'panel.scheduler_stopped')->count())->toBe(1);
});

test('a restart gives the scheduler three minutes even with an old cached heartbeat', function (bool $missing) {
    Workspace::factory()->create();
    if ($missing) {
        Cache::forget(Heartbeat::Scheduler->value);
    }
    $this->travel(1)->hour();
    $original = storage_path();
    $disk = Storage::fake('panel-startup');
    $disk->makeDirectory('framework');
    app()->useStoragePath($disk->path(''));
    $marker = storage_path('framework/panel-started');
    touch($marker, now()->timestamp);
    try {
        $this->artisan('panel:check-health')->assertSuccessful();
        expect(PanelHealth::host()['scheduler'])->toBeNull()
            ->and(Activity::query()->whereLike('action', 'panel.%')->exists())->toBeFalse();
        $this->travel(3)->minutes();
        $this->artisan('panel:check-health')->assertFailed();
        expect(Activity::query()->whereLike('action', 'panel.%')->sole()->action)->toBe('panel.scheduler_stopped');
    } finally {
        app()->useStoragePath($original);
    }
})->with([true, false]);

test('checking before setup does not consume the daily warning', function () {
    $this->disk->percent = 95;
    $this->artisan('panel:check-health')->assertFailed();

    $workspace = Workspace::factory()->create();
    $this->artisan('panel:check-health')->assertFailed();
    expect(Activity::query()->where('action', 'panel.disk_full')->sole()->workspace_id)->toBe($workspace->id);
});

test('hosted installs skip panel warnings even on a manual run', function () {
    Workspace::factory()->create();
    config(['serveros.edition' => 'cloud']);
    $this->disk->percent = 99;
    Cache::forget(Heartbeat::Scheduler->value);

    $this->artisan('panel:check-health')->assertSuccessful();
    expect($this->certs->asked)->toBe([])
        ->and(Activity::query()->whereLike('action', 'panel.%')->exists())->toBeFalse();
});

test('the old scheduler heartbeat key still names the scheduler’s heartbeat, for code outside this repo', function () {
    expect(SchedulerHeartbeat::KEY)->toBe(Heartbeat::Scheduler->value);
});

test('the gateway uses the advertised name for TLS and the configured probe address for the connection', function (string $address, int $port, ?string $override) {
    config(['daemon.gateway_host' => $address, 'daemon.gateway_probe_host' => $override]);

    $this->artisan('panel:check-health')->assertSuccessful();

    expect(PanelHealth::gateway()['host'])->toBe("gateway.example.com:{$port}")
        ->and($this->certs->asked)->toBe([['panel.example.com', 443], ['gateway.example.com', $port]])
        ->and($this->certs->connectHost)->toBe($override);
})->with([
    ['gateway.example.com', 443, null],
    ['gateway.example.com:8443', 8443, null],
    ['gateway.example.com:18443', 18443, 'host.docker.internal'],
    'bound to one address (--bind)' => ['gateway.example.com:8443', 8443, '203.0.113.10'],
    'bound to an IPv6 address' => ['gateway.example.com:8443', 8443, '2001:db8::10'],
]);

test('the certificate check connects to an IPv6 address in brackets, so its colons aren’t read as the port', function (string $host, string $address) {
    expect(TlsCertificates::address($host, 8443))->toBe($address);
})->with([
    ['2001:db8::10', 'ssl://[2001:db8::10]:8443'],
    ['[2001:db8::10]', 'ssl://[2001:db8::10]:8443'],
    ['203.0.113.10', 'ssl://203.0.113.10:8443'],
    ['host.docker.internal', 'ssl://host.docker.internal:8443'],
]);

test('disabled enrollment skips gateway checks and hides even a cached outage', function () {
    $workspace = Workspace::factory()->create();
    $this->certs->gateway = null;
    expect(PanelHealth::gateway(fresh: true)['status'])->toBe('unreachable');
    $this->certs->asked = [];
    config(['daemon.install_ready' => false]);

    $this->artisan('panel:check-health')->doesntExpectOutputToContain('Gateway')->assertSuccessful();
    $this->actingAs($workspace->owner)->get(healthUrl($workspace))
        ->assertInertia(fn (Assert $page) => $page->where('panelHealth.gateway', null));

    expect($this->certs->asked)->toBe([['panel.example.com', 443]])
        ->and(Activity::query()->where('action', 'panel.gateway_unreachable')->exists())->toBeFalse();
});

test('settings waits for the scheduled gateway check without opening a connection', function () {
    config(['app.url' => 'http://panel.example.com']);
    $workspace = Workspace::factory()->create();
    $this->actingAs($workspace->owner)->get(healthUrl($workspace))
        ->assertInertia(fn (Assert $page) => $page->where('panelHealth.gateway.status', 'pending'));
    expect($this->certs->asked)->toBe([]);

    $this->artisan('panel:check-health')->assertSuccessful();
    $this->get(healthUrl($workspace))
        ->assertInertia(fn (Assert $page) => $page->where('panelHealth.gateway.status', 'ok'));
    expect($this->certs->asked)->toBe([['panel.example.com', 8443]]);
});

test('an expired local certificate warns for the gateway only', function () {
    Workspace::factory()->create();
    $this->certs->answer = $this->certs->gateway = ['expiresAt' => now()->subMinute()->getTimestamp(), 'issuer' => 'Caddy Local Authority'];

    $this->artisan('panel:check-health')->assertFailed();

    expect(PanelHealth::certificate()['status'])->toBe('local')
        ->and(PanelHealth::gateway()['status'])->toBe('expired')
        ->and(Activity::query()->sole()->action)->toBe('panel.gateway_certificate_expiring');
});

test('the gateway is checked even when the panel uses plain HTTP', function () {
    config(['app.url' => 'http://panel.example.com', 'daemon.gateway_host' => 'panel.example.com:8443']);
    $this->certs->gateway = ['expiresAt' => now()->addHours(8)->getTimestamp(), 'issuer' => 'Caddy Local Authority'];

    $this->artisan('panel:check-health')->assertSuccessful();
    expect(PanelHealth::gateway()['status'])->toBe('local')
        ->and($this->certs->asked)->toBe([['panel.example.com', 8443]]);
});

test('gateway problems warn only install admins once a day and fail the check', function (?int $days, string $status, string $sentence) {
    $workspace = Workspace::factory()->create();
    Workspace::factory()->create();
    $this->artisan('panel:check-health')->assertSuccessful();
    expect(PanelHealth::gateway()['status'])->toBe('ok');
    $this->certs->gateway = $days === null ? null : ['expiresAt' => now()->addDays($days)->getTimestamp(), 'issuer' => 'ServerOS', 'matchesHost' => $status !== 'mismatch'];
    $this->certs->answer['matchesHost'] = false;

    $this->artisan('panel:check-health')->expectsOutputToContain("Gateway panel.example.com:8443: {$status}")->assertFailed();
    $this->artisan('panel:check-health')->assertFailed();

    $warnings = Activity::query()->whereIn('action', ['panel.gateway_unreachable', 'panel.gateway_certificate_expiring', 'panel.gateway_certificate_mismatch']);
    $warning = $warnings->sole();
    expect($warning->workspace_id)->toBe($workspace->id)
        ->and(ActivityLine::sentence($warning))->toBe('panel.example.com:8443 '.$sentence)
        ->and(PanelHealth::gateway()['daysLeft'])->toBe($days === null ? null : max(0, $days))
        ->and(PanelHealth::gateway()['status'])->toBe($status)
        ->and(PanelHealth::certificate()['status'])->toBe('ok');

    $admin = Workspace::factory()->create(['owner_id' => User::factory()->create(['is_admin' => true])]);
    $this->artisan('panel:check-health')->assertFailed();
    expect($warnings->pluck('workspace_id')->all())->toEqualCanonicalizing([$workspace->id, $admin->id]);

    $this->travel(25)->hours();
    $this->artisan('panel:check-health')->assertFailed();
    expect($warnings->count())->toBe(4);
})->with([
    [60, 'mismatch', 'answers with a certificate for another name'],
    [9, 'expiring', 'has a gateway certificate that expires in 9 days'],
    [-1, 'expired', 'has an expired gateway certificate'],
    [null, 'unreachable', 'is unreachable from the panel'],
]);

test('a panel warning does not hide a gateway outage on the same host', function () {
    Workspace::factory()->create();
    $this->certs->answer = ['expiresAt' => now()->addDay()->getTimestamp(), 'issuer' => 'Let’s Encrypt'];
    $this->certs->gateway = null;

    $this->artisan('panel:check-health')->assertFailed();
    expect(Activity::query()->pluck('action')->all())->toContain('panel.certificate_expiring', 'panel.gateway_unreachable');
});

test('gateway results belong to the configured target', function (string $setting, string $value) {
    PanelHealth::gateway(fresh: true);
    expect(PanelHealth::gateway()['status'])->toBe('ok');

    config([$setting => $value]);
    expect(PanelHealth::gateway())->toBe(['status' => 'pending']);
})->with([
    ['daemon.gateway_host', 'other.example.com:8443'],
    ['daemon.gateway_host', 'panel.example.com:9443'],
    ['daemon.gateway_probe_host', 'host.docker.internal'],
]);

test('gateway names match the leaf certificate', function (string $host, string $cn, ?string $san, bool $matches) {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $csr = openssl_csr_new(['commonName' => $cn], $key);
    $config = tempnam(sys_get_temp_dir(), 'gateway');
    try {
        file_put_contents($config, "[server]\nbasicConstraints=CA:FALSE\n".($san ? "subjectAltName={$san}\n" : ''));
        $leaf = openssl_csr_sign($csr, null, $key, 60, ['config' => $config, 'x509_extensions' => 'server']);
        openssl_x509_export($leaf, $pem);
        expect(TlsCertificates::matchesHost($pem, $host))->toBe($matches);
    } finally {
        unlink($config);
    }
})->with([
    ['gw.example.com', 'other.test', 'DNS:other.test,DNS:GW.example.com', true],
    ['gw.example.com', 'gw.example.com', 'DNS:other.test', false],
    ['gw.example.com', 'other.test', 'DNS:*.example.com', true],
    ['deep.gw.example.com', 'other.test', 'DNS:*.example.com', false],
    ['example.com', 'other.test', 'DNS:*.example.com', false],
    ['gw.example.com', '*.example.com', null, true],
    ['gw.example.com', 'other.test', null, false],
    ['192.0.2.1', 'other.test', 'IP:192.0.2.1', true],
    ['192.0.2.1', '192.0.2.1', 'DNS:192.0.2.1', false],
    ['192.0.2.1', '192.0.2.1', null, false],
]);
