<?php

use App\Models\Activity;
use App\Models\Import;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use App\Support\Imports\Imports;
use App\Support\Monitors\HostResolver;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Yaml\Yaml;

beforeEach(function () {
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        public function resolve(string $host): array
        {
            return ['203.0.113.30'];
        }
    });
});

/**
 * Coolify's API for a Shop project, trimmed to the fields ServerOS reads: an
 * app from an image and one from a public repository on another server, a
 * Postgres, a Redis running Valkey, a Compose service, and a KeyDB and a
 * ClickHouse, which an environment doesn't list (only /databases does). The
 * token cl_blind has no read:sensitive, so secrets come back empty. The
 * daemon gateway answers too, for moves.
 */
/** @param  array<string, int>  $broken  paths that answer with that status instead */
function fakeCoolifyApi(string $base = 'https://coolify.example.com', array $broken = []): void
{
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');

    Http::fake(function (ClientRequest $request) use ($base, $broken) {
        $url = (string) $request->url();
        if (str_starts_with($url, 'http://127.0.0.1:8090/')) {
            return Http::response(['queued' => true], 202);
        }
        if (! str_starts_with($url, "{$base}/api/v1/")) {
            return Http::response('<html>Not here</html>', 404);
        }
        $token = $request->header('Authorization')[0] ?? '';
        if (! in_array($token, ['Bearer cl_good', 'Bearer cl_blind'], true)) {
            return Http::response(['message' => 'Unauthenticated.'], 401);
        }
        $blind = $token === 'Bearer cl_blind';
        $secret = fn (mixed $value) => $blind ? null : $value;
        $path = substr($url, strlen("{$base}/api/v1"));
        if (isset($broken[$path])) {
            return Http::response(['message' => 'Broken.'], $broken[$path]);
        }

        return match ($path) {
            '/version' => Http::response('4.7.6'),
            '/servers' => Http::response([
                ['uuid' => 'srv_host', 'name' => 'localhost', 'ip' => 'host.docker.internal', 'is_coolify_host' => true],
                ['uuid' => 'srv_eu', 'name' => 'eu-worker', 'ip' => '198.51.100.7', 'is_coolify_host' => false],
            ]),
            '/projects' => Http::response([['uuid' => 'prj_shop', 'name' => 'Shop']]),
            '/projects/prj_shop' => Http::response(['uuid' => 'prj_shop', 'name' => 'Shop', 'environments' => [['id' => 7, 'uuid' => 'env_prod', 'name' => 'production']]]),
            '/projects/prj_shop/env_prod' => Http::response([
                'applications' => [['uuid' => 'app_web', 'name' => 'shop-web'], ['uuid' => 'app_node', 'name' => 'node-hello'], ['uuid' => 'app_api', 'name' => 'api']],
                'postgresqls' => [['uuid' => 'pg_shop', 'name' => 'shop-db']],
                'redis' => [['uuid' => 'rd_cache', 'name' => 'shop-cache']],
                'services' => [['uuid' => 'svc_tools', 'name' => 'shop-tools']],
                'mysqls' => [], 'mariadbs' => [], 'mongodbs' => [],
            ]),
            '/databases' => Http::response([
                ['uuid' => 'pg_shop', 'name' => 'shop-db', 'database_type' => 'standalone-postgresql', 'environment_id' => 7],
                ['uuid' => 'kd_sessions', 'name' => 'sessions', 'database_type' => 'standalone-keydb', 'environment_id' => 7],
                ['uuid' => 'ch_events', 'name' => 'events', 'database_type' => 'standalone-clickhouse', 'environment_id' => 7],
                ['uuid' => 'df_queue', 'name' => 'queue', 'database_type' => 'standalone-dragonfly', 'environment_id' => 7],
                // Another team's environment, which this project doesn't have.
                ['uuid' => 'df_other', 'name' => 'other', 'database_type' => 'standalone-dragonfly', 'environment_id' => 99],
            ]),
            '/databases/kd_sessions' => Http::response([
                'uuid' => 'kd_sessions', 'name' => 'sessions', 'image' => 'eqalpha/keydb:latest', 'is_public' => false, 'database_type' => 'standalone-keydb',
                'keydb_password' => $secret('kd-secret'), 'internal_db_url' => $secret('redis://:kd-secret@kd_sessions:6379/0'),
                'destination' => ['server' => ['uuid' => 'srv_host']],
            ]),
            '/databases/kd_sessions/storages' => Http::response(['persistent_storages' => [], 'file_storages' => []]),
            '/databases/ch_events' => Http::response([
                'uuid' => 'ch_events', 'name' => 'events', 'image' => 'clickhouse/clickhouse-server:26.8', 'is_public' => false, 'database_type' => 'standalone-clickhouse',
                'clickhouse_admin_user' => 'default', 'clickhouse_admin_password' => $secret('ch-secret'), 'clickhouse_db' => 'default',
                'internal_db_url' => $secret('clickhouse://default:ch-secret@ch_events:9000/default'),
                'destination' => ['server' => ['uuid' => 'srv_host']],
            ]),
            '/databases/ch_events/storages' => Http::response(['persistent_storages' => [], 'file_storages' => []]),
            // Coolify runs Dragonfly from Dragonfly's own registry, without a tag.
            '/databases/df_queue' => Http::response([
                'uuid' => 'df_queue', 'name' => 'queue', 'image' => 'docker.dragonflydb.io/dragonflydb/dragonfly', 'is_public' => false, 'database_type' => 'standalone-dragonfly',
                'dragonfly_password' => $secret('df-secret'), 'internal_db_url' => $secret('redis://:df-secret@df_queue:6379/0'),
                'destination' => ['server' => ['uuid' => 'srv_host']],
            ]),
            '/databases/df_queue/storages' => Http::response(['persistent_storages' => [], 'file_storages' => []]),
            '/applications/app_web' => Http::response([
                'uuid' => 'app_web', 'name' => 'shop-web', 'build_pack' => 'dockerimage',
                'docker_registry_image_name' => 'traefik/whoami', 'docker_registry_image_tag' => 'v1.10',
                'fqdn' => 'https://shop.example.com', 'ports_exposes' => '80', 'ports_mappings' => null,
                'destination' => ['server' => ['uuid' => 'srv_host']],
            ]),
            '/applications/app_web/envs' => Http::response([
                ['key' => 'DATABASE_URL', 'value' => $secret('postgres://shop:pg-secret@pg_shop:5432/shop'), 'real_value' => $secret('postgres://shop:pg-secret@pg_shop:5432/shop'), 'is_preview' => false],
                ['key' => 'DATABASE_URL', 'value' => $secret('postgres://preview'), 'real_value' => $secret('postgres://preview'), 'is_preview' => true],
                ['key' => 'SHOP_CURRENCY', 'value' => $secret('{{project.CURRENCY}}'), 'real_value' => $secret('GBP'), 'is_preview' => false],
            ]),
            '/applications/app_web/storages' => Http::response(['persistent_storages' => [['name' => 'shop-uploads', 'mount_path' => '/data', 'host_path' => null]], 'file_storages' => []]),
            '/applications/app_node' => Http::response([
                'uuid' => 'app_node', 'name' => 'node-hello', 'build_pack' => 'nixpacks',
                'git_repository' => 'acme/node-hello', 'git_branch' => 'main', 'base_directory' => '/',
                'source_type' => 'App\Models\GithubApp', 'source_id' => 0,
                'fqdn' => 'http://node.example.com', 'ports_exposes' => '3000',
                'destination' => ['server' => ['uuid' => 'srv_eu']],
            ]),
            '/applications/app_node/envs' => Http::response([]),
            // No domain and no published port: only ports_exposes says where it listens.
            '/applications/app_api' => Http::response([
                'uuid' => 'app_api', 'name' => 'api', 'build_pack' => 'dockerimage',
                'docker_registry_image_name' => 'ghcr.io/acme/api', 'docker_registry_image_tag' => '1',
                'fqdn' => null, 'ports_exposes' => '8080', 'ports_mappings' => null, 'is_http_basic_auth_enabled' => true,
                'destination' => ['server' => ['uuid' => 'srv_host']],
            ]),
            '/applications/app_api/envs' => Http::response([['key' => 'MODE', 'value' => $secret('api'), 'real_value' => $secret('api'), 'is_preview' => false]]),
            '/applications/app_api/storages' => Http::response(['persistent_storages' => [], 'file_storages' => []]),
            '/applications/app_node/storages' => Http::response(['persistent_storages' => [], 'file_storages' => []]),
            '/databases/pg_shop' => Http::response([
                'uuid' => 'pg_shop', 'name' => 'shop-db', 'image' => 'postgres:16-alpine', 'is_public' => false,
                'postgres_user' => 'shop', 'postgres_password' => $secret('pg-secret'), 'postgres_db' => 'shop',
                'internal_db_url' => $secret('postgres://shop:pg-secret@pg_shop:5432/shop'),
                'destination' => ['server' => ['uuid' => 'srv_host']],
            ]),
            '/databases/pg_shop/storages' => Http::response(['persistent_storages' => [['name' => 'postgres-data-pg_shop', 'mount_path' => '/var/lib/postgresql/data', 'host_path' => null]], 'file_storages' => []]),
            '/databases/rd_cache' => Http::response([
                'uuid' => 'rd_cache', 'name' => 'shop-cache', 'image' => 'valkey/valkey:9-alpine', 'is_public' => false,
                'internal_db_url' => $secret('redis://default:cache-pw@rd_cache:6379/0'),
                'destination' => ['server' => ['uuid' => 'srv_host']],
            ]),
            '/databases/rd_cache/storages' => Http::response(['persistent_storages' => [], 'file_storages' => []]),
            '/services/svc_tools' => Http::response([
                'uuid' => 'svc_tools', 'name' => 'shop-tools',
                // As Coolify keeps a one-click service's file: its named volume isn't declared.
                'docker_compose_raw' => $blind ? '' : "services:\n  board:\n    image: 'traefik/whoami:v1.10'\n    environment:\n      - 'GREETING=\${GREETING}'\n    volumes:\n      - 'board-data:/data'\n",
                'applications' => [['name' => 'board', 'fqdn' => 'https://board.example.com']],
                'server' => ['uuid' => 'srv_host'],
            ]),
            '/services/svc_tools/envs' => Http::response([
                ['key' => 'BOARD_NAME', 'value' => null, 'real_value' => null, 'is_preview' => false],
                ['key' => 'GREETING', 'value' => $secret('hi'), 'real_value' => $secret('hi'), 'is_preview' => false],
            ]),
            default => Http::response(['message' => 'Not found.'], 404),
        };
    });
}

function coolifyImportsUrl(Workspace $workspace, string $path = ''): string
{
    return $workspace->url().'/imports'.$path;
}

/** A machine that's online and can take deploys. */
function coolifyMachine(Workspace $workspace, string $name = 'coolify-box'): Machine
{
    $machine = Machine::factory()->for($workspace)->create(['name' => $name, 'ip_address' => '203.0.113.9']);
    $machine->forceFill([
        'uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => '0.1.1-pre.63',
        'facts' => ['docker_version' => '28.5.0', 'interfaces' => [['name' => 'docker0', 'addresses' => ['172.17.0.1/16']]]],
    ])->save();

    return $machine;
}

test('Coolify is read through its API, with what each app, database and service becomes, and the token isn’t kept', function () {
    fakeCoolifyApi();
    $workspace = Workspace::factory()->create();
    $machine = coolifyMachine($workspace);

    $this->actingAs($workspace->owner)->post(coolifyImportsUrl($workspace), [
        'platform' => 'coolify', 'source' => 'api', 'url' => 'coolify.example.com/api/v1', 'api_key' => ' cl_good ', 'machine' => $machine->id,
    ])->assertRedirect();

    $import = Import::query()->sole();
    expect($import)->status->toBe(Import::READY)
        ->platform->toBe('coolify')
        ->label->toBe('https://coolify.example.com')
        ->version->toBe('4.7.6')
        ->credentials->toBeNull()
        ->and($import->snapshot['warnings'])->toBe([]);

    Http::assertSent(fn ($request) => $request->url() === 'https://coolify.example.com/api/v1/applications/app_web/envs'
        && $request->header('Authorization') === ['Bearer cl_good']);
    Http::assertNotSent(fn ($request) => $request->method() !== 'GET');

    $preview = Imports::preview($import);
    $rows = collect($preview['rows'])->keyBy('key');
    expect($rows->keys()->sort()->values()->all())->toBe(['application:app_api', 'application:app_node', 'application:app_web', 'clickhouse:ch_events', 'compose:svc_tools', 'dragonfly:df_queue', 'keydb:kd_sessions', 'postgres:pg_shop', 'valkey:rd_cache'])
        ->and($rows['application:app_web'])->toMatchArray(['state' => 'ready', 'target' => 'shop-web', 'domains' => ['shop.example.com']])
        // Only an app with basic auth on is told to set it up again.
        ->and(array_column($rows['application:app_web']['notes'], 'text'))->not->toContain('Set up its redirects and basic auth again after it moves.')
        ->and(array_column($rows['application:app_api']['notes'], 'text'))->toContain('Set up its redirects and basic auth again after it moves.')
        ->and($rows['postgres:pg_shop'])->toMatchArray(['state' => 'ready', 'target' => 'shop-db'])
        // Coolify's Redis runs Valkey, so it moves as Valkey, on Coolify's tag.
        ->and($rows['valkey:rd_cache'])->toMatchArray(['state' => 'ready', 'target' => 'shop-cache', 'type' => 'Valkey'])
        ->and($rows['keydb:kd_sessions'])->toMatchArray(['state' => 'ready', 'target' => 'sessions', 'type' => 'KeyDB'])
        ->and($rows['clickhouse:ch_events'])->toMatchArray(['state' => 'ready', 'target' => 'events', 'type' => 'ClickHouse'])
        ->and($rows['dragonfly:df_queue'])->toMatchArray(['state' => 'ready', 'target' => 'queue', 'type' => 'Dragonfly'])
        ->and(array_column($rows['clickhouse:ch_events']['notes'], 'text'))->toContain('It takes HTTP on port 8123 here. Apps that use its native port 9000 need pointing at it once it’s moved.')
        ->and($rows['compose:svc_tools'])->toMatchArray(['state' => 'ready', 'domains' => ['board.example.com']])
        // On another of Coolify's servers, it waits for that server to join.
        ->and($rows['application:app_node'])->toMatchArray(['state' => 'input', 'server' => 'eu-worker'])
        ->and(array_column($rows['application:app_node']['notes'], 'text'))->toContain('Runs on the Coolify server eu-worker. Join it to ServerOS first.')
        ->and(array_column($rows['postgres:pg_shop']['notes'], 'text'))->not->toContain('Its volumes start empty here. Their files stay with Dokploy’s copy.');

    expect(ActivityLine::sentence(Activity::query()->where('action', 'import.create')->sole()))
        ->toBe("{$workspace->owner->name} started an import from Coolify at https://coolify.example.com");

    $this->actingAs($workspace->owner)->get(coolifyImportsUrl($workspace, '/'.$import->id))
        ->assertInertia(fn (Assert $p) => $p->where('summary.platform', 'coolify')->where('summary.status', 'ready'));
});

test('moving a Coolify import deploys next to Coolify, with its env, and points apps at the moved database', function () {
    fakeCoolifyApi();
    $workspace = Workspace::factory()->create();
    $machine = coolifyMachine($workspace);
    $this->actingAs($workspace->owner)->post(coolifyImportsUrl($workspace), [
        'platform' => 'coolify', 'source' => 'api', 'url' => 'https://coolify.example.com', 'api_key' => 'cl_good', 'machine' => $machine->id,
    ]);
    $import = Import::query()->sole();

    $this->actingAs($workspace->owner)->post(coolifyImportsUrl($workspace, "/{$import->id}/move"))->assertSessionHasNoErrors();

    $deploys = collect(Http::recorded())
        ->map(fn (array $pair) => $pair[0])
        ->filter(fn (ClientRequest $request) => str_ends_with($request->url(), '/commands'))
        ->map(fn (ClientRequest $request) => json_decode($request->body(), true)['command']['job'] ?? null)
        ->filter(fn ($job) => is_array($job) && ($job['type'] ?? null) === 'deploy')
        ->keyBy('service');

    // The app on Coolify's other server waits for it to join; the rest move, databases first, without domains.
    expect($deploys->keys()->all())->toBe(['shop-db', 'shop-cache', 'sessions', 'events', 'queue', 'shop-web', 'api', 'shop-tools'])
        ->and($deploys->every(fn (array $job) => ($job['domains'] ?? []) === []))->toBeTrue()
        ->and($deploys['shop-db']['env'])->toMatchArray(['POSTGRES_USER' => 'shop', 'POSTGRES_PASSWORD' => 'pg-secret', 'POSTGRES_DB' => 'shop'])
        // Each runs ServerOS's own template, with Coolify's password and Coolify's tag of the image.
        ->and($deploys['shop-cache']['env'])->toMatchArray(['VALKEY_PASSWORD' => 'cache-pw'])
        ->and($deploys['shop-cache']['files']['compose.yaml'])->toContain('image: valkey/valkey:9-alpine')
        ->and($deploys['sessions']['env'])->toMatchArray(['KEYDB_PASSWORD' => 'kd-secret'])
        ->and($deploys['sessions']['files']['compose.yaml'])->toContain('image: eqalpha/keydb:latest')
        ->and($deploys['events']['env'])->toMatchArray(['CLICKHOUSE_DB' => 'default', 'CLICKHOUSE_USER' => 'default', 'CLICKHOUSE_PASSWORD' => 'ch-secret'])
        ->and($deploys['events']['files']['compose.yaml'])->toContain('image: clickhouse/clickhouse-server:26.8')
        ->and($deploys['queue']['env'])->toMatchArray(['DRAGONFLY_PASSWORD' => 'df-secret'])
        ->and($deploys['queue']['files']['compose.yaml'])->toContain('image: ghcr.io/dragonflydb/dragonfly:latest')
        ->and($deploys['shop-web']['build']['image'])->toBe('traefik/whoami:v1.10')
        // With no domain, it still listens where Coolify said.
        ->and($deploys['api']['port'])->toBe(8080)
        ->and($deploys['shop-web']['volumes'])->toBe([['name' => 'data', 'path' => '/data']])
        ->and($deploys['shop-web']['env'])->toMatchArray([
            'DATABASE_URL' => 'postgres://shop:pg-secret@172.17.0.1:'.$deploys['shop-db']['port'].'/shop',
            'SHOP_CURRENCY' => 'GBP',
        ])
        // A Compose variable Coolify never set is left out, so the file's own default applies.
        ->and($deploys['shop-tools']['env'])->toBe(['GREETING' => 'hi'])
        // The volume Coolify adds only when it deploys is declared, or Compose won't run the file.
        ->and(Yaml::parse($deploys['shop-tools']['files']['compose.yaml'])['volumes'])->toBe(['board-data' => []]);

    expect(ActivityLine::sentence(Activity::query()->where('action', 'import.service')->orderBy('id')->first()))
        ->toBe("{$workspace->owner->name} started moving shop-db from Coolify, as shop-db in Shop on coolify-box");
});

test('a token Coolify turns down, one that can’t see secrets, or an address that isn’t Coolify fails with the field to fix', function () {
    fakeCoolifyApi();
    $workspace = Workspace::factory()->create();
    $read = function (string $url, string $token) use ($workspace) {
        $this->actingAs($workspace->owner)->post(coolifyImportsUrl($workspace), ['platform' => 'coolify', 'source' => 'api', 'url' => $url, 'api_key' => $token]);

        return Import::query()->latest('id')->first();
    };

    expect($read('https://coolify.example.com', 'cl_wrong'))
        ->status->toBe(Import::FAILED)
        ->error_field->toBe('api_key')
        ->error->toContain('Coolify turned down that API token.');

    expect($read('https://coolify.example.com', 'cl_blind'))
        ->status->toBe(Import::FAILED)
        ->error_field->toBe('api_key')
        ->error->toContain('That API token can’t see secrets')
        ->snapshot->toBeNull();

    expect($read('https://not-coolify.example.com', 'cl_good'))
        ->status->toBe(Import::FAILED)
        ->error_field->toBe('url')
        ->error->toContain('not like Coolify does');
});

test('Coolify is read only through its API, and its address has to be one', function () {
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)->post(coolifyImportsUrl($workspace), [
        'platform' => 'coolify', 'source' => 'file',
        'file' => UploadedFile::fake()->createWithContent('shop.dokploy', '{}'), 'passphrase' => 'correct horse battery',
    ])->assertSessionHasErrors('source');

    $this->actingAs($workspace->owner)->post(coolifyImportsUrl($workspace), [
        'platform' => 'coolify', 'source' => 'api', 'url' => 'ftp://coolify.example.com', 'api_key' => 'cl_good',
    ])->assertSessionHasErrors(['url' => 'Enter the address you open Coolify at, like https://coolify.example.com.']);

    $this->actingAs($workspace->owner)->post(coolifyImportsUrl($workspace), [
        'platform' => 'caprover', 'source' => 'api', 'url' => 'https://captain.example.com', 'api_key' => 'k',
    ])->assertSessionHasErrors('platform');

    expect(Import::query()->count())->toBe(0);
});

test('a Coolify import is read again on its page with a new token, not through the Dokploy tool', function () {
    fakeCoolifyApi();
    $workspace = Workspace::factory()->create();
    $this->actingAs($workspace->owner)->post(coolifyImportsUrl($workspace), [
        'platform' => 'coolify', 'source' => 'api', 'url' => 'https://coolify.example.com', 'api_key' => 'cl_good',
    ]);
    $import = Import::query()->sole();

    $this->actingAs($workspace->owner)->post(coolifyImportsUrl($workspace, "/{$import->id}/read"), ['api_key' => 'cl_good'])->assertSessionHasNoErrors();

    expect($import->fresh())->status->toBe(Import::READY)->credentials->toBeNull()
        ->and(ActivityLine::sentence(Activity::query()->where('action', 'import.read')->sole()))
        ->toBe("{$workspace->owner->name} read the import again from Coolify at https://coolify.example.com");
});

test('a machine running Coolify offers its import, and the dialog picks it', function () {
    $workspace = Workspace::factory()->create();
    $coolify = Machine::factory()->for($workspace)->create(['name' => 'old-box']);
    $coolify->forceFill(['inventory' => ['services' => [
        ['key' => 'docker:bceb', 'name' => 'coolify', 'manager' => 'docker', 'details' => ['image' => 'docker.io/coollabsio/coolify:4.7.6']],
        ['key' => 'docker:b180', 'name' => 'coolify-sentinel', 'manager' => 'docker', 'details' => ['image' => 'docker.io/coollabsio/sentinel:1.1.5']],
    ]]])->save();
    // Coolify's helper image runs on the servers it deploys to, not where Coolify itself runs.
    $helper = Machine::factory()->for($workspace)->create(['name' => 'worker-box']);
    $helper->forceFill(['inventory' => ['services' => [
        ['key' => 'docker:77aa', 'name' => 'coolify-helper', 'details' => ['image' => 'ghcr.io/coollabsio/coolify-helper:1.0.12']],
    ]]])->save();

    $this->actingAs($workspace->owner)->get($workspace->url().'/machines/'.$coolify->id)
        ->assertInertia(fn (Assert $p) => $p->where('importPlatform', 'coolify'));
    $this->actingAs($workspace->owner)->get($workspace->url().'/machines/'.$helper->id)
        ->assertInertia(fn (Assert $p) => $p->where('importPlatform', null));

    $this->actingAs($workspace->owner)->get($workspace->url().'/projects')
        ->assertInertia(fn (Assert $page) => $page->reloadOnly('importSetup', fn (Assert $reload) => $reload
            ->where('importSetup.machines', [
                ['id' => $coolify->id, 'name' => 'old-box', 'platform' => 'coolify'],
                ['id' => $helper->id, 'name' => 'worker-box', 'platform' => null],
            ])));

    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);
    $this->actingAs($member)->get($workspace->url().'/machines/'.$coolify->id)
        ->assertInertia(fn (Assert $p) => $p->where('importPlatform', null));
});

test('a Coolify without the calls for every database or for storage still reads, without what they’d add', function () {
    fakeCoolifyApi(broken: ['/databases' => 404, '/applications/app_web/storages' => 404]);
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)->post(coolifyImportsUrl($workspace), ['platform' => 'coolify', 'source' => 'api', 'url' => 'https://coolify.example.com', 'api_key' => 'cl_good']);

    $import = Import::query()->sole();
    $keys = collect(Imports::preview($import)['rows'])->pluck('key');
    expect($import->status)->toBe(Import::READY)
        ->and($keys)->not->toContain('keydb:kd_sessions')->toContain('postgres:pg_shop');
});

test('a Coolify failing at the calls for every database or for storage fails the read, rather than leave things out unsaid', function (string $path, int $status) {
    fakeCoolifyApi(broken: [$path => $status]);
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)->post(coolifyImportsUrl($workspace), ['platform' => 'coolify', 'source' => 'api', 'url' => 'https://coolify.example.com', 'api_key' => 'cl_good']);

    // Left out, apps would move without their databases or volumes.
    expect(Import::query()->sole())
        ->status->toBe(Import::FAILED)
        ->error->toBe("Coolify answered {$path} with an error ({$status}).");
})->with([
    'every database' => ['/databases', 500],
    'storage' => ['/applications/app_web/storages', 502],
]);
