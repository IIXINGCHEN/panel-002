<?php

use App\Jobs\MoveImport as MoveImportJob;
use App\Mcp\Scopes;
use App\Mcp\Tools\Import\ImportFromDokploy;
use App\Mcp\Tools\ImportTools;
use App\Models\Activity;
use App\Models\Import;
use App\Models\ImportItem;
use App\Models\Machine;
use App\Models\McpToken;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Imports\Dokploy\DokployMove;
use App\Support\Imports\Dokploy\DokploySnapshot;
use App\Support\Imports\Imports;
use App\Support\Monitors\HostResolver;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function () {
    config()->set('mcp.groups', [ImportTools::class]);
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        public function resolve(string $host): array
        {
            return ['203.0.113.20'];
        }
    });
});

test('an agent reads Dokploy through its API and sees what would move, without secrets', function () {
    Http::fake([
        'dokploy.example.com/api/project.all*' => Http::response([[
            'projectId' => 'prj_blog', 'name' => 'Blog',
            'environments' => [['environmentId' => 'env_prod', 'name' => 'production', 'applications' => [], 'compose' => [],
                'mariadb' => [['mariadbId' => 'mdb_1', 'name' => 'Blog DB']], 'postgres' => [], 'mysql' => [], 'mongo' => [], 'redis' => [], 'libsql' => []]],
        ]]),
        'dokploy.example.com/api/mariadb.one*' => Http::response([
            'mariadbId' => 'mdb_1', 'name' => 'Blog DB', 'appName' => 'blog-db-x1y2z3', 'databaseName' => 'blog', 'databaseUser' => 'blog',
            'databasePassword' => 'mariadb-secret', 'databaseRootPassword' => 'root-secret', 'dockerImage' => 'mariadb:11', 'mounts' => [],
        ]),
        'dokploy.example.com/api/*' => Http::response(['message' => 'Not found'], 404),
    ]);
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $key = mcpKey($workspace);

    $started = mcpCall($workspace, $key, 'import_from_dokploy', ['url' => 'https://dokploy.example.com/', 'api_key' => 'dk_1', 'machine' => 'web-1']);
    expect($started['error'])->toBeFalse()
        ->and($started['data']['import'])->toMatchArray(['label' => 'https://dokploy.example.com', 'source' => 'api', 'machine' => $machine->id])
        ->and($started['data']['url'])->toEndWith('/imports/'.Import::query()->sole()->id);

    $read = mcpCall($workspace, $key, 'get_import', ['import' => Import::query()->sole()->id]);
    expect($read['data']['import']['status'])->toBe('ready')
        ->and($read['data']['preview']['rows'])->toHaveCount(1)
        ->and($read['data']['preview']['rows'][0])->toMatchArray(['name' => 'Blog DB', 'type' => 'MariaDB', 'target' => 'blog-db', 'state' => 'ready'])
        ->and($read['text'])->not->toContain('mariadb-secret')->not->toContain('root-secret')->not->toContain('dk_1');

    $recent = mcpCall($workspace, $key, 'get_import');
    expect($recent['data']['imports'])->toHaveCount(1);

    expect(Activity::query()->sole())->action->toBe('import.create')->subject->toBe('https://dokploy.example.com')
        ->and(Activity::query()->sole()->meta)->toMatchArray(['via' => 'mcp', 'source' => 'api']);

    // The same tools answer the REST API.
    [, $apiKey] = McpToken::issueKey($workspace, $workspace->owner, 'CI', Scopes::ALL, McpToken::API);
    $this->withToken($apiKey)->getJson('/api/v1/imports/'.Import::query()->sole()->id)->assertOk()
        ->assertJsonPath('data.import.status', 'ready')
        ->assertJsonPath('data.preview.rows.0.target', 'blog-db');
});

test('importing takes a key that may change things and an admin, and stays in its workspace', function () {
    $workspace = Workspace::factory()->create();

    $readOnly = mcpCall($workspace, mcpKey($workspace, scopes: [Scopes::READ]), 'import_from_dokploy', ['url' => 'https://dokploy.example.com', 'api_key' => 'k']);
    expect($readOnly['error'])->toBeTrue();

    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);
    $asMember = mcpCall($workspace, mcpKey($workspace, $member), 'get_import');
    expect($asMember['error'])->toBeTrue();

    $other = Workspace::factory()->create();
    $theirs = Import::query()->forceCreate(['workspace_id' => $other->id, 'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://dokploy.example.com', 'status' => Import::READY]);
    $missing = mcpCall($workspace, mcpKey($workspace), 'get_import', ['import' => $theirs->id]);
    expect($missing['error'])->toBeTrue()->and($missing['text'])->toContain("No import #{$theirs->id} in this workspace");

    $bad = mcpCall($workspace, mcpKey($workspace), 'import_from_dokploy', ['url' => 'ftp://nope', 'api_key' => 'k']);
    expect($bad['error'])->toBeTrue()->and(Import::query()->where('workspace_id', $workspace->id)->count())->toBe(0);
});

test('the import tool says it calls outside, and an agent can’t start a second read while one runs', function () {
    expect(app(ImportFromDokploy::class)->openWorld())->toBeTrue();

    $workspace = Workspace::factory()->create();
    Import::query()->forceCreate(['workspace_id' => $workspace->id, 'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://dokploy.example.com', 'status' => Import::READING]);
    $second = mcpCall($workspace, mcpKey($workspace), 'import_from_dokploy', ['url' => 'https://dokploy.example.com', 'api_key' => 'k']);
    expect($second['error'])->toBeTrue()
        ->and($second['text'])->toContain('An import is still being read.')
        ->and(Import::query()->count())->toBe(1);
});

test('an agent moves a read import, and only with a machine', function () {
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => '0.1.1-pre.53', 'facts' => ['docker_version' => '28.5.0']])->save();
    $snapshot = DokploySnapshot::make([[
        'project' => ['projectId' => 'p', 'name' => 'Blog'],
        'environments' => [['environmentId' => 'e', 'name' => 'production']],
        'services' => [['kind' => 'redis', 'redisId' => 'r1', 'environmentId' => 'e', 'name' => 'cache', 'appName' => 'blog-cache-x1', 'databasePassword' => 'redis-secret']],
    ]]);
    $import = Import::query()->forceCreate(['workspace_id' => $workspace->id, 'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://dokploy.example.com', 'status' => Import::READY, 'snapshot' => $snapshot]);
    $key = mcpKey($workspace);

    $none = mcpCall($workspace, $key, 'move_import', ['import' => $import->id]);
    expect($none['error'])->toBeTrue()->and($none['text'])->toContain('Choose the machine');

    $import->forceFill(['machine_id' => $machine->id])->save();
    $moved = mcpCall($workspace, $key, 'move_import', ['import' => $import->id]);
    expect($moved['error'])->toBeFalse()
        ->and($moved['data']['moves']['redis:r1'])->toMatchArray(['state' => 'deploying', 'service' => 'cache'])
        ->and($moved['text'])->not->toContain('redis-secret')
        ->and(mcpCall($workspace, $key, 'get_import', ['import' => $import->id])['data']['moves']['redis:r1']['state'])->toBe('deploying');
});

test('an agent moves a Compose app only with a key that may run commands', function () {
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => '0.1.1-pre.53', 'facts' => ['docker_version' => '28.5.0']])->save();
    // Its text passes every check, and still sees every process on the machine as root.
    $snapshot = DokploySnapshot::make([[
        'project' => ['projectId' => 'p', 'name' => 'Edge'],
        'environments' => [['environmentId' => 'e', 'name' => 'production']],
        'services' => [['kind' => 'compose', 'composeId' => 'c1', 'environmentId' => 'e', 'name' => 'edge', 'appName' => 'edge-x1', 'sourceType' => 'raw', 'composeType' => 'docker-compose',
            'composeFile' => "services:\n  web:\n    image: alpine\n    pid: host\n    cap_add:\n      - SYS_ADMIN\n"]],
    ]]);
    $import = Import::query()->forceCreate(['workspace_id' => $workspace->id, 'machine_id' => $machine->id, 'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://dokploy.example.com', 'status' => Import::READY, 'snapshot' => $snapshot]);

    $writeOnly = mcpCall($workspace, mcpKey($workspace, scopes: [Scopes::READ, Scopes::WRITE]), 'move_import', ['import' => $import->id]);
    expect($writeOnly['error'])->toBeTrue()
        ->and($writeOnly['text'])->toContain('moving it needs a connection allowed to run commands')
        ->and(ImportItem::query()->count())->toBe(0);

    $commands = mcpCall($workspace, mcpKey($workspace, scopes: [Scopes::READ, Scopes::WRITE, Scopes::COMMANDS]), 'move_import', ['import' => $import->id]);
    expect($commands['error'])->toBeFalse()
        ->and($commands['data']['moves']['compose:c1']['state'])->toBe('deploying');
});

test('an agent is told an import is already moving, rather than queuing a move that does nothing', function () {
    Queue::fake();
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $snapshot = DokploySnapshot::make([[
        'project' => ['projectId' => 'p', 'name' => 'Blog'],
        'environments' => [['environmentId' => 'e', 'name' => 'production']],
        'services' => [['kind' => 'redis', 'redisId' => 'r1', 'environmentId' => 'e', 'name' => 'cache', 'appName' => 'blog-cache-x1', 'databasePassword' => 'redis-secret']],
    ]]);
    $import = Import::query()->forceCreate(['workspace_id' => $workspace->id, 'machine_id' => $machine->id, 'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://dokploy.example.com', 'status' => Import::READY, 'snapshot' => $snapshot]);
    // A move from the page holds the import's lock.
    Cache::lock("import-move:{$import->id}", 90)->get();

    $moved = mcpCall($workspace, mcpKey($workspace), 'move_import', ['import' => $import->id]);
    expect($moved['error'])->toBeTrue()
        ->and($moved['text'])->toContain('It’s already moving.')
        ->and(Activity::query()->where('action', 'import.move')->count())->toBe(0);
    Queue::assertNothingPushed();
});

test('an agent is told to read an import again once what it read is cleared', function () {
    Queue::fake();
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $import = Import::query()->forceCreate(['workspace_id' => $workspace->id, 'machine_id' => $machine->id, 'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://dokploy.example.com', 'status' => Import::READY, 'snapshot' => null]);

    $moved = mcpCall($workspace, mcpKey($workspace), 'move_import', ['import' => $import->id]);
    expect($moved['error'])->toBeTrue()
        ->and($moved['text'])->toContain('What it read was cleared after 30 days')->toContain('import_from_dokploy')
        ->and(mcpCall($workspace, mcpKey($workspace), 'get_import', ['import' => $import->id])['data']['import']['cleared'])->toBeTrue();
    Queue::assertNothingPushed();
});

test('a Compose app that turns ready after a write-only agent moved the import is left for the page', function () {
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    Queue::fake();
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => '0.1.1-pre.53', 'facts' => ['docker_version' => '28.5.0']])->save();
    $compose = fn (string $file) => ['kind' => 'compose', 'composeId' => 'c1', 'environmentId' => 'e', 'name' => 'edge', 'appName' => 'edge-x1', 'sourceType' => 'raw', 'composeType' => 'docker-compose', 'composeFile' => $file];
    $snapshot = fn (string $file) => DokploySnapshot::make([[
        'project' => ['projectId' => 'p', 'name' => 'Edge'],
        'environments' => [['environmentId' => 'e', 'name' => 'production']],
        'services' => [$compose($file), ['kind' => 'redis', 'redisId' => 'r1', 'environmentId' => 'e', 'name' => 'cache', 'appName' => 'edge-cache-x1', 'databasePassword' => 'redis-secret']],
    ]]);
    // Its Compose app waits (it shares a folder with Dokploy's copy), so a write-only key may move the rest.
    $import = Import::query()->forceCreate(['workspace_id' => $workspace->id, 'user_id' => $workspace->owner_id, 'machine_id' => $machine->id, 'platform' => 'dokploy', 'source' => 'api',
        'label' => 'https://dokploy.example.com', 'status' => Import::READY, 'snapshot' => $snapshot("services:\n  web:\n    image: alpine\n    pid: host\n    volumes:\n      - /srv/edge:/data\n")]);

    $moved = mcpCall($workspace, mcpKey($workspace, scopes: [Scopes::READ, Scopes::WRITE]), 'move_import', ['import' => $import->id]);
    expect($moved['error'])->toBeFalse();
    $job = null;
    Queue::assertPushed(MoveImportJob::class, function (MoveImportJob $pushed) use (&$job) {
        $job = $pushed;

        return $pushed->compose === false;
    });

    // Fixed in Dokploy and read again before the run: that isn't what the key asked to move, so the run stops.
    $import->forceFill(['snapshot' => $snapshot("services:\n  web:\n    image: alpine\n    pid: host\n")])->save();
    $job->handle(app(DokployMove::class));
    expect(Imports::moves($import))->toBe([])
        ->and($import->fresh()->error)->toStartWith('What it read or its machine changed after the move started.');

    // It's ready now, and still isn't the key's to deploy, on any run.
    app(DokployMove::class)->run($import->fresh(), $workspace->owner, compose: false);
    $moves = Imports::moves($import);
    expect($moves['redis:r1']['state'])->toBe(ImportItem::DEPLOYING)
        ->and($moves['compose:c1'])->toMatchArray(['state' => ImportItem::FAILED, 'service' => 'edge',
            'error' => 'Moving a Compose app takes a connection allowed to run commands. Move it from the import page.']);

    // With a key that may run commands, it goes.
    mcpCall($workspace, mcpKey($workspace, scopes: [Scopes::READ, Scopes::WRITE, Scopes::COMMANDS]), 'move_import', ['import' => $import->id]);
    Queue::assertPushed(MoveImportJob::class, fn (MoveImportJob $pushed) => $pushed->compose === true);
});

test('an agent reads an import again with a new key, from the address it was read from', function () {
    $answers = fn (string $name) => [
        'dokploy.example.com/api/project.all*' => Http::response([[
            'projectId' => 'prj_blog', 'name' => 'Blog',
            'environments' => [['environmentId' => 'env_prod', 'name' => 'production', 'applications' => [], 'compose' => [],
                'mariadb' => [['mariadbId' => 'mdb_1', 'name' => $name]], 'postgres' => [], 'mysql' => [], 'mongo' => [], 'redis' => [], 'libsql' => []]],
        ]]),
        'dokploy.example.com/api/mariadb.one*' => Http::response(['mariadbId' => 'mdb_1', 'name' => $name, 'appName' => 'blog-db-x1y2z3', 'databaseName' => 'blog', 'databaseRootPassword' => 'root-secret', 'dockerImage' => 'mariadb:11', 'mounts' => []]),
        'dokploy.example.com/api/*' => Http::response(['message' => 'Not found'], 404),
    ];
    Http::fake($answers('Blog DB'));
    $workspace = Workspace::factory()->create();
    $key = mcpKey($workspace);
    $import = Import::query()->find(mcpCall($workspace, $key, 'import_from_dokploy', ['url' => 'https://dokploy.example.com', 'api_key' => 'dk_1'])['data']['import']['id']);

    Http::swap(new Factory);
    Http::fake($answers('Blog database'));
    $again = mcpCall($workspace, $key, 'import_from_dokploy', ['import' => $import->id, 'api_key' => 'dk_2']);
    expect($again['error'])->toBeFalse()
        ->and($again['data']['import'])->toMatchArray(['id' => $import->id, 'status' => 'ready'])
        ->and(Import::query()->count())->toBe(1)
        ->and(mcpCall($workspace, $key, 'get_import', ['import' => $import->id])['data']['preview']['rows'][0]['name'])->toBe('Blog database');
    Http::assertSent(fn ($request) => $request->header('x-api-key') === ['dk_2'] && str_starts_with($request->url(), 'https://dokploy.example.com/'));

    // One read from an export reads again from a new export, on the page.
    $file = Import::query()->forceCreate(['workspace_id' => $workspace->id, 'platform' => 'dokploy', 'source' => 'file', 'label' => 'shop.dokploy', 'status' => Import::READY]);
    expect(mcpCall($workspace, $key, 'import_from_dokploy', ['import' => $file->id, 'api_key' => 'dk_2'])['text'])->toContain('read from an export file');
    // Another workspace's import isn't found.
    $other = Workspace::factory()->create();
    expect(mcpCall($other, mcpKey($other), 'import_from_dokploy', ['import' => $import->id, 'api_key' => 'dk_2'])['text'])->toContain("No import #{$import->id} in this workspace");
});

test('an agent reads an import again only from its own address, and not while a read runs', function () {
    $workspace = Workspace::factory()->create();
    $key = mcpKey($workspace);
    $import = Import::query()->forceCreate(['workspace_id' => $workspace->id, 'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://dokploy.example.com', 'status' => Import::READY]);

    expect(mcpCall($workspace, $key, 'import_from_dokploy', ['import' => $import->id, 'api_key' => 'dk_2', 'url' => 'https://elsewhere.example.com'])['error'])->toBeTrue();

    Import::query()->forceCreate(['workspace_id' => $workspace->id, 'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://other.example.com', 'status' => Import::READING]);
    expect(mcpCall($workspace, $key, 'import_from_dokploy', ['import' => $import->id, 'api_key' => 'dk_2'])['text'])->toContain('An import is still being read')
        ->and($import->fresh())->status->toBe(Import::READY)->credentials->toBeNull();
});

test('an agent copies an import’s data only once something has moved', function () {
    config()->set('imports.dokploy.copy', true);
    $workspace = Workspace::factory()->create();
    $import = Import::query()->forceCreate(['workspace_id' => $workspace->id, 'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://dokploy.example.com', 'status' => Import::READY,
        'snapshot' => DokploySnapshot::make([])]);

    $copy = mcpCall($workspace, mcpKey($workspace), 'copy_import_data', ['import' => $import->id]);
    expect($copy['error'])->toBeTrue()->and($copy['text'])->toContain('Nothing has moved yet');
});
