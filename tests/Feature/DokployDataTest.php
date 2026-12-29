<?php

use App\Enums\Plan;
use App\Enums\WorkspacePermission;
use App\Mcp\Scopes;
use App\Mcp\Tools\Import\CopyImportData;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Import;
use App\Models\ImportItem;
use App\Models\Machine;
use App\Models\McpToken;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceCustomRole;
use App\Support\Activity\ActivityLine;
use App\Support\DaemonJobQueue;
use App\Support\Imports\Dokploy\DokployData;
use App\Support\Imports\Dokploy\DokploySnapshot;
use App\Support\Imports\Imports;
use Illuminate\Http\Client\Request as GatewayRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * A machine running Dokploy's Postgres, MySQL and Redis containers, and an
 * import whose databases have moved next to them, into ServerOS containers
 * the machine reports.
 *
 * @return array{0: Workspace, 1: Machine, 2: Import}
 */
function dokployCopyImport(bool $managed = false, bool $copy = true): array
{
    if ($copy) {
        config()->set('imports.dokploy.copy', true);
    }
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);

    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'old-box']);
    $machine->forceFill([
        'uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => '0.1.1-pre.53',
        'facts' => ['docker_version' => '28.5.0', 'interfaces' => [['name' => 'docker0', 'addresses' => ['172.17.0.1/16']]]],
        'inventory' => ['services' => [
            // Swarm keeps a task that exited before the running one.
            ['key' => 'docker:pg0', 'name' => 'shop-db-k2j8x1.1.old999', 'manager' => 'docker', 'status' => 'exited', 'details' => []],
            ['key' => 'docker:pg1', 'name' => 'shop-db-k2j8x1.1.abc123', 'manager' => 'docker', 'status' => 'running', 'details' => $managed ? ['managed' => 'true'] : []],
            ['key' => 'docker:my1', 'name' => 'blog-db-q9w8e7.1.def456', 'manager' => 'docker', 'details' => []],
            // The moved copies, as ServerOS runs them.
            ['key' => 'docker:aaaaaaaaaaaa', 'name' => 'serveros-shop-db-1a2b3c4', 'manager' => 'docker', 'status' => 'running', 'details' => ['managed' => 'true']],
            ['key' => 'docker:bbbbbbbbbbbb', 'name' => 'serveros-blog-db-5d6e7f8', 'manager' => 'docker', 'status' => 'running', 'details' => ['managed' => 'true']],
        ]],
    ])->save();

    $snapshot = DokploySnapshot::make([[
        'project' => ['projectId' => 'prj', 'name' => 'Shop'],
        'environments' => [['environmentId' => 'env', 'name' => 'production']],
        'services' => [
            ['kind' => 'postgres', 'postgresId' => 'pg', 'environmentId' => 'env', 'name' => 'shop-db', 'appName' => 'shop-db-k2j8x1', 'databaseName' => 'shop', 'databaseUser' => 'shop', 'databasePassword' => 'pg-secret'],
            ['kind' => 'mysql', 'mysqlId' => 'my', 'environmentId' => 'env', 'name' => 'blog-db', 'appName' => 'blog-db-q9w8e7', 'databaseName' => 'blog', 'databaseUser' => 'blog', 'databasePassword' => 'my-secret', 'databaseRootPassword' => 'root-secret'],
            ['kind' => 'redis', 'redisId' => 'rd', 'environmentId' => 'env', 'name' => 'cache', 'appName' => 'cache-z1', 'databasePassword' => 'rd-secret'],
            ['kind' => 'mariadb', 'mariadbId' => 'gone', 'environmentId' => 'env', 'name' => 'old-db', 'appName' => 'old-db-x0', 'databaseName' => 'old', 'databaseRootPassword' => 'x'],
            ['kind' => 'application', 'applicationId' => 'web', 'environmentId' => 'env', 'name' => 'web', 'appName' => 'web-a1'],
        ],
    ]]);
    $import = Import::query()->forceCreate([
        'workspace_id' => $workspace->id, 'user_id' => $workspace->owner_id, 'machine_id' => $machine->id,
        'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://dokploy.example.com', 'status' => Import::READY, 'snapshot' => $snapshot,
    ]);
    $project = Project::query()->forceCreate(['workspace_id' => $workspace->id, 'uid' => Str::lower(Str::random(12)), 'name' => 'Shop']);
    foreach (['postgres:pg' => ['shop-db', 5433], 'mysql:my' => ['blog-db', 3306], 'redis:rd' => ['cache', 6379], 'mariadb:gone' => ['old-db', 3307], 'application:web' => ['web', 3000]] as $key => [$service, $port]) {
        $job = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => $service,
            'state' => 'succeeded', 'finished_at' => now(), 'command' => ['job' => ['type' => 'deploy', 'service' => $service, 'port' => $port]]]);
        ImportItem::query()->forceCreate(['import_id' => $import->id, 'key' => $key, 'project_id' => $project->id, 'service' => $service, 'state' => ImportItem::DONE, 'daemon_job_id' => $job->id]);
    }

    return [$workspace, $machine, $import];
}

/** @return list<array<string, mixed>> the jobs sent to the gateway, in order */
function dokployCopyJobsSent(): array
{
    return collect(Http::recorded())
        ->map(fn (array $pair) => $pair[0])
        ->filter(fn (GatewayRequest $request) => str_ends_with($request->url(), '/commands'))
        ->map(fn (GatewayRequest $request) => json_decode($request->body(), true)['command']['job'] ?? null)
        ->filter()->values()->all();
}

function finishCopyJob(string $id, string $state, array $result = [], array $log = []): DaemonJob
{
    $job = DaemonJob::query()->findOrFail($id);
    $job->forceFill(['state' => $state, 'finished_at' => now(), 'result' => $result, 'log' => $log])->save();
    app(DokployData::class)->jobFinished($job);

    return $job;
}

function copyJobOf(string $key): string
{
    return (string) ImportItem::query()->where('key', $key)->value('data_job_id');
}

test('Copy data is off unless switched on: its route, API endpoint, MCP tool and button aren’t there', function () {
    expect(config('imports.dokploy.copy'))->toBeFalse();
    [$workspace, , $import] = dokployCopyImport(copy: false);
    $owner = $workspace->owner;

    $this->actingAs($owner)->post($workspace->url()."/imports/{$import->id}/data")->assertNotFound();
    $this->actingAs($owner)->get($workspace->url()."/imports/{$import->id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('canCopyData', false));

    $key = mcpKey($workspace);
    expect(collect(mcpRequest($workspace, $key, 'tools/list')->json('result.tools'))->pluck('name'))->not->toContain('copy_import_data')->toContain('move_import')
        ->and(mcpCall($workspace, $key, 'copy_import_data', ['import' => $import->id, 'confirm' => 'old-box'])['text'])->toContain('That tool isn’t available here.');

    [, $api] = McpToken::issueKey($workspace, $owner, 'CI', Scopes::ALL, McpToken::API);
    $this->withHeader('Authorization', "Bearer {$api}")->postJson("/api/v1/imports/{$import->id}/data", ['confirm' => 'old-box'])->assertNotFound();
    $this->withHeader('Authorization', "Bearer {$api}")->postJson('/api/v1/tools/copy_import_data', ['import' => $import->id, 'confirm' => 'old-box'])->assertNotFound();
    expect(collect($this->withHeader('Authorization', "Bearer {$api}")->getJson('/api/v1/tools')->assertOk()->json('data'))->pluck('name'))->not->toContain('copy_import_data')->toContain('move_import')
        ->and(array_keys($this->getJson('/api/v1/openapi.json')->assertOk()->json('paths')))->not->toContain('/imports/{import}/data')
        ->and(dokployCopyJobsSent())->toBe([])
        ->and(ImportItem::query()->whereNotNull('data_state')->count())->toBe(0);

    // Switched on, the page offers it and agents see the tool.
    config()->set('imports.dokploy.copy', true);
    $this->actingAs($owner)->get($workspace->url()."/imports/{$import->id}")->assertInertia(fn (Assert $page) => $page->where('canCopyData', true));
    expect(collect(mcpRequest($workspace, $key, 'tools/list')->json('result.tools'))->pluck('name'))->toContain('copy_import_data');
});

test('copying adopts Dokploy’s database container, copies into the ServerOS one the machine reports, checks the rows and lets go after', function () {
    [$workspace, $machine, $import] = dokployCopyImport();
    $owner = $workspace->owner;

    $this->actingAs($owner)->post($workspace->url()."/imports/{$import->id}/data")->assertSessionHasNoErrors();

    // Dokploy's containers aren't ServerOS's yet: they're adopted first, which changes nothing about them.
    expect(collect(dokployCopyJobsSent())->map(fn ($j) => [$j['type'], $j['service']])->all())->toBe([['adopt', 'docker:pg1'], ['adopt', 'docker:my1']]);
    $moves = Imports::moves($import);
    expect($moves['postgres:pg']['data']['state'])->toBe('adopting')
        ->and($moves['redis:rd']['data'])->toMatchArray(['state' => 'skipped', 'note' => 'Redis starts empty: it’s a cache. Copy it yourself if it holds more.'])
        ->and($moves['mariadb:gone']['data'])->toMatchArray(['state' => 'failed', 'note' => 'Dokploy’s old-db isn’t running on old-box, so there’s nothing to copy from.']);

    // Once adopted, the copy runs in Dokploy's container, with both logins as settings, and the ServerOS container it must reach.
    finishCopyJob(copyJobOf('postgres:pg'), 'succeeded');
    $exec = collect(dokployCopyJobsSent())->last();
    expect($exec)->toMatchArray(['type' => 'service_exec', 'service' => 'docker:pg1', 'timeout_secs' => 3600])
        ->and($exec['env'])->toBe([
            'TARGET_HOST' => '172.17.0.1', 'TARGET_PORT' => '5433', 'TARGET_ID' => 'aaaaaaaaaaaa',
            'SOURCE_USER' => 'shop', 'SOURCE_PASSWORD' => 'pg-secret', 'SOURCE_DB' => 'shop',
            'TARGET_USER' => 'shop', 'TARGET_PASSWORD' => 'pg-secret', 'TARGET_DB' => 'shop',
        ])
        ->and($exec['command'])->toContain('pg_dump')->not->toContain('pg-secret')
        ->and(Imports::moves($import)['postgres:pg']['data']['state'])->toBe('copying');

    finishCopyJob(copyJobOf('postgres:pg'), 'succeeded', ['exit_code' => 0], ['$ sh', 'serveros-copy other analytics', 'serveros-copy other logs', 'serveros-copy rows 3']);
    $note = 'Rows match in 3 tables. Counts are from the dump: Dokploy keeps taking writes. Not copied: analytics, logs, also on Dokploy’s server. Move them yourself if apps use them.';
    expect(Imports::moves($import)['postgres:pg']['data'])->toMatchArray(['state' => 'copied', 'note' => $note])
        ->and(ActivityLine::sentence(Activity::query()->where('action', 'import.data')->sole()))->toContain("copied the data of shop-db from Dokploy ({$note})")
        // Dokploy's container is let go of again, once the machine says so.
        ->and(collect(dokployCopyJobsSent())->last())->toBe(['type' => 'unadopt', 'service' => 'docker:pg1'])
        ->and(ImportItem::query()->where('key', 'postgres:pg')->value('data_adopted'))->toBe('docker:pg1');
    $unadopt = DaemonJob::query()->where('kind', 'unadopt')->sole();
    $unadopt->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    app(DokployData::class)->jobFinished($unadopt);
    expect(ImportItem::query()->where('key', 'postgres:pg')->value('data_adopted'))->toBeNull();

    // A copy whose rows don't match fails, saying which, and lets go too.
    finishCopyJob(copyJobOf('mysql:my'), 'succeeded');
    finishCopyJob(copyJobOf('mysql:my'), 'succeeded', ['exit_code' => 3], ['serveros-copy other analytics', 'The row counts differ. In Dokploy’s dump:', 'posts 2', 'In ServerOS:', 'posts 1']);
    expect(Imports::moves($import)['mysql:my']['data'])->toMatchArray(['state' => 'failed', 'note' => "The row counts differ. In Dokploy’s dump:\nposts 2\nIn ServerOS:\nposts 1\nServerOS’s blog-db may now be empty or hold only part of the data. Copy the data again."])
        ->and(collect(dokployCopyJobsSent())->last())->toBe(['type' => 'unadopt', 'service' => 'docker:my1']);

    expect(ActivityLine::sentence(Activity::query()->where('action', 'import.copy')->sole()))->toContain("{$owner->name} started copying the databases’ data from https://dokploy.example.com");
});

test('a copy’s note says its counts are the dump’s, and how far MySQL’s and MongoDB’s dumps are one moment', function (string $key, string $rows, string $note) {
    [$workspace, $machine, $import] = dokployCopyImport();
    $job = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'service_exec',
        'service' => 'docker:x', 'state' => 'running', 'command' => ['timeout_secs' => 3660, 'job' => ['type' => 'service_exec', 'timeout_secs' => 3600]]]);
    ImportItem::query()->updateOrCreate(['import_id' => $import->id, 'key' => $key], ['service' => 'db', 'state' => ImportItem::DONE, 'data_state' => 'copying', 'data_job_id' => $job->id]);
    finishCopyJob($job->id, 'succeeded', ['exit_code' => 0], [$rows]);

    expect(ImportItem::query()->where('key', $key)->sole())->data_state->toBe('copied')->data_note->toBe($note);
})->with([
    'Postgres' => ['postgres:pg', 'serveros-copy rows 4', 'Rows match in 4 tables. Counts are from the dump: Dokploy keeps taking writes.'],
    'MySQL' => ['mysql:my', 'serveros-copy rows 4', 'Rows match in 4 tables. Counts are from the dump: Dokploy keeps taking writes. Only InnoDB tables are dumped at a single moment.'],
    'MariaDB' => ['mariadb:gone', 'serveros-copy rows 1', 'Rows match in 1 table. Counts are from the dump: Dokploy keeps taking writes. Only InnoDB tables are dumped at a single moment.'],
    'MongoDB' => ['mongo:mg', 'serveros-copy rows 2', 'Documents match in 2 collections. Counts are from the dump: Dokploy keeps taking writes. Each collection is dumped at its own moment.'],
]);

test('a container ServerOS already managed copies straight away, isn’t let go of after, and copying again replaces the data', function () {
    [$workspace, , $import] = dokployCopyImport(managed: true);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/data");
    expect(collect(dokployCopyJobsSent())->map(fn ($j) => [$j['type'], $j['service']])->all())->toBe([['service_exec', 'docker:pg1'], ['adopt', 'docker:my1']]);
    finishCopyJob(copyJobOf('postgres:pg'), 'succeeded', ['exit_code' => 0], ['serveros-copy rows 1']);
    expect(Imports::moves($import)['postgres:pg']['data']['note'])->toBe('Rows match in 1 table. Counts are from the dump: Dokploy keeps taking writes.')
        ->and(collect(dokployCopyJobsSent())->pluck('type')->all())->not->toContain('unadopt');

    // While one copy runs, another isn't started for it.
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/data");
    expect(collect(dokployCopyJobsSent())->map(fn ($j) => [$j['type'], $j['service']])->all())->toBe([['service_exec', 'docker:pg1']]);
});

test('nothing is copied into a ServerOS copy the machine doesn’t report running, and the port is its latest deploy’s', function () {
    [$workspace, $machine, $import] = dokployCopyImport(managed: true);
    $inventory = $machine->inventory;
    // Stopped, then gone.
    $inventory['services'][3]['status'] = 'exited';
    unset($inventory['services'][4]);
    $machine->forceFill(['inventory' => $inventory])->save();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/data");
    finishCopyJob(copyJobOf('mysql:my'), 'succeeded');
    expect(Imports::moves($import)['postgres:pg']['data'])->toMatchArray(['state' => 'failed', 'note' => 'ServerOS’s shop-db isn’t running on old-box. Start it, then copy the data again.'])
        ->and(Imports::moves($import)['mysql:my']['data'])->toMatchArray(['state' => 'failed', 'note' => 'ServerOS’s blog-db isn’t running on old-box. Start it, then copy the data again.'])
        ->and(collect(dokployCopyJobsSent())->pluck('type')->all())->not->toContain('service_exec');

    // Running again, on the port it was deployed with since.
    $inventory['services'][3]['status'] = 'running';
    $machine->forceFill(['inventory' => $inventory])->save();
    DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'shop-db',
        'state' => 'succeeded', 'finished_at' => now(), 'created_at' => now()->addMinute(), 'command' => ['job' => ['type' => 'deploy', 'service' => 'shop-db', 'port' => 5544]]]);
    app(DokployData::class)->start($import->fresh(), $workspace->owner);
    expect(collect(dokployCopyJobsSent())->where('type', 'service_exec')->last()['env'])->toMatchArray(['TARGET_PORT' => '5544', 'TARGET_ID' => 'aaaaaaaaaaaa']);
});

test('a database whose apps serve from ServerOS with a domain isn’t copied over', function () {
    [$workspace, $machine, $import] = dokployCopyImport(managed: true);
    DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'web',
        'state' => 'succeeded', 'finished_at' => now(), 'created_at' => now()->addMinute(), 'command' => ['job' => ['type' => 'deploy', 'service' => 'web', 'port' => 3000, 'domains' => ['shop.example.com']]]]);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/data")
        ->assertSessionHasErrors(['import' => 'No copy started. Each database’s row says why.']);
    expect(Imports::moves($import)['postgres:pg']['data'])->toMatchArray(['state' => 'skipped', 'note' => 'Not copied: web serve from ServerOS with a domain, so ServerOS’s copy may hold newer data than Dokploy’s. Copying would replace it.'])
        ->and(dokployCopyJobsSent())->toBe([]);
});

test('a database an app of another project uses isn’t copied over once that app serves from ServerOS with a domain', function () {
    [$workspace, $machine, $import] = dokployCopyImport(managed: true);
    // Moving pointed "storefront" at shop-db, since its env names it; "docs" names no database.
    $store = DokploySnapshot::make([[
        'project' => ['projectId' => 'prj2', 'name' => 'Store'],
        'environments' => [['environmentId' => 'env2', 'name' => 'production', 'env' => 'DB=postgres://shop:pg-secret@shop-db-k2j8x1:5432/shop']],
        'services' => [
            ['kind' => 'application', 'applicationId' => 'store', 'environmentId' => 'env2', 'name' => 'storefront', 'appName' => 'store-b2', 'env' => 'DATABASE_URL=${{environment.DB}}'],
            ['kind' => 'application', 'applicationId' => 'docs', 'environmentId' => 'env2', 'name' => 'docs', 'appName' => 'docs-c3', 'env' => 'SITE=docs'],
        ],
    ]]);
    $snapshot = $import->snapshot;
    $snapshot['projects'][] = $store['projects'][0];
    $import->forceFill(['snapshot' => $snapshot])->save();
    $other = Project::query()->forceCreate(['workspace_id' => $workspace->id, 'uid' => Str::lower(Str::random(12)), 'name' => 'Store']);
    foreach (['application:store' => 'storefront', 'application:docs' => 'docs'] as $key => $service) {
        ImportItem::query()->forceCreate(['import_id' => $import->id, 'key' => $key, 'project_id' => $other->id, 'service' => $service, 'state' => ImportItem::DONE]);
        // Both serve from ServerOS with a domain now.
        DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => $service,
            'state' => 'succeeded', 'finished_at' => now(), 'created_at' => now()->addMinute(), 'command' => ['job' => ['type' => 'deploy', 'service' => $service, 'port' => 3000, 'domains' => ["{$service}.example.com"]]]]);
    }

    app(DokployData::class)->start($import->fresh(), $workspace->owner);

    expect(Imports::moves($import)['postgres:pg']['data'])->toMatchArray(['state' => 'skipped', 'note' => 'Not copied: storefront serve from ServerOS with a domain, so ServerOS’s copy may hold newer data than Dokploy’s. Copying would replace it.'])
        // MySQL's isn't named by either app, so it copies.
        ->and(collect(dokployCopyJobsSent())->pluck('service')->all())->toBe(['docker:my1']);
});

test('an older daemon is told to update before copying, and a copy already claimed isn’t started twice', function () {
    [$workspace, $machine, $import] = dokployCopyImport();
    $machine->forceFill(['daemon_version' => '0.1.1-pre.30'])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/data")
        ->assertSessionHasErrors(['import' => 'old-box’s daemon is too old to copy data. It updates itself, or run “sudo serverosd update” on the machine.']);
    expect(dokployCopyJobsSent())->toBe([]);

    $machine->forceFill(['daemon_version' => '0.1.1-pre.53'])->save();
    // Another request claimed Postgres a moment ago.
    ImportItem::query()->where('key', 'postgres:pg')->update(['data_state' => 'copying']);
    app(DokployData::class)->start($import->fresh(), $workspace->owner);
    expect(collect(dokployCopyJobsSent())->pluck('service')->all())->toBe(['docker:my1']);
});

test('an adopt the machine and settle() both report starts one copy', function () {
    [$workspace, , $import] = dokployCopyImport();
    app(DokployData::class)->start($import, $workspace->owner);
    $adopt = DaemonJob::query()->findOrFail(copyJobOf('postgres:pg'));
    $adopt->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();

    // The other one's word comes in after this one has read the item, still adopting, and before it moves it on.
    $data = app(DokployData::class);
    $raced = false;
    ImportItem::retrieved(function (ImportItem $item) use (&$raced, $adopt, $data) {
        if (! $raced && $item->data_job_id === $adopt->id) {
            $raced = true;
            $data->jobFinished($adopt);
        }
    });
    $data->jobFinished($adopt);

    expect(collect(dokployCopyJobsSent())->where('type', 'service_exec')->where('service', 'docker:pg1')->count())->toBe(1);
});

test('a request that ends right after a copy’s job is sent leaves the item tracking it, so the machine’s word and imports:tidy settle it and let go after', function () {
    [$workspace, , $import] = dokployCopyImport();
    // The gateway takes Postgres's adopt, then its copy, and each time the request ends before anything after it runs.
    $sent = [];
    $dies = ['adopt', 'service_exec'];
    Http::fake(['127.0.0.1:8090/*' => function (GatewayRequest $request) use (&$sent, &$dies) {
        $body = json_decode($request->body(), true);
        $job = $body['command']['job'] ?? null;
        if (str_ends_with($request->url(), '/commands') && is_array($job)) {
            $sent[] = [$job['type'], $job['service'], $body['id']];
            if ($job['service'] === 'docker:pg1' && in_array($job['type'], $dies, true)) {
                $dies = array_values(array_diff($dies, [$job['type']]));
                throw new Exception('The request ended.');
            }
        }

        return Http::response(['queued' => true], 202);
    }]);

    expect(fn () => app(DokployData::class)->start($import, $workspace->owner))->toThrow(Exception::class, 'The request ended.');
    [$type, $service, $adopt] = $sent[0];
    expect([$type, $service])->toBe(['adopt', 'docker:pg1'])
        ->and(ImportItem::query()->where('key', 'postgres:pg')->sole())->data_state->toBe('adopting')->data_job_id->toBe($adopt);

    // The machine's word on the adopt finds the item and starts the copy, whose request ends the same way.
    expect(fn () => finishCopyJob($adopt, 'succeeded'))->toThrow(Exception::class, 'The request ended.');
    [$type, , $copy] = $sent[1];
    expect($type)->toBe('service_exec')
        ->and(ImportItem::query()->where('key', 'postgres:pg')->sole())->data_state->toBe('copying')->data_job_id->toBe($copy)->data_adopted->toBe('docker:pg1');

    // The copy finished without word reaching the panel: imports:tidy settles it and lets go of Dokploy's container.
    DaemonJob::query()->findOrFail($copy)->forceFill(['state' => 'succeeded', 'finished_at' => now(), 'result' => ['exit_code' => 0], 'log' => ['serveros-copy rows 2']])->save();
    ImportItem::query()->where('key', 'postgres:pg')->update(['updated_at' => now()->subMinutes(20)]);
    $this->artisan('imports:tidy')->assertSuccessful();
    expect(Imports::moves($import)['postgres:pg']['data']['state'])->toBe('copied')
        ->and(collect($sent)->last())->toMatchArray([0 => 'unadopt', 1 => 'docker:pg1']);
});

test('a copy’s job goes to the machine only once the item links it, and one the gateway turns away fails the copy', function () {
    [$workspace, , $import] = dokployCopyImport(managed: true);
    // Saving Postgres's link fails once: nothing reaches the machine, so nothing runs untracked.
    $failed = false;
    DB::listen(function ($query) use (&$failed) {
        if (! $failed && str_starts_with($query->sql, 'update "import_items" set "data_state"') && $query->bindings[0] === 'copying' && is_string($query->bindings[1] ?? null)) {
            $failed = true;
            throw new RuntimeException('The database went away.');
        }
    });
    app(DokployData::class)->start($import, $workspace->owner);
    expect($failed)->toBeTrue()
        ->and(Imports::moves($import)['postgres:pg']['data'])->toMatchArray(['state' => 'failed', 'note' => 'The database went away.'])
        ->and(ImportItem::query()->where('key', 'postgres:pg')->value('data_job_id'))->toBeNull()
        ->and(DaemonJob::query()->where('kind', 'service_exec')->exists())->toBeFalse()
        ->and(collect(dokployCopyJobsSent())->pluck('service')->all())->toBe(['docker:my1']);

    // The job can't be sent: it never ran, so the copy fails saying why, and nothing is said to be partial.
    config()->set('daemon.gateway_secret', '');
    app(DokployData::class)->start($import->fresh(), $workspace->owner);
    expect(Imports::moves($import)['postgres:pg']['data'])->toMatchArray(['state' => 'failed', 'note' => 'Daemon commands are not configured on this panel.']);
});

test('a copy whose adopt finishes once an app that uses the database serves from ServerOS with a domain isn’t run, and Dokploy’s container is let go of', function () {
    [$workspace, $machine, $import] = dokployCopyImport();
    app(DokployData::class)->start($import, $workspace->owner);
    $adopt = copyJobOf('postgres:pg');
    // Before the adopt finishes, web was deployed with a domain.
    DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'web',
        'state' => 'succeeded', 'finished_at' => now(), 'created_at' => now()->addMinute(), 'command' => ['job' => ['type' => 'deploy', 'service' => 'web', 'port' => 3000, 'domains' => ['shop.example.com']]]]);

    finishCopyJob($adopt, 'succeeded');

    expect(Imports::moves($import)['postgres:pg']['data'])->toMatchArray(['state' => 'skipped', 'note' => 'Not copied: web serve from ServerOS with a domain, so ServerOS’s copy may hold newer data than Dokploy’s. Copying would replace it.'])
        ->and(collect(dokployCopyJobsSent())->pluck('type')->all())->not->toContain('service_exec')
        ->and(collect(dokployCopyJobsSent())->last())->toBe(['type' => 'unadopt', 'service' => 'docker:pg1']);
});

test('an app isn’t deployed with a domain while a database it may use is copying from Dokploy', function () {
    [$workspace, $machine, $import] = dokployCopyImport();
    $queue = app(DaemonJobQueue::class);
    $deploy = fn (string $service, array $domains = []) => $queue->queue($machine, $workspace->owner, 'deploy', ['type' => 'deploy', 'service' => $service, 'port' => 3000, 'domains' => $domains], $service);
    app(DokployData::class)->start($import, $workspace->owner);
    $refusal = 'web may use shop-db, whose data is copying from Dokploy now. The copy would replace what a domain writes to it. Add the domain once the copy has finished.';

    // Adopting, then copying: refused, and it never reaches the machine.
    expect(fn () => $deploy('web', ['shop.example.com']))->toThrow(RuntimeException::class, $refusal);
    finishCopyJob(copyJobOf('postgres:pg'), 'succeeded');
    expect(fn () => $deploy('web', ['shop.example.com']))->toThrow(RuntimeException::class, $refusal)
        ->and(DaemonJob::query()->where('kind', 'deploy')->where('service', 'web')->where('state', 'refused')->count())->toBe(2)
        ->and(collect(dokployCopyJobsSent())->where('type', 'deploy')->all())->toBe([]);

    // Without a domain, or for a service of another machine, it deploys.
    expect($deploy('web')->state)->toBe('queued')
        ->and($queue->queue(Machine::factory()->for($workspace)->create(['uid' => (string) Str::uuid(), 'last_seen_at' => now()]), $workspace->owner, 'deploy', ['type' => 'deploy', 'service' => 'web', 'port' => 3000, 'domains' => ['shop.example.com']], 'web')->state)->toBe('queued');

    // Once the copy has finished, so does it with a domain.
    finishCopyJob(copyJobOf('postgres:pg'), 'succeeded', ['exit_code' => 0], ['serveros-copy rows 1']);
    finishCopyJob(copyJobOf('mysql:my'), 'failed');
    expect($deploy('web', ['shop.example.com'])->state)->toBe('queued');
});

test('a copy whose job ended without word, or whose machine went quiet for longer than it may run, can be started again, but not one that may still run', function () {
    [$workspace, $machine, $import] = dokployCopyImport(managed: true);
    $job = fn (string $state, $at) => DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'service_exec',
        'service' => 'docker:pg1', 'state' => $state, 'created_at' => $at, 'updated_at' => $at, 'command' => ['timeout_secs' => 3660, 'job' => ['type' => 'service_exec']]]);
    $copying = fn (DaemonJob $j) => ImportItem::query()->where('key', 'postgres:pg')->update(['data_state' => 'copying', 'data_job_id' => $j->id]);
    $sent = fn () => collect(dokployCopyJobsSent())->where('type', 'service_exec')->pluck('service')->all();
    $data = app(DokployData::class);

    // Still running on the machine: left alone, even when it's been quiet a while (a big dump says nothing).
    $copying($job('running', now()->subMinutes(30)));
    $data->start($import->fresh(), $workspace->owner);
    expect($sent())->toBe([]);

    // The panel stopped waiting a moment ago: the copy may still be running there.
    $copying($job('cancelled', now()));
    $data->start($import->fresh(), $workspace->owner);
    expect($sent())->toBe([]);

    // Its job finished, but the item never heard: it's copied again.
    $copying($job('failed', now()));
    $data->start($import->fresh(), $workspace->owner);
    expect($sent())->toBe(['docker:pg1']);

    // Said to run, but nothing heard for longer than the job may take: the machine died or its daemon restarted.
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    $copying($job('running', now()->subSeconds(3660 + 121)));
    $data->start($import->fresh(), $workspace->owner);
    expect($sent())->toBe(['docker:pg1']);
});

test('of two requests that read the same stuck copy, only the first reclaims it', function () {
    [$workspace, , $import] = dokployCopyImport(managed: true);
    // Claimed by a request that never queued its job.
    ImportItem::query()->whereIn('key', ['postgres:pg', 'mysql:my'])->update(['data_state' => 'copying', 'data_job_id' => null, 'updated_at' => now()->subMinutes(10)]);
    $item = ImportItem::query()->where('key', 'postgres:pg')->sole();

    // Another request reclaims it after this one has read it, stuck, and before this one claims it.
    $raced = false;
    ImportItem::retrieved(function (ImportItem $read) use (&$raced, $item) {
        if (! $raced && $read->id === $item->id) {
            $raced = true;
            ImportItem::query()->whereKey($item->id)->update(['data_state' => 'copying', 'data_job_id' => null, 'updated_at' => now()]);
        }
    });
    app(DokployData::class)->start($import->fresh(), $workspace->owner);

    // The other request's claim stands, for its own job: this one queued none for it. MySQL's, which no one
    // else claimed, it reclaims.
    expect(collect(dokployCopyJobsSent())->pluck('service')->all())->toBe(['docker:my1'])
        ->and(ImportItem::query()->whereKey($item->id)->sole())->data_state->toBe('copying')->data_job_id->toBeNull();
});

test('Copy data says so when nothing started, and the MCP tool is marked destructive', function () {
    [$workspace, , $import] = dokployCopyImport();
    ImportItem::query()->whereIn('key', ['postgres:pg', 'mysql:my', 'mariadb:gone'])->update(['state' => ImportItem::FAILED]);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/data")
        ->assertSessionHasErrors(['import' => 'No copy started. Each database’s row says why.']);
    expect(Imports::moves($import)['redis:rd']['data']['state'])->toBe('skipped')
        ->and(Activity::query()->where('action', 'import.copy')->count())->toBe(0)
        ->and(app(CopyImportData::class)->definition()['annotations']['destructiveHint'] ?? null)->toBeTrue();
});

test('copying needs an admin and something moved', function () {
    [$workspace, , $import] = dokployCopyImport();
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);

    $this->actingAs($member)->post($workspace->url()."/imports/{$import->id}/data")->assertForbidden();
    ImportItem::query()->update(['state' => ImportItem::FAILED]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/data")->assertSessionHasErrors('import');
    expect(dokployCopyJobsSent())->toBe([]);
});

test('copying takes what managing machines does, as well as settings', function () {
    [$workspace, , $import] = dokployCopyImport();
    $workspace->forceFill(['plan' => Plan::Business, 'trial_ends_at' => null])->save();
    $role = WorkspaceCustomRole::query()->forceCreate(['workspace_id' => $workspace->id, 'name' => 'Settings only', 'permissions' => [WorkspacePermission::ManageSettings->value]]);
    $sam = User::factory()->create();
    $workspace->members()->attach($sam, ['role' => 'member', 'custom_role_id' => $role->id]);
    expect($workspace->fresh()->allows($sam, WorkspacePermission::ManageSettings))->toBeTrue();

    $this->actingAs($sam)->post($workspace->url()."/imports/{$import->id}/data")->assertForbidden();
    expect(dokployCopyJobsSent())->toBe([]);
});

test('nothing is copied on a machine moved to another workspace, or one that’s offline', function () {
    [$workspace, $machine, $import] = dokployCopyImport();
    $machine->forceFill(['workspace_id' => Workspace::factory()->create()->id])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/data")
        ->assertSessionHasErrors(['import' => 'old-box isn’t in this workspace any more. Choose another machine to move it to.']);

    $machine->forceFill(['workspace_id' => $workspace->id, 'last_seen_at' => now()->subHour()])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/data")->assertSessionHasErrors('import');
    expect(dokployCopyJobsSent())->toBe([])
        ->and(ImportItem::query()->whereNotNull('data_state')->count())->toBe(0);
});

test('a copy doesn’t start once its adopt is over on a machine moved to another workspace, and what it adopted is let go of', function () {
    [$workspace, $machine, $import] = dokployCopyImport();
    app(DokployData::class)->start($import, $workspace->owner);
    $pg = DaemonJob::query()->findOrFail(copyJobOf('postgres:pg'));
    $my = DaemonJob::query()->findOrFail(copyJobOf('mysql:my'));
    $machine->forceFill(['workspace_id' => Workspace::factory()->create()->id])->save();
    $moved = 'old-box isn’t in this workspace any more. Choose another machine to move it to.';

    // The machine's word on Postgres's adopt.
    finishCopyJob($pg->id, 'succeeded');
    // MySQL's adopt finished without word reaching it, and imports:tidy settles it.
    $my->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    ImportItem::query()->where('key', 'mysql:my')->update(['updated_at' => now()->subMinutes(20)]);
    $this->artisan('imports:tidy')->assertSuccessful();

    $moves = Imports::moves($import);
    expect($moves['postgres:pg']['data'])->toMatchArray(['state' => 'failed', 'note' => $moved])
        ->and($moves['mysql:my']['data'])->toMatchArray(['state' => 'failed', 'note' => $moved])
        ->and(collect(dokployCopyJobsSent())->pluck('type')->all())->not->toContain('service_exec')
        // Letting go only undoes ServerOS's own adopt.
        ->and(collect(dokployCopyJobsSent())->where('type', 'unadopt')->pluck('service')->all())->toBe(['docker:pg1', 'docker:my1']);
});

test('an agent copies data only with a key that may run commands', function () {
    [$workspace, , $import] = dokployCopyImport();

    $writeOnly = mcpCall($workspace, mcpKey($workspace, scopes: [Scopes::READ, Scopes::WRITE]), 'copy_import_data', ['import' => $import->id]);
    expect($writeOnly['error'])->toBeTrue()
        ->and($writeOnly['text'])->toContain('can’t run commands')
        ->and(dokployCopyJobsSent())->toBe([]);

    $commands = mcpCall($workspace, mcpKey($workspace, scopes: [Scopes::READ, Scopes::WRITE, Scopes::COMMANDS]), 'copy_import_data', ['import' => $import->id, 'confirm' => 'old-box']);
    expect($commands['error'])->toBeFalse()
        ->and(collect(dokployCopyJobsSent())->pluck('type')->all())->toBe(['adopt', 'adopt']);
});

test('an agent copies data only once it passes the machine’s name to confirm', function () {
    [$workspace, , $import] = dokployCopyImport();
    $key = mcpKey($workspace, scopes: [Scopes::READ, Scopes::WRITE, Scopes::COMMANDS]);

    $none = mcpCall($workspace, $key, 'copy_import_data', ['import' => $import->id]);
    expect($none['error'])->toBeTrue()
        ->and($none['text'])->toContain('Check with the person first, then call again with confirm set to the machine’s name exactly: “old-box”.');
    $wrong = mcpCall($workspace, $key, 'copy_import_data', ['import' => $import->id, 'confirm' => 'new-box']);
    expect($wrong['error'])->toBeTrue()
        ->and($wrong['text'])->toContain('confirm doesn’t match')
        ->and(dokployCopyJobsSent())->toBe([])
        ->and(ImportItem::query()->whereNotNull('data_state')->count())->toBe(0)
        ->and(app(CopyImportData::class)->inputSchema()['required'])->toBe(['import', 'confirm']);

    expect(mcpCall($workspace, $key, 'copy_import_data', ['import' => $import->id, 'confirm' => ' old-box '])['error'])->toBeFalse()
        ->and(collect(dokployCopyJobsSent())->pluck('type')->all())->toBe(['adopt', 'adopt']);
});

test('a copy stuck adopting or copying is settled from its job, or failed once its machine went quiet, and what it adopted is let go of', function () {
    [$workspace, $machine, $import] = dokployCopyImport();
    $job = fn (string $state, array $result = [], array $log = [], $at = null) => DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id,
        'kind' => 'service_exec', 'service' => 'docker:pg1', 'state' => $state, 'result' => $result, 'log' => $log, 'created_at' => $at ?? now(), 'updated_at' => $at ?? now(), 'command' => ['timeout_secs' => 3660, 'job' => ['type' => 'service_exec']]]);
    // Postgres's copy finished without word reaching it; MySQL's adopt never went out; MariaDB's copy is still running;
    // Redis's (as if it had one) is said to run on a machine that's said nothing for longer than it may take.
    ImportItem::query()->where('key', 'postgres:pg')->update(['data_state' => 'copying', 'data_adopted' => 'docker:pg1', 'data_job_id' => $job('succeeded', ['exit_code' => 0], ['serveros-copy rows 2'])->id]);
    ImportItem::query()->where('key', 'mysql:my')->update(['data_state' => 'adopting', 'data_job_id' => null]);
    ImportItem::query()->where('key', 'mariadb:gone')->update(['data_state' => 'copying', 'data_job_id' => $job('running')->id]);
    ImportItem::query()->where('key', 'redis:rd')->update(['data_state' => 'copying', 'data_job_id' => $job('running', at: now()->subSeconds(3660 + 121))->id]);
    ImportItem::query()->update(['updated_at' => now()->subMinutes(20)]);

    $this->artisan('imports:tidy')->assertSuccessful();

    $moves = Imports::moves($import);
    expect($moves['postgres:pg']['data'])->toMatchArray(['state' => 'copied', 'note' => 'Rows match in 2 tables. Counts are from the dump: Dokploy keeps taking writes.'])
        ->and($moves['mysql:my']['data'])->toMatchArray(['state' => 'failed', 'note' => 'The copy didn’t start. Copy the data again.'])
        ->and($moves['mariadb:gone']['data']['state'])->toBe('copying')
        ->and($moves['redis:rd']['data'])->toMatchArray(['state' => 'failed', 'note' => "old-box stopped reporting on the copy.\nServerOS’s cache may now be empty or hold only part of the data. Copy the data again."])
        ->and(dokployCopyJobsSent())->toBe([['type' => 'unadopt', 'service' => 'docker:pg1']]);
});

test('a container the panel couldn’t let go of is let go of by imports:tidy', function () {
    [$workspace, , $import] = dokployCopyImport();
    ImportItem::query()->where('key', 'postgres:pg')->update(['data_state' => 'copied', 'data_adopted' => 'docker:pg1']);

    $this->artisan('imports:tidy')->assertSuccessful();

    expect(dokployCopyJobsSent())->toBe([['type' => 'unadopt', 'service' => 'docker:pg1']])
        ->and(ImportItem::query()->where('key', 'postgres:pg')->value('data_adopted'))->toBe('docker:pg1');
});

test('an unadopt that fails on the machine is asked again by imports:tidy, and only one that worked lets go', function () {
    [$workspace, $machine, $import] = dokployCopyImport(managed: true);
    $data = app(DokployData::class);
    ImportItem::query()->where('key', 'postgres:pg')->update(['data_state' => 'copied', 'data_adopted' => 'docker:pg1']);
    $unadopts = fn () => collect(dokployCopyJobsSent())->where('type', 'unadopt')->count();

    $this->artisan('imports:tidy')->assertSuccessful();
    $first = DaemonJob::query()->where('kind', 'unadopt')->sole();
    // On its way: not asked twice.
    $this->artisan('imports:tidy')->assertSuccessful();
    expect($unadopts())->toBe(1);

    // It failed on the machine: the container is still adopted.
    $first->forceFill(['state' => 'failed', 'finished_at' => now(), 'error' => ['message' => 'state store locked']])->save();
    $data->jobFinished($first);
    expect(ImportItem::query()->where('key', 'postgres:pg')->value('data_adopted'))->toBe('docker:pg1');

    // Asked again, though not straight away.
    $this->artisan('imports:tidy')->assertSuccessful();
    expect($unadopts())->toBe(1);
    $this->travel(31)->minutes();
    $this->artisan('imports:tidy')->assertSuccessful();
    expect($unadopts())->toBe(2);

    // An unadopt of another container on the same machine, or of this one on another machine, lets nothing go.
    $second = DaemonJob::query()->where('kind', 'unadopt')->whereKeyNot($first->id)->sole();
    $other = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => Machine::factory()->create()->id, 'kind' => 'unadopt', 'service' => 'docker:pg1', 'state' => 'succeeded']);
    $data->jobFinished($other);
    expect(ImportItem::query()->where('key', 'postgres:pg')->value('data_adopted'))->toBe('docker:pg1');

    $second->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    $data->jobFinished($second);
    expect(ImportItem::query()->where('key', 'postgres:pg')->value('data_adopted'))->toBeNull();
    $this->artisan('imports:tidy')->assertSuccessful();
    expect($unadopts())->toBe(2);
});

test('an import isn’t discarded while a copy is under way or ServerOS still holds a Dokploy container it adopted', function (string $state, ?string $adopted) {
    [$workspace, $machine, $import] = dokployCopyImport();
    $url = $workspace->url()."/imports/{$import->id}";
    ImportItem::query()->where('key', 'postgres:pg')->update(['data_state' => $state, 'data_adopted' => $adopted]);

    $this->actingAs($workspace->owner)->delete($url)
        ->assertSessionHasErrors(['import' => 'Wait until its data has copied and ServerOS has let go of Dokploy’s database containers, then discard it.']);
    expect(Import::query()->whereKey($import->id)->exists())->toBeTrue()
        ->and(ImportItem::query()->where('key', 'postgres:pg')->value('data_adopted'))->toBe($adopted);

    // Once the copy is over and the machine said it let go, it goes.
    ImportItem::query()->where('key', 'postgres:pg')->update(['data_state' => 'copied', 'data_adopted' => null]);
    $this->actingAs($workspace->owner)->delete($url)->assertRedirect($workspace->url().'/services');
    expect(Import::query()->whereKey($import->id)->exists())->toBeFalse();
})->with([
    'adopting' => ['adopting', null],
    'copying' => ['copying', 'docker:pg1'],
    'copied, not let go of yet' => ['copied', 'docker:pg1'],
]);

test('an import whose machine is gone is discarded, with nothing left to let go of', function () {
    [$workspace, $machine, $import] = dokployCopyImport();
    ImportItem::query()->where('key', 'postgres:pg')->update(['data_state' => 'copied', 'data_adopted' => 'docker:pg1']);
    $machine->delete();

    $this->actingAs($workspace->owner)->delete($workspace->url()."/imports/{$import->id}")->assertRedirect($workspace->url().'/services');
    expect(Import::query()->whereKey($import->id)->exists())->toBeFalse();
});

test('the machine’s word on an unadopt lets go of the container and has the machine scanned again', function () {
    [$workspace, $machine, $import] = dokployCopyImport();
    ImportItem::query()->where('key', 'postgres:pg')->update(['data_state' => 'copied', 'data_adopted' => 'docker:pg1']);
    $this->artisan('imports:tidy')->assertSuccessful();
    $unadopt = DaemonJob::query()->where('kind', 'unadopt')->sole();

    $this->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', [
        'envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => ['job_id' => $unadopt->id, 'state' => 'succeeded', 'log' => []]]],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();

    // Scanned again, so the inventory stops saying it's managed, and the next copy adopts it again.
    expect(ImportItem::query()->where('key', 'postgres:pg')->value('data_adopted'))->toBeNull()
        ->and(collect(dokployCopyJobsSent())->pluck('type')->all())->toBe(['unadopt', 'discover']);
});

test('how a copy stopped is said plainly', function (int $code, string $note) {
    [$workspace, , $import] = dokployCopyImport(managed: true);
    app(DokployData::class)->start($import, $workspace->owner);
    finishCopyJob(copyJobOf('postgres:pg'), 'succeeded', ['exit_code' => $code], ['something went wrong']);

    expect(Imports::moves($import)['postgres:pg']['data'])->toMatchArray(['state' => 'failed', 'note' => $note]);
})->with([
    'not ServerOS’s container' => [4, 'Nothing changed: the database on shop-db’s port isn’t ServerOS’s shop-db, so ServerOS didn’t empty it. Check shop-db is running, then copy the data again.'],
    'an earlier copy still running' => [5, 'An earlier copy from Dokploy’s database is still running. Wait for it to finish, then copy the data again.'],
    'no timeout command' => [6, 'Nothing changed: Dokploy’s container has no timeout command that works, and without one nothing would stop the copy at its time limit.'],
    'out of time' => [124, "The copy took longer than 60 minutes and stopped itself.\nServerOS’s shop-db may now be empty or hold only part of the data. Copy the data again."],
    'stopped part way' => [1, "The copy stopped (exit code 1).\nServerOS’s shop-db may now be empty or hold only part of the data. Copy the data again."],
]);

test('a copy is copied only on an exit code of 0', function (array $result, string $note) {
    [$workspace, , $import] = dokployCopyImport(managed: true);
    app(DokployData::class)->start($import, $workspace->owner);
    finishCopyJob(copyJobOf('postgres:pg'), 'succeeded', $result, ['serveros-copy rows 3']);

    expect(Imports::moves($import)['postgres:pg']['data'])->toMatchArray(['state' => 'failed', 'note' => $note]);
})->with([
    'none' => [[], "The copy stopped without an exit code.\nServerOS’s shop-db may now be empty or hold only part of the data. Copy the data again."],
    'null' => [['exit_code' => null], "The copy stopped without an exit code.\nServerOS’s shop-db may now be empty or hold only part of the data. Copy the data again."],
    'a string' => [['exit_code' => '0'], "The copy stopped without an exit code.\nServerOS’s shop-db may now be empty or hold only part of the data. Copy the data again."],
]);

test('a failed copy’s note keeps the errors, not the rows a client quotes', function () {
    [$workspace, , $import] = dokployCopyImport(managed: true);
    app(DokployData::class)->start($import, $workspace->owner);
    // Clients stopping on a row they won't take, as psql 17 and the others print it.
    finishCopyJob(copyJobOf('postgres:pg'), 'succeeded', ['exit_code' => 1], [
        'serveros-copy other analytics',
        'psql:<stdin>:4182: ERROR:  missing data for column "card"',
        "CONTEXT:  COPY users, line 3: \"3\tjane@example.com\t4111111111111111\"",
        'psql:<stdin>:4186: ERROR:  value too long for type character varying(5)',
        'CONTEXT:  COPY users, line 1, column email: "jane@example.com"',
        'psql:<stdin>:4188: ERROR:  invalid input syntax for type integer: "jane@example.com"',
        'psql:<stdin>:4190: ERROR:  duplicate key value violates unique constraint "users_email_key"',
        'DETAIL:  Key (email)=(jane@example.com) already exists.',
        'LINE 1: insert into users values (3, \'jane@example.com\', \'secret\');',
        "3\tjane@example.com\tsecret",
        'ERROR 1062 (23000) at line 52: Duplicate entry \'jane@example.com\' for key \'users.email\'',
        '2026-12-03T05:00:00.000+0000	Failed: shop.users: error restoring from archive: E11000 duplicate key error collection: shop.users index: email_1 dup key: { email: "jane@example.com" }',
        'The copy stopped: the load ended with exit code 3.',
    ]);

    $note = Imports::moves($import)['postgres:pg']['data']['note'];
    // The last six such lines.
    expect($note)->toBe(implode("\n", [
        'psql:<stdin>:4186: ERROR:  value too long for type character varying(5)',
        'psql:<stdin>:4188: ERROR:  invalid input syntax for type integer: "…"',
        'psql:<stdin>:4190: ERROR:  duplicate key value violates unique constraint "users_email_key"',
        'ERROR 1062 (23000) at line 52: Duplicate entry \'…\' for key \'…\'',
        '2026-12-03T05:00:00.000+0000	Failed: shop.users: error restoring from archive: E11000 duplicate key error collection: shop.users index: email_1 dup key: { … }',
        'The copy stopped: the load ended with exit code 3.',
        'ServerOS’s shop-db may now be empty or hold only part of the data. Copy the data again.',
    ]))->not->toContain('jane@example.com')->not->toContain('4111');
});

test('a failed Postgres copy whose load rolled back says nothing changed, and MySQL’s and MongoDB’s that the copy may be partial', function (string $key, string $tail) {
    [$workspace, , $import] = dokployCopyImport(managed: true);
    $inventory = $workspace->machines()->first()->inventory;
    $inventory['services'][2]['details'] = ['managed' => 'true'];
    $workspace->machines()->first()->forceFill(['inventory' => $inventory])->save();
    app(DokployData::class)->start($import, $workspace->owner);
    finishCopyJob(copyJobOf($key), 'succeeded', ['exit_code' => 1], [
        'psql:<stdin>:128: ERROR:  duplicate key value violates unique constraint "pg_largeobject_metadata_oid_index"',
        'The load rolled back, so ServerOS’s copy is as it was.',
        'The copy stopped: the load ended with exit code 3.',
    ]);

    expect(Imports::moves($import)[$key]['data'])->toMatchArray(['state' => 'failed', 'note' => implode("\n", [
        'psql:<stdin>:128: ERROR:  duplicate key value violates unique constraint "pg_largeobject_metadata_oid_index"',
        'The copy stopped: the load ended with exit code 3.',
        $tail,
    ])]);
})->with([
    'Postgres' => ['postgres:pg', 'Nothing changed in ServerOS’s shop-db: the load rolled back. Copy the data again.'],
    // Only Postgres's load is one transaction: a line saying otherwise doesn't count for the others.
    'MySQL' => ['mysql:my', 'ServerOS’s blog-db may now be empty or hold only part of the data. Copy the data again.'],
]);

test('a load that finds itself in another container says nothing changed', function (array $output) {
    [$workspace, , $import] = dokployCopyImport(managed: true);
    app(DokployData::class)->start($import, $workspace->owner);
    finishCopyJob(copyJobOf('postgres:pg'), 'succeeded', ['exit_code' => 1], $output);

    expect(Imports::moves($import)['postgres:pg']['data']['note'])
        ->toBe('Nothing changed: the database on shop-db’s port isn’t ServerOS’s shop-db, so ServerOS didn’t empty it. Check shop-db is running, then copy the data again.');
})->with([
    'Postgres' => [['psql:<stdin>:3: ERROR:  This database isn’t in ServerOS’s container, so nothing changed.', 'CONTEXT:  PL/pgSQL function inline_code_block line 3 at RAISE', 'The copy stopped: the load ended with exit code 3.']],
    'MySQL and MariaDB' => [['ERROR 1242 (21000) at line 1: Subquery returns more than 1 row', 'The copy stopped: the load ended with exit code 1.']],
]);

test('a cancelled copy counts as copying until its script has stopped itself, then fails saying the data may be partial', function (array $ended) {
    [$workspace, $machine, $import] = dokployCopyImport(managed: true);
    $data = app(DokployData::class);
    $data->start($import, $workspace->owner);
    $copy = copyJobOf('postgres:pg');

    // The machine's word: the client in the container was stopped, the script maybe not.
    $job = DaemonJob::query()->findOrFail($copy);
    $job->forceFill(['finished_at' => now(), 'result' => null] + $ended)->save();
    $data->jobFinished($job);
    expect(Imports::moves($import)['postgres:pg']['data'])->toMatchArray(['state' => 'copying',
        'note' => 'ServerOS stopped waiting on the copy, but it may still be running in Dokploy’s container. It counts as copying until it has stopped itself, within 60 minutes.']);

    // It isn't started again, and imports:tidy leaves it, while the script may still run.
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    $this->travel(50)->minutes();
    $machine->forceFill(['last_seen_at' => now()])->save();
    $data->start($import->fresh(), $workspace->owner);
    $this->artisan('imports:tidy')->assertSuccessful();
    expect(collect(dokployCopyJobsSent())->where('service', 'docker:pg1')->all())->toBe([])
        ->and(Imports::moves($import)['postgres:pg']['data']['state'])->toBe('copying');

    // Past its deadline, it's over.
    $this->travel(15)->minutes();
    $machine->forceFill(['last_seen_at' => now()])->save();
    $this->artisan('imports:tidy')->assertSuccessful();
    expect(Imports::moves($import)['postgres:pg']['data']['state'])->toBe('failed')
        ->and(Imports::moves($import)['postgres:pg']['data']['note'])->toEndWith("\nServerOS’s shop-db may now be empty or hold only part of the data. Copy the data again.");
    $data->start($import->fresh(), $workspace->owner);
    expect(collect(dokployCopyJobsSent())->where('type', 'service_exec')->pluck('service')->all())->toBe(['docker:pg1']);
})->with([
    'cancelled' => [['state' => 'cancelled', 'error' => ['phase' => 'cancelled', 'message' => 'command cancelled']]],
    'the daemon restarted' => [['state' => 'failed', 'error' => ['phase' => 'interrupted', 'message' => 'the daemon restarted while this job was running']]],
    // Its docker exec client was stopped at the daemon's own limit for a command, or the job's.
    'the daemon gave up at its limit' => [['state' => 'failed', 'error' => ['phase' => 'exec', 'message' => 'the command was still running after 3600s']]],
    'the job timed out' => [['state' => 'timed_out', 'error' => ['phase' => 'timeout', 'message' => 'gave up after 3660s']]],
]);

test('a copy’s time limit comes from the config, from 10 minutes to a day, and a stopped copy counts as copying for as long', function () {
    [$workspace, $machine, $import] = dokployCopyImport(managed: true);
    $data = app(DokployData::class);
    $sent = fn () => collect(dokployCopyJobsSent())->where('type', 'service_exec')->where('service', 'docker:pg1')->values();

    foreach ([7200 => 7200, 60 => 600, 999999 => 86400] as $set => $limit) {
        config()->set('imports.dokploy.copy_timeout', $set);
        expect(DokployData::timeout())->toBe($limit)
            ->and(DokployData::command('postgres'))->toContain('end=$((now + '.($limit - 120).'))');
    }

    config()->set('imports.dokploy.copy_timeout', 7200);
    $data->start($import, $workspace->owner);
    $job = DaemonJob::query()->findOrFail(copyJobOf('postgres:pg'));
    expect($sent()->sole())->toMatchArray(['timeout_secs' => 7200])
        ->and($sent()->sole()['command'])->toContain('end=$((now + 7080))')
        ->and($job->timeoutSecs())->toBe(7260);

    // Stopped after its first hour: the script may run for another.
    $job->forceFill(['state' => 'failed', 'finished_at' => now(), 'error' => ['phase' => 'exec', 'message' => 'the command was still running after 3600s']])->save();
    $data->jobFinished($job);
    expect(Imports::moves($import)['postgres:pg']['data']['note'])->toContain('within 120 minutes.');

    $this->travel(100)->minutes();
    $machine->forceFill(['last_seen_at' => now()])->save();
    $this->artisan('imports:tidy')->assertSuccessful();
    expect(Imports::moves($import)['postgres:pg']['data']['state'])->toBe('copying');

    $this->travel(25)->minutes();
    $machine->forceFill(['last_seen_at' => now()])->save();
    $this->artisan('imports:tidy')->assertSuccessful();
    expect(Imports::moves($import)['postgres:pg']['data']['state'])->toBe('failed');
});

test('a copy that fails before it runs isn’t taken as still running', function () {
    [$workspace, , $import] = dokployCopyImport(managed: true);
    $data = app(DokployData::class);
    $data->start($import, $workspace->owner);
    $job = DaemonJob::query()->findOrFail(copyJobOf('postgres:pg'));
    $job->forceFill(['state' => 'failed', 'finished_at' => now(), 'error' => ['phase' => 'exec', 'message' => 'No such container: pg1']])->save();
    $data->jobFinished($job);

    expect(Imports::moves($import)['postgres:pg']['data'])->toMatchArray(['state' => 'failed',
        'note' => "No such container: pg1\nServerOS’s shop-db may now be empty or hold only part of the data. Copy the data again."]);
});

test('a MySQL database whose name would break out of its quotes isn’t copied', function () {
    [$workspace, , $import] = dokployCopyImport();
    $snapshot = $import->snapshot;
    foreach ($snapshot['projects'][0]['environments'][0]['services'] as $i => $service) {
        if ($service['kind'] === 'mysql') {
            $snapshot['projects'][0]['environments'][0]['services'][$i]['database']['name'] = 'blog`; drop database mysql; -- ';
        }
    }
    $import->forceFill(['snapshot' => $snapshot])->save();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/data");
    finishCopyJob(copyJobOf('mysql:my'), 'succeeded');

    expect(Imports::moves($import)['mysql:my']['data'])->toMatchArray(['state' => 'failed', 'note' => 'ServerOS can’t copy a database whose name has a backtick in it.'])
        ->and(collect(dokployCopyJobsSent())->where('type', 'service_exec')->pluck('service')->all())->toBe([]);
});

test('the copy scripts are valid shell, stream the dump and keep logins out of the command', function (string $kind) {
    $script = DokployData::command($kind);
    $file = tempnam(sys_get_temp_dir(), 'copy');
    file_put_contents($file, $script);
    exec('sh -n '.escapeshellarg($file).' 2>&1', $out, $code);
    unlink($file);

    expect($code)->toBe(0, implode("\n", $out))
        ->and($script)->toContain('serveros-copy rows')->toContain('exit 3')->toContain('timeout -k 10')
        ->and($script)->not->toContain('cmp ')->not->toContain('diff ')
        // Nothing waits on a process it started in the background: the database is the container's first process, which would reap it.
        ->and($script)->not->toMatch('/&\s*$/m')->not->toContain('kill ')
        // The dump goes into a pipe, never a file in Dokploy's container.
        ->and($script)->not->toContain('--archive=')->not->toMatch('/(pg_dump|mysqldump|mariadb-dump)[^|\n]*(>| -f |--file|--result-file)/');
})->with(['postgres', 'mysql', 'mariadb', 'mongo']);

test('MySQL’s copy keeps events', function () {
    expect(DokployData::command('mysql'))->toContain('--events')
        ->and(DokployData::command('mariadb'))->toContain('--events');
});

/*
 * The scripts themselves, run with stand-ins for the database clients: what
 * they'd do in Dokploy's container, short of the databases.
 */

/**
 * Runs a copy script with stand-in clients and returns its exit code, its
 * output, and what the stand-ins saw.
 *
 * @param  array<string, string>  $env
 * @param  array<string, string>  $stubs  client name => shell script body
 * @param  string|null  $tmp  the script's TMPDIR, where its lock goes: its own, unless given, so tests running at once don't share one
 * @return array{code: int, out: string, calls: string, loaded: string|null}
 */
function runCopyScript(string $kind, array $env, array $stubs, ?string $tmp = null): array
{
    $dir = sys_get_temp_dir().'/copy-test-'.Str::random(8);
    mkdir("{$dir}/bin", 0700, true);
    $tmp ??= "{$dir}/tmp";
    is_dir($tmp) || mkdir($tmp, 0700, true);
    foreach ($stubs as $name => $body) {
        file_put_contents("{$dir}/bin/{$name}", "#!/bin/sh\necho \"{$name} \$*\" >> \"\$STUB/calls\"\n{$body}\n");
        chmod("{$dir}/bin/{$name}", 0755);
    }
    file_put_contents("{$dir}/script.sh", DokployData::command($kind));
    $env = ['PATH' => "{$dir}/bin:".getenv('PATH'), 'STUB' => $dir, 'TMPDIR' => $tmp, 'TARGET_HOST' => '172.17.0.1', 'TARGET_PORT' => '5433', 'TARGET_ID' => 'aaaaaaaaaaaa'] + $env;
    $process = proc_open(['sh', "{$dir}/script.sh"], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    $code = proc_close($process);
    $result = ['code' => $code, 'out' => $out, 'calls' => (string) @file_get_contents("{$dir}/calls"), 'loaded' => is_file("{$dir}/loaded") ? (string) file_get_contents("{$dir}/loaded") : null];
    exec('rm -rf '.escapeshellarg($dir));

    return $result;
}

/** A dump as pg_dump 17 writes it, large objects and all, or cut off part way through a table's rows. */
function postgresDump(bool $complete = true): string
{
    $dump = <<<'SQL'
        SET statement_timeout = 0;
        CREATE TABLE public.users (id integer, bio text);
        COPY public.users (id, bio) FROM stdin;
        1	a line\nCOPY fake (x) FROM stdin;
        2	b
        \.
        COPY public."Odd Name" (x) FROM stdin;
        \.
        COPY app.orders (id) FROM stdin;
        1
        2
        3
        \.
        SELECT pg_catalog.lo_create('16396');

        --
        -- Data for Name: 16396..16396; Type: BLOBS; Schema: -; Owner: -
        --

        BEGIN;

        SELECT pg_catalog.lo_open('16396', 131072);
        SELECT pg_catalog.lowrite(0, '\x61');
        SELECT pg_catalog.lo_close(0);

        COMMIT;

        CREATE PUBLICATION shop_pub;

        --
        -- PostgreSQL database dump complete
        --

        \unrestrict abc123
        SQL;

    return $complete ? $dump : rtrim(substr($dump, 0, (int) strpos($dump, "3\n\\.\nSELECT")));
}

/** @return array<string, string> stand-ins for psql and pg_dump: the dump, and ServerOS's copy saying where it is and what it holds */
function postgresStubs(string $seen, string $target, ?string $dump = null, int $load = 0): array
{
    $dump ??= postgresDump();

    return [
        'pg_dump' => 'cat <<\'DUMP\''."\n{$dump}\nDUMP",
        'psql' => <<<SH
            case "\$*" in
              *pg_read_file*) echo '{$seen}' ;;
              *"serveros-copy other"*) echo 'serveros-copy other analytics' ;;
              *"-f -"*) cat > "\$STUB/loaded"; exit {$load} ;;
              *qt.sql*) printf '%s\\n' '{$target}' | tr '|' '\\n' ;;
              *q.sql*) echo generated ;;
            esac
            SH,
    ];
}

function postgresEnv(): array
{
    return ['SOURCE_USER' => 'shop', 'SOURCE_PASSWORD' => 'pw', 'SOURCE_DB' => 'shop', 'TARGET_USER' => 'shop', 'TARGET_PASSWORD' => 'pw', 'TARGET_DB' => 'shop'];
}

test('the Postgres copy streams the dump into ServerOS’s copy, after checking in the same session that it’s ServerOS’s container, and counts the rows from the dump', function () {
    $run = runCopyScript('postgres', postgresEnv(), postgresStubs('aaaaaaaaaaaa', 'public.users 2|public."Odd Name" 0|app.orders 3'));

    expect($run['code'])->toBe(0, $run['out'])
        ->and($run['out'])->toContain("serveros-copy other analytics\n")->toContain("serveros-copy rows 3\n");
    // The session that loads it checks where it is, then empties it, then loads what the dump sends.
    $loaded = (string) $run['loaded'];
    expect(strpos($loaded, "is distinct from current_setting('serveros.copy_target')"))->toBeLessThan(strpos($loaded, 'drop schema'))
        ->and(strpos($loaded, 'drop schema'))->toBeLessThan(strpos($loaded, 'COPY public.users'))
        ->and($run['calls'])->toContain('-v serveros_copy_target=aaaaaaaaaaaa -f -')
        // Dokploy's database is read once, by the dump: its rows aren't counted.
        ->and(substr_count($run['calls'], '-h 127.0.0.1'))->toBe(2)
        ->and($run['calls'])->not->toMatch('/127\.0\.0\.1[^\n]*q\.sql/');
});

test('the Postgres copy loads in one transaction, which commits only a dump that says it’s complete', function () {
    $run = runCopyScript('postgres', postgresEnv(), postgresStubs('aaaaaaaaaaaa', 'public.users 2|public."Odd Name" 0|app.orders 3'));
    $loaded = (string) $run['loaded'];

    expect($run['code'])->toBe(0, $run['out'])
        ->and($run['calls'])->toContain('--single-transaction -q -o /dev/null -v serveros_copy_target=aaaaaaaaaaaa -f -')
        // pg_dump's own BEGIN and COMMIT around large objects' data would commit the load part way.
        ->and($loaded)->not->toMatch('/^(BEGIN|COMMIT);$/m')->toContain("SELECT pg_catalog.lowrite(0, '\\x61');")
        ->and($loaded)->not->toContain('The dump stopped')->toEndWith("\\unrestrict abc123\n");

    // pg_dump stopped part way through a table, or before it wrote anything: the load ends on an error, and rolls back.
    foreach ([postgresDump(complete: false) => "2\n\\.\ndo $$ begin raise exception 'The dump stopped before it finished, so nothing changed.'; end $$;\n", '' => "do $$ begin raise exception 'The dump stopped before it finished, so nothing changed.'; end $$;\n"] as $dump => $end) {
        $stubs = postgresStubs('aaaaaaaaaaaa', 'public.users 2', $dump, load: 3);
        if ($dump === '') {
            $stubs['pg_dump'] = 'exit 1';
        }
        $run = runCopyScript('postgres', postgresEnv(), $stubs);
        expect($run['code'])->toBe(1)
            ->and((string) $run['loaded'])->toEndWith($end)
            ->and($run['out'])->toContain("The load rolled back, so ServerOS’s copy is as it was.\nThe copy stopped: the load ended with exit code 3.");
    }
});

test('the Postgres copy empties what lives outside a schema too: large objects, publications and subscriptions', function () {
    $run = runCopyScript('postgres', postgresEnv(), postgresStubs('aaaaaaaaaaaa', 'public.users 2|public."Odd Name" 0|app.orders 3'));
    $loaded = (string) $run['loaded'];

    expect($run['code'])->toBe(0, $run['out']);
    foreach (["execute format('drop schema %I cascade', s);", "execute format('drop subscription %I', s);", "execute format('drop publication %I', s);", 'perform lo_unlink(oid) from pg_largeobject_metadata;'] as $emptied) {
        expect(strpos($loaded, $emptied))->toBeInt()->toBeLessThan(strpos($loaded, 'COPY public.users'));
    }
});

test('the Postgres copy changes nothing when ServerOS’s port leads to another container', function () {
    $run = runCopyScript('postgres', postgresEnv(), postgresStubs('dddddddddddd', 'public.users 2'));

    expect($run['code'])->toBe(4)
        ->and($run['out'])->toContain('The database on port 5433 isn’t in ServerOS’s container, so nothing changed.')
        ->and($run['loaded'])->toBeNull()
        ->and($run['calls'])->not->toContain('pg_dump');
});

test('the Postgres copy fails, saying which, when ServerOS’s copy doesn’t hold the dump’s rows', function () {
    $run = runCopyScript('postgres', postgresEnv(), postgresStubs('aaaaaaaaaaaa', 'public.users 1|public."Odd Name" 0|app.orders 3'));

    expect($run['code'])->toBe(3)
        ->and($run['out'])->toContain("The row counts differ. In Dokploy’s dump:\npublic.users 2\nIn ServerOS:\npublic.users 1\n");
});

test('a copy refuses while an earlier one from the same container still runs, and takes over a lock older than any copy', function () {
    // The container's temp folder, this test's own.
    $tmp = sys_get_temp_dir().'/copy-lock-'.Str::random(8);
    $lock = "{$tmp}/serveros-import-copy.lock";
    mkdir($lock, 0700, true);
    // It holds the lock until its deadline, which it noted.
    file_put_contents("{$lock}/until", (string) (time() + 3000));
    try {
        $run = runCopyScript('postgres', postgresEnv(), postgresStubs('aaaaaaaaaaaa', 'public.users 2|public."Odd Name" 0|app.orders 3'), $tmp);
        expect($run['code'])->toBe(5)
            ->and($run['calls'])->toBe('')
            ->and(is_dir($lock))->toBeTrue();

        file_put_contents("{$lock}/until", (string) (time() - 61));
        $run = runCopyScript('postgres', postgresEnv(), postgresStubs('aaaaaaaaaaaa', 'public.users 2|public."Odd Name" 0|app.orders 3'), $tmp);
        expect($run['code'])->toBe(0, $run['out'])
            ->and(is_dir($lock))->toBeFalse()
            ->and(glob("{$tmp}/*"))->toBe([]);
    } finally {
        exec('rm -rf '.escapeshellarg($tmp));
    }
});

test('a copy doesn’t start in a container without a timeout command that works', function (string $timeout) {
    $tmp = sys_get_temp_dir().'/copy-lock-'.Str::random(8);
    try {
        $run = runCopyScript('postgres', postgresEnv(), postgresStubs('aaaaaaaaaaaa', 'public.users 2') + ['timeout' => $timeout], $tmp);

        expect($run['code'])->toBe(6)
            ->and($run['out'])->toContain('This container has no timeout command that works, so the copy didn’t start.')
            ->and($run['calls'])->not->toContain('psql')->not->toContain('pg_dump')
            ->and(glob("{$tmp}/*"))->toBe([]);
    } finally {
        exec('rm -rf '.escapeshellarg($tmp));
    }
})->with([
    'none' => ['exit 127'],
    // BusyBox before 1.30 takes -t SECS, and no -k.
    'an old BusyBox' => ['case "$1" in -k) echo "timeout: unrecognized option: k" >&2; exit 1 ;; esac; exec "$@"'],
]);

test('a copy stops itself at its deadline', function () {
    // The clock jumps past the deadline after the script starts.
    $stubs = postgresStubs('aaaaaaaaaaaa', 'public.users 2') + ['date' => 'if [ -f "$STUB/started" ]; then echo 99999; else touch "$STUB/started"; echo 1000; fi'];
    $run = runCopyScript('postgres', postgresEnv(), $stubs);

    expect($run['code'])->toBe(124)
        ->and($run['out'])->toContain('The copy ran out of time and stopped.')
        ->and($run['calls'])->not->toContain('psql');
});

/** @return array<string, string> stand-ins for the MySQL clients, with the dump given */
function mysqlStubs(string $dump, string $target, string $seen = 'aaaaaaaaaaaa', string $client = 'mysql', string $dumper = 'mysqldump', string $defaults = 'latin1 latin1_swedish_ci'): array
{
    return [
        $dumper => 'cat <<\'DUMP\''."\n{$dump}\nDUMP",
        $client => <<<SH
            case "\$*" in
              *"select @@hostname"*) echo {$seen}; exit ;;
              *"serveros-copy other"*) exit ;;
              *default_character_set_name*) printf '%s\\n' '{$defaults}'; exit ;;
            esac
            in=\$(cat)
            case "\$in" in
              "select concat('select concat"*) echo generated ;;
              generated) printf '%s\\n' '{$target}' | tr '|' '\\n' ;;
              *) printf '%s\\n' "\$in" > "\$STUB/loaded" ;;
            esac
            SH,
    ];
}

test('the MySQL copy counts each table’s rows from the dump, one INSERT a table or one row a line', function (string $inserts) {
    $dump = "CREATE TABLE `posts` (\n  `id` int\n);\n{$inserts}\nCREATE TABLE `odd``name` (\n  `x` int\n);\nINSERT INTO `odd``name` VALUES (1),(2);\nCREATE TABLE `empty_one` (\n  `x` int\n);";
    $run = runCopyScript('mysql', ['SOURCE_PASSWORD' => 'pw', 'SOURCE_DB' => 'blog', 'TARGET_PASSWORD' => 'pw', 'TARGET_DB' => 'blog'],
        mysqlStubs($dump, 'posts 3|odd`name 2|empty_one 0'));

    expect($run['code'])->toBe(0, $run['out'])
        ->and($run['out'])->toContain("serveros-copy rows 3\n")
        // The load checks where it is before it drops anything, with a select: MariaDB's `do` drops the error.
        ->and((string) $run['loaded'])->toStartWith("select (select 1 from (select 1 union all select 2) serveros_check where @@hostname <> 'aaaaaaaaaaaa') into @serveros_check;\ndrop database if exists `blog`;")
        // Made again with Dokploy's database's defaults, which the dump doesn't carry.
        ->and((string) $run['loaded'])->toContain("\ncreate database `blog` character set latin1 collate latin1_swedish_ci;\nuse `blog`;\n");
})->with([
    'mysqldump' => ["INSERT INTO `posts` VALUES (1,'a''b),(c'),(2,'x\\\\y\\'('),(3,NULL);"],
    'MariaDB 11' => ["INSERT INTO `posts` VALUES\n(1,'a''b),(c'),\n(2,'x\\\\y\\'('),\n(3,NULL);"],
]);

test('the MySQL and MariaDB copies change nothing when ServerOS’s port leads to another container', function (string $kind, string $client, string $dumper) {
    $run = runCopyScript($kind, ['SOURCE_PASSWORD' => 'pw', 'SOURCE_DB' => 'blog', 'TARGET_PASSWORD' => 'pw', 'TARGET_DB' => 'blog'],
        mysqlStubs("CREATE TABLE `posts` (\n  `id` int\n);", 'posts 0', 'dddddddddddd', $client, $dumper));

    expect($run['code'])->toBe(4)
        ->and($run['out'])->toContain('The database on port 5433 isn’t in ServerOS’s container, so nothing changed.')
        ->and($run['loaded'])->toBeNull()
        ->and($run['calls'])->not->toContain($dumper);
})->with([
    'MySQL' => ['mysql', 'mysql', 'mysqldump'],
    'MariaDB' => ['mariadb', 'mariadb', 'mariadb-dump'],
]);

test('the MySQL and MariaDB copies stop before emptying anything when they can’t tell the database’s character set', function (string $kind, string $client, string $dumper, string $defaults) {
    $run = runCopyScript($kind, ['SOURCE_PASSWORD' => 'pw', 'SOURCE_DB' => 'blog', 'TARGET_PASSWORD' => 'pw', 'TARGET_DB' => 'blog'],
        mysqlStubs("CREATE TABLE `posts` (\n  `id` int\n);", 'posts 0', 'aaaaaaaaaaaa', $client, $dumper, $defaults));

    expect($run['code'])->toBe(1)
        ->and($run['out'])->toContain('ServerOS couldn’t tell the character set of Dokploy’s database, so the copy stopped.')
        ->and($run['loaded'])->toBeNull()
        ->and($run['calls'])->not->toContain($dumper);
})->with([
    'MySQL, nothing' => ['mysql', 'mysql', 'mysqldump', ''],
    'MariaDB, NULL' => ['mariadb', 'mariadb', 'mariadb-dump', 'NULL'],
    'not a name' => ['mysql', 'mysql', 'mysqldump', 'utf8mb4 utf8mb4_bin; drop database mysql'],
]);

test('the MongoDB copy changes nothing when ServerOS’s port leads to another container', function (string $when) {
    // Another container answers on the port at first, or only by the time the copy empties it.
    $stubs = [
        'mongosh' => <<<SH
            case "\$*" in
              *guard.js*) echo "guard EMPTY=\$EMPTY" >> "\$STUB/calls"; if [ "{$when}" = first ] || [ "\$EMPTY" = 1 ]; then exit 4; fi ;;
            esac
            SH,
        'mongodump' => 'echo archive',
        'mongorestore' => 'cat > "$STUB/loaded"',
    ];
    $run = runCopyScript('mongo', ['SOURCE_URI' => 'mongodb://m:p@127.0.0.1:27017/', 'TARGET_URI' => 'mongodb://m:p@172.17.0.1:5433/'], $stubs);

    expect($run['code'])->toBe(4)
        ->and($run['out'])->toContain('The database on port 5433 isn’t in ServerOS’s container, so nothing changed.')
        ->and($run['loaded'])->toBeNull()
        ->and($run['calls'])->not->toContain('mongodump')->not->toContain('mongorestore');
})->with(['first', 'emptying']);

test('the MongoDB copy counts each collection’s documents from what mongorestore restored, failures included', function (string $restored, int $code) {
    $stubs = [
        'mongosh' => <<<'SH'
            case "$*" in
              *guard.js*) echo "guard EMPTY=$EMPTY" >> "$STUB/calls" ;;
              *count.js*) printf 'shop.orders 1234\nshop.bigorders 0\n' ;;
            esac
            SH,
        'mongodump' => 'echo archive',
        'mongorestore' => "cat > \"\$STUB/loaded\"\nprintf '%s\\n' '2026-12-02T19:03:45.700+0000\tfinished restoring `shop.orders` ({$restored})' '2026-12-02T19:03:45.700+0000\tfinished restoring `shop.bigorders` (0 documents, 0 failures)' '2026-12-02T19:03:45.732+0000\t1234 document(s) restored successfully.' >&2",
    ];
    $run = runCopyScript('mongo', ['SOURCE_URI' => 'mongodb://m:p@127.0.0.1:27017/', 'TARGET_URI' => 'mongodb://m:p@172.17.0.1:5433/'], $stubs);

    expect($run['code'])->toBe($code, $run['out'])
        ->and($run['calls'])->toContain("guard EMPTY=0\n")->toContain("guard EMPTY=1\n")
        ->and(trim((string) $run['loaded']))->toBe('archive');
})->with([
    'all restored' => ['1234 documents, 0 failures', 0],
    'some failed' => ['1230 documents, 4 failures', 0],
    'some missing' => ['1230 documents, 0 failures', 3],
]);
