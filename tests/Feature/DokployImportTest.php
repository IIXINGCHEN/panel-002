<?php

use App\Jobs\ReadImport;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\GitHubInstallation;
use App\Models\Import;
use App\Models\ImportItem;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use App\Support\Imports\Dokploy\DokployApi;
use App\Support\Imports\Dokploy\DokployBundle;
use App\Support\Imports\Dokploy\DokployPreview;
use App\Support\Imports\Dokploy\DokploySnapshot;
use App\Support\Imports\ImportFailed;
use App\Support\Imports\Imports;
use App\Support\Imports\Scrypt;
use App\Support\Monitors\HostResolver;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        public function resolve(string $host): array
        {
            return str_ends_with($host, '.internal') ? [] : ['203.0.113.20'];
        }
    });
});

function dokployFixture(): string
{
    return (string) file_get_contents(base_path('tests/Fixtures/dokploy/shop.dokploy'));
}

/**
 * Dokploy's API for the same Shop project the export fixture holds, trimmed
 * to the fields ServerOS reads.
 */
/** @param  array<string, string>  $env  an app's env, by its id, in place of the fixture's */
function fakeDokployApi(string $base = 'https://dokploy.example.com', array $env = []): void
{
    $one = [
        'application' => [
            'app_store' => ['applicationId' => 'app_store', 'name' => 'Storefront', 'appName' => 'shop-storefront-k2j8x1', 'sourceType' => 'github', 'owner' => 'acme', 'repository' => 'storefront', 'branch' => 'main', 'buildType' => 'nixpacks', 'env' => 'DATABASE_URL=postgres://shop:s3cret-db-pass@shop-db-p9q2w0:5432/shop', 'replicas' => 1, 'serverId' => null, 'githubId' => 'gh_1',
                'environment' => ['environmentId' => 'env_prod', 'name' => 'production', 'env' => 'ENV_LEVEL=prod'],
                'domains' => [['host' => 'shop.example.com', 'path' => '/', 'port' => 3000, 'https' => true, 'domainType' => 'application', 'serviceName' => null]],
                'mounts' => [], 'redirects' => [], 'security' => [], 'ports' => [], 'github' => ['githubId' => 'gh_1']],
            'app_far' => ['applicationId' => 'app_far', 'name' => 'Worker', 'appName' => 'shop-worker-t5y6u7', 'sourceType' => 'docker', 'dockerImage' => 'ghcr.io/acme/worker:1', 'env' => '', 'replicas' => 1, 'serverId' => 'srv_eu',
                'domains' => [], 'mounts' => [], 'redirects' => [], 'security' => [], 'ports' => []],
        ],
        'postgres' => [
            'pg_shop' => ['postgresId' => 'pg_shop', 'name' => 'Shop DB', 'appName' => 'shop-db-p9q2w0', 'databaseName' => 'shop', 'databaseUser' => 'shop', 'databasePassword' => 's3cret-db-pass', 'dockerImage' => 'postgres:16', 'externalPort' => null, 'serverId' => null, 'mounts' => []],
        ],
    ];

    foreach ($env as $id => $value) {
        foreach ($one as $kind => $rows) {
            if (isset($rows[$id])) {
                $one[$kind][$id]['env'] = $value;
            }
        }
    }

    Http::fake(function ($request) use ($base, $one) {
        if (($request->header('x-api-key')[0] ?? null) !== 'dk_good') {
            return Http::response(['message' => 'Unauthorized'], 401);
        }
        $url = (string) $request->url();
        if (str_starts_with($url, "{$base}/api/project.all")) {
            return Http::response([[
                'projectId' => 'prj_shop', 'name' => 'Shop', 'env' => '',
                'projectTags' => [['tag' => ['name' => 'team:web', 'color' => '#3b82f6']]],
                'environments' => [[
                    'environmentId' => 'env_prod', 'name' => 'production', 'env' => '',
                    'applications' => [['applicationId' => 'app_store', 'name' => 'Storefront'], ['applicationId' => 'app_far', 'name' => 'Worker']],
                    'compose' => [], 'postgres' => [['postgresId' => 'pg_shop', 'name' => 'Shop DB']],
                    'mysql' => [], 'mariadb' => [], 'mongo' => [], 'redis' => [], 'libsql' => [],
                ]],
            ]]);
        }
        foreach ($one as $kind => $rows) {
            if (str_starts_with($url, "{$base}/api/{$kind}.one")) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

                return Http::response($rows[$query[$kind.'Id']] ?? null, isset($rows[$query[$kind.'Id']]) ? 200 : 404);
            }
        }
        if (str_starts_with($url, "{$base}/api/server.all")) {
            return Http::response([['serverId' => 'srv_eu', 'name' => 'eu-worker', 'ipAddress' => '198.51.100.7']]);
        }
        if (str_starts_with($url, "{$base}/api/settings.getDokployVersion")) {
            return Http::response(json_encode('v0.31.6'));
        }

        return Http::response(['message' => 'Not found'], 404);
    });
}

function importsUrl(Workspace $workspace, string $path = ''): string
{
    return $workspace->url().'/imports'.$path;
}

test('scrypt matches RFC 7914', function () {
    expect(bin2hex(Scrypt::derive('', '', 16, 1, 1, 64)))
        ->toBe('77d6576238657b203b19ca42c18a0497f16b4844e3074ae8dfdffa3fede21442fcd0069ded0948f8326a753a0fc81f17e8d3e0fb2e0d3628cf35e20c38d18906');
});

test('a Dokploy export opens with its passphrase and is turned down without it', function () {
    expect(DokployBundle::looksLikeOne(dokployFixture()))->toBeTrue()
        ->and(DokployBundle::looksLikeOne('{"format":"something-else"}'))->toBeFalse();

    expect(fn () => DokployBundle::open(dokployFixture(), 'not the passphrase'))
        ->toThrow(ImportFailed::class, 'The passphrase is wrong, or the file was changed after it was exported.');

    $broken = json_decode(dokployFixture(), true);
    $broken['tag'] = base64_encode('short');
    expect(fn () => DokployBundle::open((string) json_encode($broken), 'correct horse battery'))
        ->toThrow(ImportFailed::class, 'That Dokploy export is damaged. Export the project again.');
    $broken['formatVersion'] = 2;
    expect(fn () => DokployBundle::open((string) json_encode($broken), 'correct horse battery'))
        ->toThrow(ImportFailed::class, 'That export comes from a newer Dokploy than ServerOS can read yet.');
});

test('an export file is read in the background into a preview of every service, without showing its secrets', function () {
    $workspace = Workspace::factory()->create();
    $owner = $workspace->owner;
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);

    $response = $this->actingAs($owner)->post(importsUrl($workspace), [
        'source' => 'file',
        'file' => UploadedFile::fake()->createWithContent('shop-2026-12-01.dokploy', dokployFixture()),
        'passphrase' => 'correct horse battery',
        'machine' => $machine->id,
    ]);

    $import = Import::query()->sole();
    $response->assertRedirect(importsUrl($workspace, '/'.$import->id));
    expect($import)->status->toBe(Import::READY)
        ->source->toBe('file')
        ->label->toBe('shop-2026-12-01.dokploy')
        ->machine_id->toBe($machine->id)
        ->credentials->toBeNull()
        ->and(DokploySnapshot::count($import->snapshot))->toBe(7);

    // Kept encrypted: no secret is readable in the table.
    $raw = (string) json_encode(DB::table('imports')->where('id', $import->id)->first());
    expect($raw)->not->toContain('s3cret-db-pass')->not->toContain('sk_live_project_secret')->not->toContain('Storefront');

    $page = $this->actingAs($owner)->get(importsUrl($workspace, '/'.$import->id))->assertOk();
    $page->assertInertia(fn (Assert $p) => $p
        ->component('workspace/ImportShow')
        ->where('summary.status', 'ready')
        ->where('preview.projects', 1)
        ->where('preview.databases', 2)
        ->where('preview.domains', 4)
        ->where('preview.counts', ['ready' => 4, 'input' => 2, 'skip' => 1])
        ->where('preview.warnings.0', 'Backups, scheduled tasks, volume backups, deployments and the data in volumes and databases are not transferred.')
    );
    $content = $page->getContent();
    expect($content)->not->toContain('s3cret-db-pass')->not->toContain('redis-secret')->not->toContain('basic-auth-secret')->not->toContain('compose-secret');

    $rows = collect($page->viewData('page')['props']['preview']['rows'])->keyBy('key');
    expect($rows['application:app_store'])->toMatchArray([
        'name' => 'Storefront', 'type' => 'App', 'project' => 'Shop', 'environment' => 'production',
        'from' => 'acme/storefront @ main', 'target' => 'storefront', 'state' => 'input', 'domains' => ['shop.example.com'],
    ])
        ->and(array_column($rows['application:app_store']['notes'], 'text'))->toBe([
            'Connect GitHub for acme so ServerOS can build it.',
            'Builds with Railpack instead of Nixpacks.',
            'Its bind mount of /srv/shop/uploads at /app/public/uploads doesn’t come along, so it starts without those files.',
            'Its file at /app/public/robots.txt doesn’t come along. Add it again after it moves.',
            'Preview deployments become this project’s previews.',
        ])
        ->and($rows['application:app_admin'])->toMatchArray(['state' => 'skip', 'from' => 'acme/admin @ main'])
        ->and($rows['application:app_admin']['notes'][0])->toBe(['tone' => 'bad', 'text' => 'Apps from Gitea can’t be imported yet.'])
        ->and($rows['application:app_www'])->toMatchArray(['state' => 'ready', 'from' => 'nginx:1.27-alpine', 'target' => 'www'])
        ->and(array_column($rows['application:app_www']['notes'], 'text'))->toBe([
            'Runs as one container instead of 2 replicas.',
            'Its open port 8080 isn’t opened on ServerOS. Apps in the project still reach it.',
            'Set up its redirects and basic auth again after it moves.',
        ])
        ->and($rows['compose:cmp_stats'])->toMatchArray(['type' => 'Compose', 'state' => 'ready', 'from' => 'Compose file in Dokploy', 'domains' => ['stats.example.com']])
        ->and($rows['postgres:pg_shop'])->toMatchArray(['type' => 'PostgreSQL', 'from' => 'postgres:16', 'target' => 'shop-db', 'state' => 'ready'])
        ->and(array_column($rows['postgres:pg_shop']['notes'], 'text'))->toBe(['Its open port 5432 isn’t opened on ServerOS. Apps in the project still reach it.'])
        ->and($rows['redis:rd_cache'])->toMatchArray(['type' => 'Redis', 'target' => 'cache', 'state' => 'ready'])
        // Two Storefronts: the second one gets a number.
        ->and($rows['application:app_store_stg'])->toMatchArray(['environment' => 'staging', 'target' => 'storefront-2', 'state' => 'input']);

    expect(Activity::query()->get()->map(fn (Activity $a) => ActivityLine::sentence($a))->all())
        ->toBe(["{$owner->name} started an import from the Dokploy export shop-2026-12-01.dokploy"]);
});

test('an export with the wrong passphrase fails with a reason to fix', function () {
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)->post(importsUrl($workspace), [
        'source' => 'file',
        'file' => UploadedFile::fake()->createWithContent('shop.dokploy', dokployFixture()),
        'passphrase' => 'definitely not it',
    ]);

    expect(Import::query()->sole())
        ->status->toBe(Import::FAILED)
        ->error->toBe('The passphrase is wrong, or the file was changed after it was exported.')
        ->error_field->toBe('passphrase')
        ->credentials->toBeNull();
});

test('a file that isn’t an export, or a short passphrase, is turned down before anything is kept', function () {
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)->post(importsUrl($workspace), [
        'source' => 'file',
        'file' => UploadedFile::fake()->createWithContent('notes.json', '{"hello":"world"}'),
        'passphrase' => 'correct horse battery',
    ])->assertSessionHasErrors('file');
    $this->actingAs($workspace->owner)->post(importsUrl($workspace), [
        'source' => 'file',
        'file' => UploadedFile::fake()->createWithContent('shop.dokploy', dokployFixture()),
        'passphrase' => 'short',
    ])->assertSessionHasErrors('passphrase');
    $this->actingAs($workspace->owner)->post(importsUrl($workspace), ['source' => 'api', 'url' => 'not an address at all', 'api_key' => 'k'])
        ->assertSessionHasErrors('url');

    expect(Import::query()->count())->toBe(0);
});

test('Dokploy is read through its API, service by service, and the key isn’t kept once it’s read', function () {
    fakeDokployApi();
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);

    $this->actingAs($workspace->owner)->post(importsUrl($workspace), [
        'source' => 'api', 'url' => 'dokploy.example.com/api/', 'api_key' => ' dk_good ', 'machine' => $machine->id,
    ])->assertRedirect();

    $import = Import::query()->sole();
    expect($import)->status->toBe(Import::READY)
        ->label->toBe('https://dokploy.example.com')
        ->version->toBe('v0.31.6')
        ->credentials->toBeNull()
        ->and($import->snapshot['projects'][0]['tags'])->toBe([['name' => 'team:web', 'color' => '#3b82f6']])
        // project.all leaves environments' env out; a service's row carries it.
        ->and($import->snapshot['projects'][0]['environments'][0]['env'])->toBe('ENV_LEVEL=prod');

    Http::assertSent(fn ($request) => $request->url() === 'https://dokploy.example.com/api/application.one?applicationId=app_store'
        && $request->method() === 'GET' && $request->header('x-api-key') === ['dk_good']);
    Http::assertNotSent(fn ($request) => $request->method() !== 'GET');

    $rows = collect((new DokployPreview($import->snapshot, $workspace, $machine))->build()['rows'])->keyBy('key');
    expect($rows['application:app_store'])->toMatchArray(['state' => 'input', 'from' => 'acme/storefront @ main'])
        ->and($rows['application:app_store']['notes'][0])->toBe(['tone' => 'input', 'text' => 'Connect GitHub for acme so ServerOS can build it.'])
        ->and($rows['application:app_far'])->toMatchArray(['state' => 'input', 'server' => 'eu-worker'])
        ->and($rows['application:app_far']['notes'][0]['text'])->toBe('Runs on the Dokploy server eu-worker. Join it to ServerOS first.')
        ->and($rows['postgres:pg_shop'])->toMatchArray(['state' => 'ready', 'target' => 'shop-db']);

    // Once GitHub is connected for that owner and the server joins ServerOS, both can move.
    GitHubInstallation::query()->forceCreate(['workspace_id' => $workspace->id, 'installation_id' => 1, 'account_login' => 'Acme', 'account_type' => 'Organization']);
    Machine::factory()->for($workspace)->create(['name' => 'eu-1', 'ip_address' => '198.51.100.7']);
    $rows = collect((new DokployPreview($import->snapshot, $workspace, $machine))->build()['rows'])->keyBy('key');
    expect($rows['application:app_store']['state'])->toBe('ready')
        ->and($rows['application:app_far'])->toMatchArray(['state' => 'ready', 'server' => 'eu-1']);
});

test('a key Dokploy turns down, or an address ServerOS won’t call, fails the import with the field to fix', function () {
    fakeDokployApi();
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)->post(importsUrl($workspace), ['source' => 'api', 'url' => 'https://dokploy.example.com', 'api_key' => 'dk_wrong']);
    expect(Import::query()->latest('id')->first())
        ->status->toBe(Import::FAILED)
        ->error_field->toBe('api_key')
        ->error->toContain('Dokploy turned down that API key.');

    $this->actingAs($workspace->owner)->post(importsUrl($workspace), ['source' => 'api', 'url' => 'https://dokploy.internal', 'api_key' => 'dk_good']);
    expect(Import::query()->latest('id')->first())
        ->status->toBe(Import::FAILED)
        ->error_field->toBe('url')
        ->error->toContain('ServerOS can’t reach dokploy.internal');
});

test('reading happens in the background, and the page waits for it', function () {
    Queue::fake();
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)->post(importsUrl($workspace), ['source' => 'api', 'url' => 'https://dokploy.example.com', 'api_key' => 'dk_good']);

    $import = Import::query()->sole();
    Queue::assertPushed(ReadImport::class, fn (ReadImport $job) => $job->importId === $import->id);
    $this->actingAs($workspace->owner)->get(importsUrl($workspace, '/'.$import->id))
        ->assertInertia(fn (Assert $p) => $p->where('summary.status', 'reading')->where('preview', null));
});

test('a domain another app on the machine serves needs freeing first, and names it would take get a number', function () {
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $machine->forceFill(['inventory' => ['services' => [['key' => 'docker:5e6f', 'name' => 'serveros-www-web-1', 'details' => ['compose_project' => 'serveros-www', 'image' => 'nginx']]]]])->save();
    DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'www',
        'state' => 'succeeded', 'finished_at' => now(),
        'command' => ['job' => ['type' => 'deploy', 'service' => 'www', 'image' => 'nginx', 'domains' => ['www.example.com'], 'port' => 80]],
    ]);

    $tree = DokployBundle::open(dokployFixture(), 'correct horse battery');
    $rows = collect((new DokployPreview(DokploySnapshot::make([$tree]), $workspace, $machine))->build()['rows'])->keyBy('key');

    expect($rows['application:app_www'])->toMatchArray(['state' => 'input', 'target' => 'www-2'])
        ->and(array_column($rows['application:app_www']['notes'], 'text'))->toContain('www.example.com is already served by www on this machine.', 'Named www-2, since that name is taken.');
});

test('a git address keeps its credentials out of the preview, and a cut-off import says so', function () {
    $workspace = Workspace::factory()->create();
    $services = [['kind' => 'application', 'applicationId' => 'app_git', 'environmentId' => 'env', 'name' => 'Api', 'appName' => 'api-x1',
        'sourceType' => 'git', 'customGitUrl' => 'https://deploy:ghp_SeCrEtToKeN@git.example.com/acme/api.git', 'customGitBranch' => 'main']];
    for ($i = 0; $i < DokploySnapshot::MAX_SERVICES + 2; $i++) {
        $services[] = ['kind' => 'redis', 'redisId' => "rd_{$i}", 'environmentId' => 'env', 'name' => "Cache {$i}", 'appName' => "cache-{$i}"];
    }
    $snapshot = DokploySnapshot::make([['project' => ['projectId' => 'p', 'name' => 'Big'], 'environments' => [['environmentId' => 'env', 'name' => 'production']], 'services' => $services]]);
    $ssh = DokploySnapshot::make([['project' => ['projectId' => 'p', 'name' => 'Ssh'], 'environments' => [['environmentId' => 'env', 'name' => 'production']], 'services' => [
        ['kind' => 'application', 'applicationId' => 'app_ssh', 'environmentId' => 'env', 'name' => 'Api', 'appName' => 'api-x2', 'sourceType' => 'git', 'customGitUrl' => 'git@git.example.com:acme/api.git', 'buildType' => 'dockerfile'],
    ]]]);
    expect((new DokployPreview($ssh, $workspace, null))->build()['rows'][0])->toMatchArray(['state' => 'input', 'notes' => [['tone' => 'input', 'text' => 'Add a ServerOS deploy key to git@git.example.com:acme/api.git.']]]);

    $preview = (new DokployPreview($snapshot, $workspace, null))->build();
    expect(DokploySnapshot::count($snapshot))->toBe(DokploySnapshot::MAX_SERVICES)
        ->and($preview['warnings'])->toBe(['ServerOS reads 300 services at most, so 3 more aren’t shown here.', 'A moved app runs next to Dokploy’s copy with the same env, so both copies use anything outside the machine at once: a managed database, a queue, S3, scheduled jobs, mail.'])
        ->and($preview['rows'][0]['from'])->toBe('https://git.example.com/acme/api.git @ main')
        ->and($preview['rows'][0]['state'])->toBe('ready')
        ->and($preview['rows'][0]['notes'][0])->toBe(['tone' => 'warn', 'text' => 'If https://git.example.com/acme/api.git is private, add a ServerOS deploy key to it.'])
        ->and((string) json_encode($preview))->not->toContain('ghp_SeCrEtToKeN');

    $query = DokploySnapshot::make([['project' => ['projectId' => 'p', 'name' => 'Q'], 'environments' => [['environmentId' => 'env', 'name' => 'production']], 'services' => [
        ['kind' => 'application', 'applicationId' => 'app_q', 'environmentId' => 'env', 'name' => 'Api', 'appName' => 'api-x3', 'sourceType' => 'git', 'buildType' => 'dockerfile', 'customGitUrl' => 'https://git.example.com/acme/api.git?private_token=glpat-QueryToken#frag'],
    ]]]);
    $row = (new DokployPreview($query, $workspace, null))->build()['rows'][0];
    expect($row['from'])->toBe('https://git.example.com/acme/api.git')
        ->and((string) json_encode($row))->not->toContain('glpat-QueryToken');
});

test('two services in one import with the same domain, and a GitHub app limited to chosen repositories, are called out', function () {
    $workspace = Workspace::factory()->create();
    GitHubInstallation::query()->forceCreate(['workspace_id' => $workspace->id, 'installation_id' => 7, 'account_login' => 'acme', 'account_type' => 'Organization', 'repository_ids' => [11]]);
    $snapshot = DokploySnapshot::make([['project' => ['projectId' => 'p', 'name' => 'Shop'], 'environments' => [['environmentId' => 'env', 'name' => 'production']], 'services' => [
        ['kind' => 'application', 'applicationId' => 'web', 'environmentId' => 'env', 'name' => 'Web', 'appName' => 'web-1', 'sourceType' => 'github', 'owner' => 'acme', 'repository' => 'web', 'buildType' => 'dockerfile',
            'domains' => [['host' => 'shop.example.com', 'path' => '/', 'port' => 3000]]],
        ['kind' => 'application', 'applicationId' => 'api', 'environmentId' => 'env', 'name' => 'Api', 'appName' => 'api-1', 'sourceType' => 'docker', 'dockerImage' => 'acme/api:1',
            'domains' => [['host' => 'shop.example.com', 'path' => '/api', 'port' => 8080]]],
    ]]]);

    $rows = collect((new DokployPreview($snapshot, $workspace, null))->build()['rows'])->keyBy('key');
    expect($rows['application:web'])->toMatchArray(['state' => 'ready', 'notes' => [['tone' => 'warn', 'text' => 'ServerOS’s GitHub app sees only chosen repositories of acme. Check acme/web is one of them.']]])
        ->and($rows['application:api'])->toMatchArray(['state' => 'ready', 'domains' => ['shop.example.com/api'], 'notes' => [['tone' => 'warn', 'text' => 'It answers at shop.example.com/api. Once both have moved, open web’s site settings and send /api to api. If Dokploy took the path off, choose Take the path off too.']]]);
});

/**
 * An import of Docker image apps with these domains, as its rows by app name.
 *
 * @param  array<string, list<array<string, mixed>>>  $apps
 */
function dokployDomainRows(array $apps, ?Machine $machine = null)
{
    $snapshot = DokploySnapshot::make([['project' => ['projectId' => 'p', 'name' => 'Mods'], 'environments' => [['environmentId' => 'env', 'name' => 'production']], 'services' => array_map(
        fn (string $name) => ['kind' => 'application', 'applicationId' => $name, 'environmentId' => 'env', 'name' => $name, 'appName' => $name.'-x1', 'sourceType' => 'docker', 'dockerImage' => "acme/{$name}:1", 'domains' => $apps[$name]],
        array_keys($apps),
    )]]);

    return collect((new DokployPreview($snapshot, $machine?->workspace ?? Workspace::factory()->create(), $machine))->build()['rows'])->keyBy('target');
}

test('an app with only a path on another app’s domain says how to serve the path here', function () {
    config()->set('daemon.site_paths_since', '0.1.1-pre.68');
    // The path comes first, so the domain still goes to the app that has all of it.
    $apps = [
        'wiki' => [['host' => 'mods.example.com', 'path' => '/wiki/', 'stripPath' => true, 'internalPath' => '/', 'port' => 3000]],
        'api' => [['host' => 'mods.example.com', 'path' => '/api', 'stripPath' => false, 'internalPath' => '/v1', 'port' => 8080]],
        'site' => [['host' => 'mods.example.com', 'path' => '/', 'port' => 80]],
        'other' => [['host' => 'mods.example.com', 'path' => '/api', 'port' => 9000]],
    ];
    $rows = dokployDomainRows($apps);

    expect($rows['wiki'])->toMatchArray(['state' => 'ready', 'domains' => ['mods.example.com/wiki'], 'notes' => [
        ['tone' => 'warn', 'text' => 'It answers at mods.example.com/wiki, with /wiki taken off. Once both have moved, open site’s site settings, send /wiki to wiki and choose Take the path off.'],
    ]])
        ->and($rows['api'])->toMatchArray(['state' => 'ready', 'notes' => [
            ['tone' => 'warn', 'text' => 'It answers at mods.example.com/api. Once both have moved, open site’s site settings and send /api to api.'],
            ['tone' => 'warn', 'text' => 'Dokploy adds /v1 to what it’s asked at mods.example.com/api. ServerOS doesn’t, so the app has to answer without it.'],
        ]])
        ->and($rows['site'])->toMatchArray(['state' => 'ready', 'domains' => ['mods.example.com'], 'notes' => []])
        ->and($rows['other'])->toMatchArray(['state' => 'input', 'notes' => [
            ['tone' => 'input', 'text' => 'mods.example.com/api is also used by api in this import. A domain goes to one app on a machine.'],
        ]]);

    // A machine whose daemon is too old for it is told apart.
    $machine = Machine::factory()->create();
    $machine->forceFill(['daemon_version' => '0.1.1-pre.67'])->save();
    expect(dokployDomainRows($apps, $machine)['wiki']['notes'][0]['text'])->toBe('On Dokploy it answers at mods.example.com/wiki. A domain goes to one app here, so give it a domain of its own.');
    $machine->forceFill(['daemon_version' => '0.1.1-pre.68'])->save();
    expect(dokployDomainRows($apps, $machine)['wiki']['notes'][0]['text'])->toContain('send /wiki to wiki');
});

test('a path nothing else shares the domain of, or on the app’s own domain, is said rather than dropped', function () {
    $rows = dokployDomainRows([
        'docs' => [['host' => 'docs.example.com', 'path' => '/v2', 'port' => 80]],
        'shop' => [['host' => 'shop.example.com', 'path' => '/', 'port' => 3000], ['host' => 'shop.example.com', 'path' => '/admin', 'port' => 4000]],
        'blog' => [['host' => 'blog.example.com', 'path' => '/', 'port' => 3000], ['host' => 'blog.example.com', 'path' => '/feed', 'port' => 3000]],
    ]);

    expect($rows['docs'])->toMatchArray(['state' => 'ready', 'notes' => [['tone' => 'warn', 'text' => 'On Dokploy it only answers at docs.example.com/v2. Here it gets every path on docs.example.com.']]])
        ->and($rows['shop'])->toMatchArray(['state' => 'ready', 'domains' => ['shop.example.com', 'shop.example.com/admin'], 'notes' => [['tone' => 'warn', 'text' => 'On Dokploy, shop.example.com/admin goes to another part of this app. Here all of shop.example.com goes to one port of it.']]])
        ->and($rows['blog'])->toMatchArray(['state' => 'ready', 'notes' => []]);
});

test('a turned-down import keeps its key and passphrase out of the session, and a read still running isn’t marked failed', function () {
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)->post(importsUrl($workspace), ['source' => 'api', 'url' => 'https://dokploy.example.com', 'api_key' => 'dk_secret_key', 'machine' => 999999])
        ->assertSessionHasErrors('machine');
    expect(session()->getOldInput())->toHaveKey('url')->not->toHaveKey('api_key');
    $this->actingAs($workspace->owner)->post(importsUrl($workspace), ['source' => 'file', 'passphrase' => 'a passphrase that is long'])
        ->assertSessionHasErrors('file');
    expect(session()->getOldInput())->not->toHaveKey('passphrase');

    $import = Import::query()->forceCreate(['workspace_id' => $workspace->id, 'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://dokploy.example.com', 'status' => Import::READING]);
    (new ReadImport($import->id))->failed(new RuntimeException('second delivery'));
    expect($import->fresh()->status)->toBe(Import::READING);
    $this->travel(301)->seconds();
    (new ReadImport($import->id))->failed(new RuntimeException('timed out'));
    expect($import->fresh())->status->toBe(Import::FAILED)->error->toBe('Reading it took too long. Try again.')->credentials->toBeNull();
});

test('only workspace admins can import, and only in their own workspace', function () {
    $workspace = Workspace::factory()->create();
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);
    $import = Import::query()->forceCreate(['workspace_id' => $workspace->id, 'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://dokploy.example.com', 'status' => Import::FAILED]);

    $this->actingAs($member)->post(importsUrl($workspace), ['source' => 'api', 'url' => 'https://dokploy.example.com', 'api_key' => 'k'])->assertForbidden();
    $this->actingAs($member)->get(importsUrl($workspace, '/'.$import->id))->assertForbidden();
    $this->actingAs($member)->delete(importsUrl($workspace, '/'.$import->id))->assertForbidden();

    $other = Workspace::factory()->create();
    $this->actingAs($other->owner)->get(importsUrl($other, '/'.$import->id))->assertNotFound();
    $this->actingAs($other->owner)->delete(importsUrl($other, '/'.$import->id))->assertNotFound();

    $admin = User::factory()->create();
    $workspace->members()->attach($admin, ['role' => 'admin']);
    $this->actingAs($admin)->get(importsUrl($workspace, '/'.$import->id))->assertOk();
});

test('an import can change where it moves to, and be discarded', function () {
    $workspace = Workspace::factory()->create();
    $owner = $workspace->owner;
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $elsewhere = Machine::factory()->create();
    $import = Import::query()->forceCreate(['workspace_id' => $workspace->id, 'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://dokploy.example.com', 'status' => Import::READY, 'credentials' => ['url' => 'https://dokploy.example.com', 'key' => 'k']]);

    $this->actingAs($owner)->patch(importsUrl($workspace, '/'.$import->id), ['machine' => $elsewhere->id])->assertSessionHasErrors('machine');
    $this->actingAs($owner)->patch(importsUrl($workspace, '/'.$import->id), ['machine' => $machine->id])->assertSessionHasNoErrors();
    expect($import->fresh()->machine_id)->toBe($machine->id);

    $this->actingAs($owner)->patch(importsUrl($workspace, '/'.$import->id), ['machine' => null])->assertSessionHasNoErrors();
    $this->actingAs($owner)->delete(importsUrl($workspace, '/'.$import->id))->assertRedirect($workspace->url().'/services');
    expect(Import::query()->count())->toBe(0)
        ->and(Activity::query()->orderBy('id')->get()->map(fn (Activity $a) => ActivityLine::sentence($a))->all())->toBe([
            "{$owner->name} chose the machine for the import from https://dokploy.example.com (web-1)",
            "{$owner->name} cleared the machine for the import from https://dokploy.example.com",
            "{$owner->name} discarded the import from https://dokploy.example.com",
        ]);
});

test('a machine running Dokploy offers the import, and the dialog picks it', function () {
    $workspace = Workspace::factory()->create();
    $dokploy = Machine::factory()->for($workspace)->create(['name' => 'old-box']);
    $dokploy->forceFill(['inventory' => ['services' => [
        ['key' => 'docker:9f1c', 'name' => 'dokploy.1.x8f7c6v5b4', 'manager' => 'docker', 'details' => ['image' => 'dokploy/dokploy:v0.31.6']],
    ]]])->save();
    $plain = Machine::factory()->for($workspace)->create(['name' => 'new-box']);
    $plain->forceFill(['inventory' => ['services' => [['key' => 'docker:1a2b', 'name' => 'web', 'details' => ['image' => 'nginx:1.27']]]]])->save();

    $this->actingAs($workspace->owner)->get($workspace->url().'/machines/'.$dokploy->id)
        ->assertInertia(fn (Assert $p) => $p->where('importPlatform', 'dokploy'));
    $this->actingAs($workspace->owner)->get($workspace->url().'/machines/'.$plain->id)
        ->assertInertia(fn (Assert $p) => $p->where('importPlatform', null));

    $this->actingAs($workspace->owner)->get($workspace->url().'/services')
        ->assertInertia(fn (Assert $page) => $page->missing('importSetup')->reloadOnly('importSetup', fn (Assert $reload) => $reload
            ->where('importSetup.machines', [
                ['id' => $plain->id, 'name' => 'new-box', 'platform' => null],
                ['id' => $dokploy->id, 'name' => 'old-box', 'platform' => 'dokploy'],
            ])
            ->where('importSetup.imports', [])));

    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);
    $this->actingAs($member)->get($workspace->url().'/machines/'.$dokploy->id)
        ->assertInertia(fn (Assert $p) => $p->where('importPlatform', null));
});

/** An export of the given JSON, sealed with a passphrase the way Dokploy seals one. */
function sealDokployBundle(string $json, string $passphrase): string
{
    $salt = random_bytes(16);
    $iv = random_bytes(12);
    $key = Scrypt::derive($passphrase, $salt, 32768, 8, 1, 32);
    $data = openssl_encrypt((string) gzencode($json), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, DokployBundle::FORMAT.':1');

    return (string) json_encode(['format' => DokployBundle::FORMAT, 'formatVersion' => 1, 'kdf' => ['salt' => base64_encode($salt)], 'iv' => base64_encode($iv), 'tag' => base64_encode($tag), 'data' => base64_encode((string) $data)]);
}

test('a key, an export or a passphrase isn’t kept after a read that failed either', function () {
    fakeDokployApi();
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)->post(importsUrl($workspace), ['source' => 'api', 'url' => 'https://dokploy.example.com', 'api_key' => 'dk_bad'])->assertRedirect();
    expect(Import::query()->sole())->status->toBe(Import::FAILED)->credentials->toBeNull();
});

test('reads that stopped without saying so fail and drop what they were read with, and imports go after a week', function () {
    $workspace = Workspace::factory()->create();
    $make = fn (string $status, array $credentials = []) => Import::query()->forceCreate(['workspace_id' => $workspace->id, 'platform' => 'dokploy', 'source' => 'file', 'label' => 'shop.dokploy', 'status' => $status, 'credentials' => $credentials ?: null]);

    $this->travel(-8)->days();
    $old = $make(Import::READY);
    $this->travelBack();
    $this->travel(-11)->minutes();
    $stopped = $make(Import::READING, ['bundle' => 'export', 'passphrase' => 'a long passphrase']);
    $this->travelBack();
    $reading = $make(Import::READING, ['bundle' => 'export', 'passphrase' => 'a long passphrase']);
    $recent = $make(Import::READY);
    // One whose services moved stays, however old.
    $this->travel(-30)->days();
    $moved = $make(Import::READY);
    ImportItem::query()->forceCreate(['import_id' => $moved->id, 'key' => 'redis:r1', 'service' => 'cache', 'state' => ImportItem::DONE]);
    $this->travelBack();

    $this->artisan('imports:tidy')->assertSuccessful();

    expect(Import::query()->find($old->id))->toBeNull()
        ->and($stopped->fresh())->status->toBe(Import::FAILED)->credentials->toBeNull()->error->toBe('Reading it took too long. Try again.')
        ->and($reading->fresh())->status->toBe(Import::READING)->credentials->not->toBeNull()
        ->and($recent->fresh())->not->toBeNull()
        ->and($moved->fresh())->not->toBeNull();
});

test('a read that’s too large is turned down: an export that opens up too far, an answer, or what it would keep', function () {
    // An export that opens up to more than ServerOS reads: anyone can make one, since they pick the passphrase.
    $bundle = sealDokployBundle(json_encode(['project' => ['name' => str_repeat('a', DokployBundle::MAX_BYTES)], 'environments' => [], 'services' => []]), 'a passphrase that is long');
    expect(fn () => DokployBundle::open($bundle, 'a passphrase that is long'))
        ->toThrow(ImportFailed::class, 'That export opens up to more than ServerOS reads. Export one project at a time.');

    // An answer from Dokploy larger than any it gives.
    fakeDokployApi(env: ['app_store' => str_repeat('A=1'.PHP_EOL, (int) (DokployApi::MAX_RESPONSE_BYTES / 4) + 10)]);
    $workspace = Workspace::factory()->create();
    $this->actingAs($workspace->owner)->post(importsUrl($workspace), ['source' => 'api', 'url' => 'https://dokploy.example.com', 'api_key' => 'dk_good'])->assertRedirect();
    expect(Import::query()->sole())->status->toBe(Import::FAILED)
        ->error->toBe('Dokploy’s answer for application.one was larger than ServerOS reads. Export the project from Dokploy and import the file instead.');

    // Answers each small enough, which together come to more than an import keeps.
    Import::query()->delete();
    Http::swap(new HttpFactory);
    $big = str_repeat('B', (int) (DokploySnapshot::MAX_BYTES / 3) + 1000);
    fakeDokployApi(env: ['app_store' => $big, 'app_far' => $big, 'pg_shop' => $big]);
    $this->actingAs($workspace->owner)->post(importsUrl($workspace), ['source' => 'api', 'url' => 'https://dokploy.example.com', 'api_key' => 'dk_good'])->assertRedirect();
    expect(Import::query()->sole())->status->toBe(Import::FAILED)
        ->error->toBe('That’s more than ServerOS keeps in one import. Export one project from Dokploy and import the file instead.');
});

test('a workspace reads one import at a time', function () {
    $workspace = Workspace::factory()->create();
    Import::query()->forceCreate(['workspace_id' => $workspace->id, 'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://dokploy.example.com', 'status' => Import::READING]);

    $this->actingAs($workspace->owner)->post(importsUrl($workspace), ['source' => 'api', 'url' => 'https://dokploy.example.com', 'api_key' => 'dk_good'])
        ->assertSessionHasErrors(['source' => 'An import is still being read. Wait for it to finish, then start another.']);
    expect(Import::query()->count())->toBe(1);
});

test('changing where an import moves to needs an admin of its own workspace', function () {
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);
    $import = Import::query()->forceCreate(['workspace_id' => $workspace->id, 'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://dokploy.example.com', 'status' => Import::READY]);

    $this->actingAs($member)->patch(importsUrl($workspace, '/'.$import->id), ['machine' => $machine->id])->assertForbidden();
    $other = Workspace::factory()->create();
    $this->actingAs($other->owner)->patch(importsUrl($other, '/'.$import->id), ['machine' => null])->assertNotFound();
    expect($import->fresh()->machine_id)->toBeNull();
});

test('an import is read again with a new key, showing what changed in Dokploy, and the key isn’t kept', function () {
    fakeDokployApi();
    $workspace = Workspace::factory()->create();
    $this->actingAs($workspace->owner)->post(importsUrl($workspace), ['source' => 'api', 'url' => 'https://dokploy.example.com', 'api_key' => 'dk_good']);
    $import = Import::query()->sole();
    expect(json_encode($import->snapshot))->not->toContain('CHANGED_IN_DOKPLOY');

    // Changed in Dokploy since.
    Http::swap(new HttpFactory);
    fakeDokployApi(env: ['app_store' => 'CHANGED_IN_DOKPLOY=1']);
    $this->actingAs($workspace->owner)->post(importsUrl($workspace, "/{$import->id}/read"), ['api_key' => ' dk_good '])->assertSessionHasNoErrors();

    expect($import->fresh())->status->toBe(Import::READY)->credentials->toBeNull()->error->toBeNull()
        ->and(json_encode($import->fresh()->snapshot))->toContain('CHANGED_IN_DOKPLOY')
        ->and(Import::query()->count())->toBe(1)
        ->and(ActivityLine::sentence(Activity::query()->where('action', 'import.read')->sole()))->toContain('read the import again from Dokploy at https://dokploy.example.com');
    Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://dokploy.example.com/api/') && $request->header('x-api-key') === ['dk_good']);
});

test('a read again that fails keeps what it read before, and says why', function () {
    fakeDokployApi();
    $workspace = Workspace::factory()->create();
    $this->actingAs($workspace->owner)->post(importsUrl($workspace), ['source' => 'api', 'url' => 'https://dokploy.example.com', 'api_key' => 'dk_good']);
    $import = Import::query()->sole();
    $before = $import->snapshot;

    $this->actingAs($workspace->owner)->post(importsUrl($workspace, "/{$import->id}/read"), ['api_key' => 'dk_wrong'])->assertSessionHasNoErrors();
    expect($import->fresh())->status->toBe(Import::READY)->snapshot->toBe($before)->credentials->toBeNull()
        ->error_field->toBe('api_key')->error->toContain('Dokploy turned down that API key.');
    $this->actingAs($workspace->owner)->get(importsUrl($workspace, '/'.$import->id))
        ->assertInertia(fn (Assert $p) => $p->where('summary.status', 'ready')->where('summary.error', fn ($e) => str_contains((string) $e, 'Dokploy turned down that API key.'))->whereNot('preview', null));

    // A good key reads it, and the note goes.
    $this->actingAs($workspace->owner)->post(importsUrl($workspace, "/{$import->id}/read"), ['api_key' => 'dk_good']);
    expect($import->fresh())->status->toBe(Import::READY)->error->toBeNull()->error_field->toBeNull();
});

test('an import read from an export is read again from a new export', function () {
    $workspace = Workspace::factory()->create();
    $this->actingAs($workspace->owner)->post(importsUrl($workspace), [
        'source' => 'file', 'file' => UploadedFile::fake()->createWithContent('shop.dokploy', dokployFixture()), 'passphrase' => 'correct horse battery',
    ]);
    $import = Import::query()->sole();
    $import->forceFill(['snapshot' => DokploySnapshot::make([])])->save();

    $this->actingAs($workspace->owner)->post(importsUrl($workspace, "/{$import->id}/read"), ['api_key' => 'dk_good'])
        ->assertSessionHasErrors(['file', 'passphrase']);
    $this->actingAs($workspace->owner)->post(importsUrl($workspace, "/{$import->id}/read"), [
        'file' => UploadedFile::fake()->createWithContent('notes.txt', 'not an export'), 'passphrase' => 'correct horse battery',
    ])->assertSessionHasErrors('file');
    $this->actingAs($workspace->owner)->post(importsUrl($workspace, "/{$import->id}/read"), [
        'file' => UploadedFile::fake()->createWithContent('shop.dokploy', dokployFixture()), 'passphrase' => 'correct horse battery',
    ])->assertSessionHasNoErrors();

    expect($import->fresh())->status->toBe(Import::READY)->credentials->toBeNull()
        ->and(DokploySnapshot::count($import->fresh()->snapshot))->toBeGreaterThan(0);
});

test('reading again needs an admin of its own workspace, and one read at a time', function () {
    Queue::fake();
    $workspace = Workspace::factory()->create();
    $import = Import::query()->forceCreate(['workspace_id' => $workspace->id, 'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://dokploy.example.com', 'status' => Import::READY, 'snapshot' => DokploySnapshot::make([])]);
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);
    $other = Workspace::factory()->create();

    $this->actingAs($member)->post(importsUrl($workspace, "/{$import->id}/read"), ['api_key' => 'dk_good'])->assertForbidden();
    $this->actingAs($other->owner)->post(importsUrl($other, "/{$import->id}/read"), ['api_key' => 'dk_good'])->assertNotFound();
    $this->actingAs($workspace->owner)->post(importsUrl($workspace, "/{$import->id}/read"), [])->assertSessionHasErrors('api_key');

    Import::query()->forceCreate(['workspace_id' => $workspace->id, 'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://other.example.com', 'status' => Import::READING]);
    $this->actingAs($workspace->owner)->post(importsUrl($workspace, "/{$import->id}/read"), ['api_key' => 'dk_good'])
        ->assertSessionHasErrors(['import' => 'An import is still being read. Wait for it to finish, then start another.']);
    Queue::assertNothingPushed();
    expect($import->fresh())->status->toBe(Import::READY)->credentials->toBeNull();
});

test('a read again that stops without saying so goes back to what it read before', function () {
    $workspace = Workspace::factory()->create();
    $snapshot = DokploySnapshot::make([]);
    $make = fn () => Import::query()->forceCreate(['workspace_id' => $workspace->id, 'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://dokploy.example.com',
        'status' => Import::READING, 'snapshot' => $snapshot, 'credentials' => ['url' => 'https://dokploy.example.com', 'key' => 'dk_good']]);
    $this->travel(-11)->minutes();
    $stopped = $make();
    $this->travelBack();
    $this->travel(-6)->minutes();
    $timedOut = $make();
    $this->travelBack();

    (new ReadImport($timedOut->id))->failed(new RuntimeException('timed out'));
    $this->artisan('imports:tidy')->assertSuccessful();

    foreach ([$stopped, $timedOut] as $import) {
        expect($import->fresh())->status->toBe(Import::READY)->snapshot->toBe($snapshot)->credentials->toBeNull()
            ->error->toBe('Reading it took too long. Try again.');
    }
});

test('a read again of an import made long ago counts as reading from when it started', function () {
    Queue::fake();
    $workspace = Workspace::factory()->create();
    $this->travel(-1)->days();
    $import = Import::query()->forceCreate(['workspace_id' => $workspace->id, 'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://dokploy.example.com', 'status' => Import::READY, 'snapshot' => DokploySnapshot::make([]), 'read_at' => now()]);
    $this->travelBack();

    $this->actingAs($workspace->owner)->post(importsUrl($workspace, "/{$import->id}/read"), ['api_key' => 'dk_good'])->assertSessionHasNoErrors();
    $this->artisan('imports:tidy')->assertSuccessful();
    (new ReadImport($import->id))->failed(new RuntimeException('second delivery'));

    expect($import->fresh())->status->toBe(Import::READING)->credentials->not->toBeNull()
        ->and(Imports::reading($workspace))->toBeTrue();
    // Nor can its machine change under it.
    $this->actingAs($workspace->owner)->patch(importsUrl($workspace, "/{$import->id}"), ['machine' => null])
        ->assertSessionHasErrors(['machine' => 'Wait until it’s read, then change it.']);
});

test('a read that finished isn’t marked stopped by a late word that it took too long', function () {
    $workspace = Workspace::factory()->create();
    $import = Import::query()->forceCreate(['workspace_id' => $workspace->id, 'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://dokploy.example.com', 'status' => Import::READING]);
    $seen = Import::query()->findOrFail($import->id);
    // The read finishes after the late word loaded the row.
    Import::query()->findOrFail($import->id)->forceFill(['status' => Import::READY, 'snapshot' => DokploySnapshot::make([])])->save();

    ReadImport::stop($seen, 'Reading it took too long. Try again.');

    expect($import->fresh())->status->toBe(Import::READY)->error->toBeNull();
});

test('an export of another project doesn’t take an import’s place, and a wrong passphrase keeps what it read', function () {
    $workspace = Workspace::factory()->create();
    $import = Import::query()->forceCreate(['workspace_id' => $workspace->id, 'platform' => 'dokploy', 'source' => 'file', 'label' => 'blog.dokploy', 'status' => Import::READY,
        'snapshot' => DokploySnapshot::make([['project' => ['projectId' => 'prj_blog', 'name' => 'Blog'], 'environments' => [], 'services' => []]])]);
    $before = $import->snapshot;

    $this->actingAs($workspace->owner)->post(importsUrl($workspace, "/{$import->id}/read"), [
        'file' => UploadedFile::fake()->createWithContent('shop.dokploy', dokployFixture()), 'passphrase' => 'correct horse battery',
    ])->assertSessionHasNoErrors();
    expect($import->fresh())->status->toBe(Import::READY)->snapshot->toBe($before)->error_field->toBe('file')
        ->error->toBe('That export is of another project. Export the same project from Dokploy, then read it again.');

    $this->actingAs($workspace->owner)->post(importsUrl($workspace, "/{$import->id}/read"), [
        'file' => UploadedFile::fake()->createWithContent('blog.dokploy', dokployFixture()), 'passphrase' => 'not the right passphrase',
    ]);
    expect($import->fresh())->status->toBe(Import::READY)->snapshot->toBe($before)->error_field->toBe('passphrase');
});

test('an import that couldn’t be read, read again without luck, stays failed', function () {
    fakeDokployApi();
    $workspace = Workspace::factory()->create();
    $this->actingAs($workspace->owner)->post(importsUrl($workspace), ['source' => 'api', 'url' => 'https://dokploy.example.com', 'api_key' => 'dk_wrong']);
    $import = Import::query()->sole();
    expect($import->status)->toBe(Import::FAILED);

    $this->actingAs($workspace->owner)->post(importsUrl($workspace, "/{$import->id}/read"), ['api_key' => 'dk_still_wrong']);
    expect($import->fresh())->status->toBe(Import::FAILED)->snapshot->toBeNull()->error_field->toBe('api_key');

    $this->actingAs($workspace->owner)->post(importsUrl($workspace, "/{$import->id}/read"), ['api_key' => 'dk_good']);
    expect($import->fresh())->status->toBe(Import::READY)->error->toBeNull();
});

test('an address too long to keep isn’t read, and a week counts from the last read', function () {
    $workspace = Workspace::factory()->create();
    $this->actingAs($workspace->owner)->post(importsUrl($workspace), ['source' => 'api', 'url' => 'https://dokploy.example.com/'.str_repeat('a', 300), 'api_key' => 'dk_good'])
        ->assertSessionHasErrors(['url' => 'That address is too long. Use the one Dokploy opens at, like https://dokploy.example.com.']);
    expect(Import::query()->count())->toBe(0);

    $this->travel(-8)->days();
    $readAgain = Import::query()->forceCreate(['workspace_id' => $workspace->id, 'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://dokploy.example.com', 'status' => Import::READY]);
    $old = Import::query()->forceCreate(['workspace_id' => $workspace->id, 'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://dokploy.example.com', 'status' => Import::READY, 'read_at' => now()]);
    $this->travelBack();
    $readAgain->forceFill(['read_at' => now()->subDay()])->save();

    $this->artisan('imports:tidy')->assertSuccessful();
    expect(Import::query()->find($readAgain->id))->not->toBeNull()->and(Import::query()->find($old->id))->toBeNull();
});
