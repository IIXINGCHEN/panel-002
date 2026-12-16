<?php

use App\Models\User;
use App\Models\Workspace;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\SelfHostedEntitlements;
use App\Support\Heartbeat;
use App\Support\SupportBundle\Redactor;
use App\Support\SupportBundle\SupportBundle;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->versionFile = tempnam(sys_get_temp_dir(), 'serveros-version');
    file_put_contents($this->versionFile, "1.3.2\n");
    config()->set('serveros.updates.version_file', $this->versionFile);

    $this->logFile = tempnam(sys_get_temp_dir(), 'serveros-log');
    config()->set('logging.channels.single.path', $this->logFile);

    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    Http::swap(new Factory);
    Http::fake(['127.0.0.1:8090/*' => Http::response('', 404)]);
});

afterEach(function () {
    @unlink($this->versionFile);
    @unlink($this->logFile);
});

function supportBundleSelfHosted(): void
{
    config(['serveros.edition' => 'self-hosted']);
    app()->forgetInstance(Entitlements::class);
    app()->singleton(Entitlements::class, fn () => new SelfHostedEntitlements);
    DB::table('install_identity')->where('id', 1)->update(['set_up_at' => now()]);
}

/** @return array<string, string> every file in the downloaded zip, by name */
function supportBundleFiles(TestResponse $response): array
{
    $path = $response->baseResponse->getFile()->getPathname();
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    $files = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $files[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
    }
    $zip->close();
    @unlink($path);

    return $files;
}

test('only the install admin of a self-hosted panel can download it', function () {
    $workspace = Workspace::factory()->create();
    $url = $workspace->url().'/settings/support-bundle';

    $this->get($url)->assertRedirect();
    $this->actingAs($workspace->owner)->get($url)->assertNotFound();

    supportBundleSelfHosted();
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'admin']);
    $this->actingAs($member)->get($url)->assertNotFound();

    $this->actingAs($workspace->owner)->get($url)
        ->assertOk()
        ->assertHeader('Content-Type', 'application/zip')
        ->assertDownload();
});

test('the download is throttled', function () {
    supportBundleSelfHosted();
    $workspace = Workspace::factory()->create();
    $url = $workspace->url().'/settings/support-bundle';

    foreach (range(1, 5) as $_) {
        $this->actingAs($workspace->owner)->get($url)->assertOk();
    }
    $this->actingAs($workspace->owner)->get($url)->assertTooManyRequests();
});

test('the bundle has versions, drivers, health checks and the end of the log', function () {
    supportBundleSelfHosted();
    Cache::forever(Heartbeat::Scheduler->value, now()->subMinute()->getTimestamp());
    $workspace = Workspace::factory()->create();
    file_put_contents($this->logFile, implode("\n", array_map(fn (int $n) => "[2026-11-30 10:00:00] production.INFO: line {$n}", range(1, 600)))."\n");

    $files = supportBundleFiles($this->actingAs($workspace->owner)->get($workspace->url().'/settings/support-bundle'));

    expect(array_keys($files))->toEqualCanonicalizing(['summary.json', 'laravel.log', 'README.txt']);
    $summary = json_decode($files['summary.json'], true);
    expect($summary['panel']['version'])->toBe('1.3.2')
        ->and($summary['panel']['edition'])->toBe('self-hosted')
        ->and($summary['panel']['env'])->toBe('testing')
        ->and($summary['runtime']['php'])->toBe(PHP_VERSION)
        ->and($summary['runtime']['laravel'])->toBe(app()->version())
        ->and($summary['drivers'])->toMatchArray(['database' => 'sqlite', 'queue' => config('queue.default'), 'mail' => config('mail.default'), 'sessions' => config('session.driver')])
        ->and($summary['health']['database'])->toMatchArray(['ok' => true, 'driver' => 'sqlite'])
        ->and($summary['health']['scheduler']['ok'])->toBeTrue()
        ->and($summary['health']['queue']['failed'])->toBe(0)
        ->and($summary['health']['disk']['free_bytes'])->toBeInt()
        ->and($summary['health']['storage'])->toHaveKey('storage/logs')
        ->and($summary['health']['gateway'])->toMatchArray(['configured' => true, 'reachable' => true, 'status' => 404]);

    $lines = explode("\n", rtrim($files['laravel.log'], "\n"));
    expect($lines)->toHaveCount(SupportBundle::LOG_LINES)
        ->and($lines[0])->toEndWith('line 101')
        ->and(end($lines))->toEndWith('line 600');
});

test('the gateway check says when it is unreachable or not set up', function () {
    Http::swap(new Factory);
    Http::fake(['127.0.0.1:8090/*' => fn () => throw new ConnectionException('Connection refused')]);
    $bundle = new SupportBundle(new Redactor);

    expect($bundle->summary()['health']['gateway'])->toMatchArray(['configured' => true, 'reachable' => false]);

    config()->set('daemon.gateway_internal_url', null);
    expect($bundle->summary()['health']['gateway'])->toBe(['configured' => false])
        ->and($bundle->summary()['health']['scheduler'])->toBe(['ok' => false, 'last_run' => null]);
});

test('no planted secret makes it into the bundle', function () {
    supportBundleSelfHosted();
    $appKey = 'base64:'.base64_encode('planted-app-key-0123456789abcdef');
    config()->set([
        'app.key' => $appKey,
        'app.url' => 'https://admin:url-pass-4411@panel.example.com',
        'database.connections.pgsql.password' => 'db-pass-hunter2-9f8e',
        'daemon.gateway_secret' => 'gw-secret-5c2a1b9e77',
        'mail.mailers.smtp.password' => 'mail-pw-0a9b8c7d',
        'services.acme.api_key' => 'acme-key-1234567890',
    ]);
    $workspace = Workspace::factory()->create();

    $secrets = [
        $appKey, 'planted-app-key', 'url-pass-4411', 'db-pass-hunter2-9f8e', 'gw-secret-5c2a1b9e77', 'mail-pw-0a9b8c7d', 'acme-key-1234567890',
        'plain-hunter2-xyz', 'eyJzdWIiOiIxMjM0NTY3ODkwIn0', 'sess-cookie-value-abc123', 'xsrf-value-def456', 'dsn-pass-777',
        'b3BlbnNzaC1rZXktdjEAAAAABG5vbmUAAAAEbm9uZQAAAAAAAAABAAAAMwAAAAtzc2gtZW', 'dGFpbC1jdXQta2V5LWJvZHkgZnJvbSBhIHByaXZhdGUga2V5', 'php-dump-token-555',
        'ghp_ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789', 'query-token-888', 'sk_live_abcdefghijklmnop1234', 'env-db-pass-321',
        'basic-auth-dXNlcjpwYXNz', 'json-array-cookie-1', 'json-array-cookie-2', 'redis-pass-6060', 'AKIAABCDEFGHIJKLMNOP',
        'nested-secret-7070', 'x-access-token-8080',
    ];

    file_put_contents($this->logFile, implode("\n", [
        // The tail starts mid-key: only its body is left.
        'dGFpbC1jdXQta2V5LWJvZHkgZnJvbSBhIHByaXZhdGUga2V5IHRoYXQgd2FzIGN1dCBvZmY=',
        '[2026-11-30 10:00:00] production.INFO: Deploy finished for app 42',
        '[2026-11-30 10:00:01] production.ERROR: Login failed {"email":"vic@example.com","password":"plain-hunter2-xyz"}',
        '[2026-11-30 10:00:02] production.DEBUG: Authorization: Basic basic-auth-dXNlcjpwYXNz',
        '[2026-11-30 10:00:03] production.DEBUG: Sent with Bearer eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dozjgNryP4J3jVmNHl0w5N_XgL0n3I9PlFUP0THsR8U',
        '[2026-11-30 10:00:04] production.DEBUG: Cookie: serveros_session=sess-cookie-value-abc123; XSRF-TOKEN=xsrf-value-def456',
        '[2026-11-30 10:00:05] production.ERROR: Could not connect to postgres://serveros:dsn-pass-777@db:5432/serveros',
        '[2026-11-30 10:00:06] production.ERROR: Wrote APP_KEY='.$appKey.' and the key '.$appKey,
        '[2026-11-30 10:00:07] production.ERROR: Bad key -----BEGIN OPENSSH PRIVATE KEY-----',
        'b3BlbnNzaC1rZXktdjEAAAAABG5vbmUAAAAEbm9uZQAAAAAAAAABAAAAMwAAAAtzc2gtZW',
        '-----END OPENSSH PRIVATE KEY-----',
        "[2026-11-30 10:00:08] production.DEBUG: array ( 'api_token' => 'php-dump-token-555', 'name' => 'web' )",
        '[2026-11-30 10:00:09] production.DEBUG: Cloning with ghp_ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789',
        '[2026-11-30 10:00:10] production.DEBUG: GET https://hooks.example.com/deploy?token=query-token-888&page=2',
        '[2026-11-30 10:00:11] production.DEBUG: Stripe sk_live_abcdefghijklmnop1234 and AKIAABCDEFGHIJKLMNOP',
        '[2026-11-30 10:00:12] production.DEBUG: DB_PASSWORD=env-db-pass-321 X-Gateway-Secret: gw-secret-5c2a1b9e77',
        '[2026-11-30 10:00:13] production.DEBUG: Handed gw-secret-5c2a1b9e77 and db-pass-hunter2-9f8e and mail-pw-0a9b8c7d to a job',
        '[2026-11-30 10:00:14] production.DEBUG: {"headers":{"cookie":["json-array-cookie-1","json-array-cookie-2"]}}',
        '[2026-11-30 10:00:15] production.DEBUG: REDIS_URL=redis://:redis-pass-6060@cache:6379 sentry dsn: acme-key-1234567890',
        '[2026-11-30 10:00:16] production.DEBUG: {"config":{"credentials":{"user":"u","secret":"nested-secret-7070"}}}',
        '[2026-11-30 10:00:17] production.DEBUG: git clone https://x-access-token-8080@github.com/acme/app.git',
        '[2026-11-30 10:00:18] production.INFO: Backup of db finished',
    ])."\n");

    $files = supportBundleFiles($this->actingAs($workspace->owner)->get($workspace->url().'/settings/support-bundle'));
    $everything = implode("\n", $files);

    foreach ($secrets as $secret) {
        expect(str_contains($everything, $secret))->toBeFalse("Leaked: {$secret}");
    }
    expect($files['laravel.log'])->toContain('Deploy finished for app 42', 'Backup of db finished', Redactor::MASK, "'name' => 'web'", 'vic@example.com')
        ->and(json_decode($files['summary.json'], true)['panel']['url'])->toBe('https://[redacted]@panel.example.com');
});

test('the redactor removes values by key name, however deep', function () {
    $clean = (new Redactor)->array([
        'DB_PASSWORD' => 'one',
        'name' => 'web',
        'enabled' => true,
        'session_id' => 'seven',
        'serveros_session' => 'eight',
        'nested' => ['api_key' => 'two', 'Client-Secret' => 'three', 'list' => ['token' => 'four'], 'host' => 'db'],
        'dsn' => 'mysql://root:five@db/app',
        'url' => 'redis://:six@cache:6379',
        'empty_token' => '',
    ]);

    expect($clean)->toBe([
        'DB_PASSWORD' => '[redacted]',
        'name' => 'web',
        'enabled' => true,
        'session_id' => '[redacted]',
        'serveros_session' => '[redacted]',
        'nested' => ['api_key' => '[redacted]', 'Client-Secret' => '[redacted]', 'list' => ['token' => '[redacted]'], 'host' => 'db'],
        'dsn' => '[redacted]',
        'url' => 'redis://[redacted]@cache:6379',
        'empty_token' => '',
    ]);
});

test('the general settings page offers the download only to the install admin', function () {
    $workspace = Workspace::factory()->create();
    $this->actingAs($workspace->owner)->get($workspace->url().'/settings/general')
        ->assertInertia(fn ($page) => $page->where('panelUpdate', null));

    supportBundleSelfHosted();
    $this->actingAs($workspace->owner)->get($workspace->url().'/settings/general')
        ->assertInertia(fn ($page) => $page->whereNot('panelUpdate', null));
});
