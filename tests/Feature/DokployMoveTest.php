<?php

use App\Enums\Plan;
use App\Enums\WorkspacePermission;
use App\Jobs\MoveImport;
use App\Jobs\ReadImport;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\GitHubInstallation;
use App\Models\Import;
use App\Models\ImportItem;
use App\Models\Machine;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceCustomRole;
use App\Support\Activity\ActivityLine;
use App\Support\DaemonJobQueue;
use App\Support\Imports\Dokploy\DokployMove;
use App\Support\Imports\Dokploy\DokploySnapshot;
use App\Support\Imports\Imports;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as GatewayRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Yaml\Yaml;

const MOVE_COMMIT = 'abcdef0123456789abcdef0123456789abcdef01';

/** @return array{0: Workspace, 1: Machine} */
function moveMachine(bool $branchExists = true): array
{
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake([
        '127.0.0.1:8090/*' => Http::response(['queued' => true], 202),
        'api.github.com/repos/acme/storefront/commits/*' => $branchExists ? Http::response(['sha' => MOVE_COMMIT]) : Http::response(['message' => 'Not Found'], 404),
        'api.github.com/*' => Http::response(['message' => 'Not Found'], 404),
    ]);

    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'old-box', 'ip_address' => '203.0.113.7']);
    $machine->forceFill([
        'uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => '0.1.1-pre.53',
        'facts' => ['docker_version' => '28.5.0', 'interfaces' => [['name' => 'docker0', 'addresses' => ['172.17.0.1/16']]]],
    ])->save();

    return [$workspace, $machine];
}

/** A read import of a Dokploy project with a database, apps from an image, GitHub, Gitea, and a Compose file. */
function movableImport(Workspace $workspace, Machine $machine): Import
{
    GitHubInstallation::query()->forceCreate(['workspace_id' => $workspace->id, 'installation_id' => 42, 'account_login' => 'acme', 'account_type' => 'Organization']);
    $compose = <<<'YAML'
services:
  web:
    image: nginx:1.27-alpine
    labels:
      - traefik.enable=true
      - traefik.http.routers.edge.rule=Host(`edge.shop.test`)
      - com.example.keep=yes
    networks:
      - dokploy-network
  cache:
    image: redis:7
    deploy:
      replicas: 2
networks:
  dokploy-network:
    external: true
YAML;

    $snapshot = DokploySnapshot::make([[
        'project' => ['projectId' => 'prj_shop', 'name' => 'Shop', 'env' => 'SHARED_SECRET=from-project'],
        'tags' => [['name' => 'team:web', 'color' => '#3b82f6']],
        'environments' => [
            ['environmentId' => 'env_prod', 'name' => 'production', 'env' => 'LEVEL=prod'],
            ['environmentId' => 'env_stg', 'name' => 'staging', 'env' => ''],
            ['environmentId' => 'env_review', 'name' => 'review', 'env' => ''],
        ],
        'services' => [
            ['kind' => 'application', 'applicationId' => 'app_store', 'environmentId' => 'env_prod', 'name' => 'storefront', 'appName' => 'shop-storefront-6caklr',
                'sourceType' => 'github', 'owner' => 'acme', 'repository' => 'storefront', 'branch' => 'main', 'buildType' => 'nixpacks',
                'env' => "DATABASE_URL=postgres://shop:pg-secret@shop-db-k2j8x1:5432/shop\nDB_HOST=shop-db-k2j8x1\nSHARED=\${{project.SHARED_SECRET}}\nLEVEL=\${{environment.LEVEL}}",
                'domains' => [['host' => 'app.shop.test', 'path' => '/', 'port' => 3000]],
                'mounts' => [['type' => 'volume', 'volumeName' => 'shop-uploads', 'mountPath' => '/app/uploads']]],
            ['kind' => 'application', 'applicationId' => 'app_www', 'environmentId' => 'env_stg', 'name' => 'web', 'appName' => 'shop-web-w4prli',
                'sourceType' => 'docker', 'dockerImage' => 'nginx:1.27-alpine', 'env' => '', 'domains' => [['host' => 'staging.shop.test', 'port' => 80]]],
            ['kind' => 'application', 'applicationId' => 'app_admin', 'environmentId' => 'env_review', 'name' => 'admin', 'appName' => 'shop-admin-a1',
                'sourceType' => 'gitea', 'giteaOwner' => 'acme', 'giteaRepository' => 'admin'],
            ['kind' => 'compose', 'composeId' => 'cmp_edge', 'environmentId' => 'env_prod', 'name' => 'edge', 'appName' => 'shop-edge-pmc7rq',
                'sourceType' => 'raw', 'composeType' => 'docker-compose', 'composeFile' => $compose, 'env' => 'EDGE=1'],
            ['kind' => 'postgres', 'postgresId' => 'pg_shop', 'environmentId' => 'env_prod', 'name' => 'shop-db', 'appName' => 'shop-db-k2j8x1',
                'databaseName' => 'shop', 'databaseUser' => 'shop', 'databasePassword' => 'pg-secret', 'dockerImage' => 'postgres:16'],
        ],
    ]]);

    return Import::query()->forceCreate([
        'workspace_id' => $workspace->id, 'user_id' => $workspace->owner_id, 'machine_id' => $machine->id,
        'platform' => 'dokploy', 'source' => 'api', 'label' => 'https://dokploy.example.com', 'status' => Import::READY, 'snapshot' => $snapshot,
    ]);
}

/** @return list<array<string, mixed>> the deploy jobs sent to the gateway, in order */
function movedDeploys(): array
{
    return collect(Http::recorded())
        ->map(fn (array $pair) => $pair[0])
        ->filter(fn (GatewayRequest $request) => str_ends_with($request->url(), '/commands'))
        ->map(fn (GatewayRequest $request) => json_decode($request->body(), true)['command']['job'] ?? null)
        ->filter(fn ($job) => is_array($job) && ($job['type'] ?? null) === 'deploy')
        ->values()->all();
}

test('moving makes the projects and deploys each ready service next to Dokploy, database first, without domains', function () {
    [$workspace, $machine] = moveMachine();
    $import = movableImport($workspace, $machine);
    $owner = $workspace->owner;

    $this->actingAs($owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasNoErrors();

    $project = Project::query()->sole();
    expect($project->name)->toBe('Shop')
        ->and($project->tags->pluck('name')->all())->toBe(['team:web'])
        // Every environment comes along, even one with nothing ready to move yet.
        ->and($project->environments()->orderBy('position')->pluck('name')->all())->toBe(['Production', 'staging', 'review']);

    $deploys = collect(movedDeploys())->keyBy('service');
    expect($deploys->keys()->all())->toBe(['shop-db', 'storefront', 'edge', 'web'])
        ->and(collect($deploys)->every(fn (array $job) => ($job['domains'] ?? []) === []))->toBeTrue();

    // The database keeps Dokploy's credentials, so the data that moves later still matches.
    expect($deploys['shop-db']['env'])->toMatchArray(['POSTGRES_USER' => 'shop', 'POSTGRES_PASSWORD' => 'pg-secret', 'POSTGRES_DB' => 'shop']);

    // The app is built from its GitHub branch, with Railpack, and pointed at the moved database.
    $store = $deploys['storefront'];
    expect($store['repo'])->toBe('https://github.com/acme/storefront.git')
        ->and($store['commit'])->toBe(MOVE_COMMIT)
        ->and($store['build']['method'])->toBe('railpack')
        ->and($store['volumes'])->toBe([['name' => 'app-uploads', 'path' => '/app/uploads']])
        ->and($store['env'])->toMatchArray([
            'DATABASE_URL' => 'postgres://shop:pg-secret@172.17.0.1:'.$deploys['shop-db']['port'].'/shop',
            'DB_HOST' => '172.17.0.1',
            'SHARED' => 'from-project',
            'LEVEL' => 'prod',
        ]);

    // The Compose file loses what Dokploy added to it.
    $compose = Yaml::parse($deploys['edge']['files']['compose.yaml']);
    expect($compose['services']['web']['labels'])->toBe(['com.example.keep=yes'])
        ->and($compose['services']['web'])->not->toHaveKey('networks')
        ->and($compose['services']['cache'])->not->toHaveKey('deploy')
        ->and($compose)->not->toHaveKey('networks')
        ->and($deploys['edge']['env'])->toBe(['EDGE' => '1']);

    expect($deploys['web']['build']['image'])->toBe('nginx:1.27-alpine');

    // Each service is on its project, in its environment, and tracked.
    $nodes = $project->nodes()->with('environment')->get()->keyBy('name')->sortKeys();
    expect($nodes->map(fn ($n) => [$n->kind, $n->template, $n->environment->name])->all())->toBe([
        'edge' => ['app', null, 'Production'],
        'shop-db' => ['database', 'postgres', 'Production'],
        'storefront' => ['app', null, 'Production'],
        'web' => ['app', null, 'staging'],
    ]);
    $moves = Imports::moves($import);
    expect(collect($moves)->pluck('state')->unique()->all())->toBe([ImportItem::DEPLOYING])
        ->and(array_keys($moves))->not->toContain('application:app_admin')
        ->and($moves['postgres:pg_shop']['project'])->toBe($project->uid);

    // The preview doesn't count the import's own new apps as taken.
    $machine->forceFill(['inventory' => ['services' => [['key' => 'docker:1', 'name' => 'serveros-storefront-1', 'details' => ['compose_project' => 'serveros-storefront']]]]])->save();
    $row = collect(Imports::preview($import->fresh())['rows'])->firstWhere('key', 'application:app_store');
    expect($row['target'])->toBe('storefront')
        ->and(array_column($row['notes'], 'text'))->not->toContain('Named storefront-2, since that name is taken.');

    expect(Activity::query()->where('action', 'import.move')->sole())->subject->toBe('https://dokploy.example.com')
        ->and(ActivityLine::sentence(Activity::query()->where('action', 'import.service')->orderBy('id')->first()))
        ->toBe("{$owner->name} started moving shop-db from Dokploy, as shop-db in Shop on old-box");
});

test('a finished deploy marks its service moved, and a failed one is taken off the project and tried again on the next run', function () {
    [$workspace, $machine] = moveMachine();
    $import = movableImport($workspace, $machine);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move");

    $items = $import->items()->whereNotNull('daemon_job_id')->get()->keyBy('service');
    $db = DaemonJob::query()->findOrFail($items['shop-db']->daemon_job_id);
    $db->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    Imports::jobFinished($db);
    $web = DaemonJob::query()->findOrFail($items['web']->daemon_job_id);
    $web->forceFill(['state' => 'failed', 'finished_at' => now(), 'error' => ['phase' => 'health', 'message' => 'health check failed: returned HTTP 502']])->save();
    Imports::jobFinished($web);

    $moves = Imports::moves($import);
    expect($moves['postgres:pg_shop']['state'])->toBe(ImportItem::DONE)
        ->and($moves['application:app_www'])->toMatchArray(['state' => ImportItem::FAILED, 'error' => 'health check failed: returned HTTP 502'])
        ->and(Project::query()->sole()->nodes()->pluck('name')->all())->not->toContain('web')
        ->and(ActivityLine::sentence(Activity::query()->where('action', 'import.failed')->sole()))->toContain('couldn’t move web from Dokploy');

    // Moving again deploys only what failed.
    Http::fake([
        '127.0.0.1:8090/*' => Http::response(['queued' => true], 202),
        'api.github.com/*' => Http::response(['sha' => MOVE_COMMIT]),
    ]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasNoErrors();
    expect(collect(movedDeploys())->pluck('service')->all())->toBe(['web'])
        ->and(Imports::moves($import->fresh())['application:app_www']['state'])->toBe(ImportItem::DEPLOYING)
        ->and(Project::query()->count())->toBe(1)
        ->and(Project::query()->sole()->nodes()->where('name', 'web')->count())->toBe(1);
});

test('a service that can’t be deployed fails on its own, and the rest still move', function () {
    [$workspace, $machine] = moveMachine(branchExists: false);
    $import = movableImport($workspace, $machine);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move");

    $moves = Imports::moves($import);
    expect($moves['application:app_store']['state'])->toBe(ImportItem::FAILED)
        ->and($moves['application:app_store']['error'])->toContain('Couldn’t find main in acme/storefront')
        ->and(collect(movedDeploys())->pluck('service')->all())->toBe(['shop-db', 'edge', 'web']);
});

test('once services move, the import keeps its machine, and long environment names fit', function () {
    [$workspace, $machine] = moveMachine();
    $import = movableImport($workspace, $machine);
    $snapshot = $import->snapshot;
    $snapshot['projects'][0]['environments'][1]['name'] = str_repeat('staging-', 8);
    $import->forceFill(['snapshot' => $snapshot])->save();
    $other = Machine::factory()->for($workspace)->create(['name' => 'new-box']);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasNoErrors();
    expect(Project::query()->sole()->environments()->pluck('name')->all())->toContain(mb_substr(str_repeat('staging-', 8), 0, 40));

    $this->actingAs($workspace->owner)->patch($workspace->url()."/imports/{$import->id}", ['machine' => $other->id])->assertSessionHasErrors('machine');
    expect($import->fresh()->machine_id)->toBe($machine->id);
});

test('moving needs an admin, a read import and a machine', function () {
    [$workspace, $machine] = moveMachine();
    $import = movableImport($workspace, $machine);
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);

    $this->actingAs($member)->post($workspace->url()."/imports/{$import->id}/move")->assertForbidden();
    $import->forceFill(['machine_id' => null])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasErrors('machine');
    $import->forceFill(['machine_id' => $machine->id, 'status' => Import::READING])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasErrors('import');

    expect(movedDeploys())->toBe([])->and(Project::query()->count())->toBe(0);
});

test('a database tried again keeps the port the apps moved with it were pointed at', function () {
    [$workspace, $machine] = moveMachine();
    DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'other-db',
        'state' => 'succeeded', 'command' => ['job' => ['type' => 'deploy', 'service' => 'other-db', 'port' => 5432]]]);
    $import = movableImport($workspace, $machine);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move");

    $first = collect(movedDeploys())->firstWhere('service', 'shop-db');
    expect($first['port'])->toBe(5433)
        ->and(collect(movedDeploys())->firstWhere('service', 'storefront')['env']['DATABASE_URL'])->toContain('@172.17.0.1:5433/');

    $db = DaemonJob::query()->findOrFail($import->items()->where('service', 'shop-db')->value('daemon_job_id'));
    $db->forceFill(['state' => 'failed', 'finished_at' => now(), 'error' => ['message' => 'pull failed']])->save();
    Imports::jobFinished($db);

    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move");
    expect(collect(movedDeploys())->firstWhere('service', 'shop-db')['port'])->toBe(5433);
});

test('a database stays off the ports Dokploy publishes and what the machine says listens', function () {
    [$workspace, $machine] = moveMachine();
    $machine->forceFill(['inventory' => ['listeners' => [['proto' => 'tcp', 'address' => '0.0.0.0', 'port' => 5433, 'exe' => '/usr/bin/something']], 'services' => []]])->save();
    $import = movableImport($workspace, $machine);
    $snapshot = $import->snapshot;
    foreach ($snapshot['projects'][0]['environments'][0]['services'] as $i => $service) {
        if ($service['kind'] === 'postgres') {
            // Dokploy's own copy of it is open on 5432.
            $snapshot['projects'][0]['environments'][0]['services'][$i]['externalPort'] = 5432;
        }
    }
    $import->forceFill(['snapshot' => $snapshot])->save();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasNoErrors();

    expect(collect(movedDeploys())->firstWhere('service', 'shop-db')['port'])->toBe(5434)
        ->and(collect(movedDeploys())->firstWhere('service', 'storefront')['env']['DATABASE_URL'])->toContain('@172.17.0.1:5434/');
});

test('a database whose port was taken is tried again on another, and the apps moved with it say so', function () {
    [$workspace, $machine] = moveMachine();
    $import = movableImport($workspace, $machine);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move");
    expect(collect(movedDeploys())->firstWhere('service', 'shop-db')['port'])->toBe(5432);

    $items = $import->items()->whereNotNull('daemon_job_id')->get()->keyBy('service');
    $store = DaemonJob::query()->findOrFail($items['storefront']->daemon_job_id);
    $store->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    Imports::jobFinished($store);
    $db = DaemonJob::query()->findOrFail($items['shop-db']->daemon_job_id);
    $db->forceFill(['state' => 'failed', 'finished_at' => now(), 'error' => ['phase' => 'start', 'message' => 'compose up failed',
        'output_tail' => ['Error response from daemon: driver failed programming external connectivity: Bind for 0.0.0.0:5432 failed: port is already allocated']]])->save();
    Imports::jobFinished($db);

    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move");

    expect(collect(movedDeploys())->firstWhere('service', 'shop-db')['port'])->toBe(5433)
        ->and(Imports::moves($import)['application:app_store'])->toMatchArray(['state' => ImportItem::DONE,
            'error' => 'shop-db is on port 5433 now, after this app moved with 5432 in its env. Change it there and deploy the app again.'])
        // An app that wasn't moved with it says nothing.
        ->and(Imports::moves($import)['application:app_www']['error'])->toBeNull();
});

test('a move stops between services when its time is up, and one move runs at a time', function () {
    [$workspace, $machine] = moveMachine();
    $import = movableImport($workspace, $machine);

    $result = app(DokployMove::class)->run($import, $workspace->owner, microtime(true) - 1);
    expect($result)->toBe(['started' => 0, 'more' => true])
        ->and(Project::query()->count())->toBe(1)
        ->and(movedDeploys())->toBe([]);

    $lock = Cache::lock("import-move:{$import->id}", 60);
    $lock->get();
    (new MoveImport($import->id, $workspace->owner_id, compose: true))->handle(app(DokployMove::class));
    expect(movedDeploys())->toBe([]);
    $lock->release();

    (new MoveImport($import->id, $workspace->owner_id, compose: true))->handle(app(DokployMove::class));
    expect(collect(movedDeploys())->pluck('service')->all())->toBe(['shop-db', 'storefront', 'edge', 'web']);
});

test('a Move while the import is already moving, or queued to, is refused and says so', function () {
    [$workspace, $machine] = moveMachine();
    $import = movableImport($workspace, $machine);
    $move = fn () => $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move");

    // An agent's run holds the import's lock.
    $running = Cache::lock("import-move:{$import->id}", 90);
    $running->get();
    $move()->assertSessionHasErrors(['import' => 'It’s already moving. Move it again once that’s done.']);
    expect(movedDeploys())->toBe([])
        ->and(Activity::query()->where('action', 'import.move')->count())->toBe(0);
    $running->release();

    // A move that's queued holds it until it runs.
    Queue::fake();
    $move()->assertSessionHasNoErrors();
    $move()->assertSessionHasErrors(['import' => 'It’s already moving. Move it again once that’s done.']);
    $queued = null;
    Queue::assertPushed(MoveImport::class, function (MoveImport $job) use (&$queued) {
        $queued = $job;

        return true;
    });
    Queue::assertPushed(MoveImport::class, 1);

    // It runs, and lets go when it's done.
    $queued->handle(app(DokployMove::class));
    expect(collect(movedDeploys())->pluck('service')->all())->toBe(['shop-db', 'storefront', 'edge', 'web']);
    $move()->assertSessionHasNoErrors();
    Queue::assertPushed(MoveImport::class, 2);
});

test('an import says it’s moving from when its move is queued until its last run ends, so the page keeps looking', function () {
    [$workspace, $machine] = moveMachine();
    $import = movableImport($workspace, $machine);
    $page = fn () => $this->actingAs($workspace->owner)->get($workspace->url()."/imports/{$import->id}")->assertOk();
    expect(Imports::present($import)['moving'])->toBeFalse();

    // Queued, with no worker on it yet: no service is deploying, but it's moving.
    Queue::fake();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasNoErrors();
    $page()->assertInertia(fn (Assert $p) => $p->where('summary.moving', true)->where('moves', []));
    expect(mcpCall($workspace, mcpKey($workspace), 'get_import', ['import' => $import->id])['data']['import']['moving'])->toBeTrue();

    // Its run is over: its services' deploys say how it's going from here.
    Queue::pushed(MoveImport::class)->sole()->handle(app(DokployMove::class));
    $page()->assertInertia(fn (Assert $p) => $p->where('summary.moving', false)->where('moves.postgres:pg_shop.state', ImportItem::DEPLOYING));
});

test('a service tried again never takes the name another service of the import moved to', function () {
    [$workspace, $machine] = moveMachine();
    // Two databases that both become "db".
    $snapshot = DokploySnapshot::make([[
        'project' => ['projectId' => 'p', 'name' => 'Shop'],
        'environments' => [['environmentId' => 'e1', 'name' => 'production'], ['environmentId' => 'e2', 'name' => 'staging']],
        'services' => [
            ['kind' => 'postgres', 'postgresId' => 'pg1', 'environmentId' => 'e1', 'name' => 'db', 'appName' => 'db-a1', 'databaseName' => 'a', 'databaseUser' => 'a', 'databasePassword' => 'pw-a'],
            ['kind' => 'postgres', 'postgresId' => 'pg2', 'environmentId' => 'e2', 'name' => 'db', 'appName' => 'db-b2', 'databaseName' => 'b', 'databaseUser' => 'b', 'databasePassword' => 'pw-b'],
        ],
    ]]);
    $import = Import::query()->forceCreate(['workspace_id' => $workspace->id, 'user_id' => $workspace->owner_id, 'machine_id' => $machine->id, 'platform' => 'dokploy', 'source' => 'api',
        'label' => 'https://dokploy.example.com', 'status' => Import::READY, 'snapshot' => $snapshot]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move");
    $items = $import->items()->whereNotNull('daemon_job_id')->get()->keyBy('key');
    expect($items['postgres:pg1']->service)->toBe('db')->and($items['postgres:pg2']->service)->toBe('db-2');

    // The first fails, the second moves; the failed one is still on the machine while it's taken off.
    $machine->forceFill(['inventory' => ['services' => [['key' => 'docker:old', 'name' => 'db', 'details' => ['compose_project' => 'serveros-db']]]]])->save();
    $first = DaemonJob::query()->findOrFail($items['postgres:pg1']->daemon_job_id);
    $first->forceFill(['state' => 'failed', 'finished_at' => now()])->save();
    Imports::jobFinished($first);
    $second = DaemonJob::query()->findOrFail($items['postgres:pg2']->daemon_job_id);
    $second->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    Imports::jobFinished($second);
    expect(DaemonJob::query()->where('kind', 'service_remove')->where('service', 'docker:old')->where('state', 'queued')->exists())->toBeTrue();

    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasNoErrors();
    expect(collect(movedDeploys())->pluck('service')->all())->toBe(['db-3'])
        ->and($items['postgres:pg2']->fresh())->service->toBe('db-2')->state->toBe(ImportItem::DONE);
});

test('moving takes what deploying does, as well as settings', function () {
    [, $machine] = moveMachine();
    $workspace = $machine->workspace;
    $workspace->forceFill(['plan' => Plan::Business, 'trial_ends_at' => null])->save();
    $import = movableImport($workspace, $machine);
    $role = WorkspaceCustomRole::query()->forceCreate(['workspace_id' => $workspace->id, 'name' => 'Settings only', 'permissions' => [WorkspacePermission::ManageSettings->value]]);
    $sam = User::factory()->create();
    $workspace->members()->attach($sam, ['role' => 'member', 'custom_role_id' => $role->id]);
    expect($workspace->fresh()->allows($sam, WorkspacePermission::ManageSettings))->toBeTrue();

    $this->actingAs($sam)->post($workspace->url()."/imports/{$import->id}/move")->assertForbidden();
    expect(movedDeploys())->toBe([]);
});

test('a machine moved to another workspace isn’t deployed onto', function () {
    [$workspace, $machine] = moveMachine();
    $import = movableImport($workspace, $machine);
    $machine->forceFill(['workspace_id' => Workspace::factory()->create()->id])->save();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")
        ->assertSessionHasErrors(['machine' => 'old-box isn’t in this workspace any more. Choose another machine to move it to.']);
    // Nor by a move already queued.
    expect(fn () => app(DokployMove::class)->run($import->fresh(), $workspace->owner))->toThrow(RuntimeException::class, 'isn’t in this workspace any more')
        ->and(movedDeploys())->toBe([])->and(Project::query()->count())->toBe(0);
});

test('an offline machine gets no projects made', function () {
    [$workspace, $machine] = moveMachine();
    $import = movableImport($workspace, $machine);
    config()->set('daemon.commands_enabled', false);

    expect(fn () => app(DokployMove::class)->run($import, $workspace->owner))->toThrow(RuntimeException::class)
        ->and(Project::query()->count())->toBe(0);
});

test('a move that stops before anything goes out says why on the import, until the next move starts', function () {
    [$workspace, $machine] = moveMachine();
    $import = movableImport($workspace, $machine);
    Queue::fake();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasNoErrors();

    // The machine goes offline before a worker picks the move up.
    $machine->forceFill(['last_seen_at' => now()->subMinutes(5)])->save();
    Queue::pushed(MoveImport::class)->sole()->handle(app(DokployMove::class));

    $offline = 'old-box is offline, so it can’t take work right now. Check the machine is on and the ServerOS daemon is running.';
    expect(Project::query()->count())->toBe(0)
        ->and(Imports::present($import->fresh()))->toMatchArray(['status' => Import::READY, 'error' => $offline, 'errorField' => Import::MOVE_FAILED]);
    $this->get($workspace->url()."/imports/{$import->id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('summary.error', $offline)->where('summary.errorField', 'move'));
    expect(mcpCall($workspace, mcpKey($workspace), 'get_import', ['import' => $import->id])['data']['import'])
        ->toMatchArray(['error' => $offline, 'errorField' => 'move']);

    // Moving again clears it.
    $machine->forceFill(['last_seen_at' => now()])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasNoErrors();
    expect($import->fresh())->error->toBeNull()->error_field->toBeNull();

    // Why reading it again failed isn't a move's to clear.
    Cache::lock("import-move:{$import->id}")->forceRelease();
    $import->forceFill(['error' => 'Dokploy said that key isn’t valid.', 'error_field' => 'api_key'])->save();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasNoErrors();
    expect($import->fresh())->error->toBe('Dokploy said that key isn’t valid.')->error_field->toBe('api_key');
});

test('a service stuck moving is settled from its deploy', function () {
    [$workspace, $machine] = moveMachine();
    $import = movableImport($workspace, $machine);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move");
    $items = $import->items()->whereNotNull('daemon_job_id')->get()->keyBy('service');

    // shop-db's deploy finished without word reaching the item; web's was stopped long ago; edge never went out.
    DaemonJob::query()->whereKey($items['shop-db']->daemon_job_id)->update(['state' => 'succeeded', 'finished_at' => now()]);
    DaemonJob::query()->whereKey($items['web']->daemon_job_id)->update(['state' => 'cancelled', 'finished_at' => now()->subHour(), 'updated_at' => now()->subHour()]);
    $edge = $items['edge']->daemon_job_id;
    $items['edge']->forceFill(['daemon_job_id' => null])->save();
    DaemonJob::query()->whereKey($edge)->delete();
    // storefront's is still running: left alone.
    ImportItem::query()->whereIn('id', $items->pluck('id'))->update(['updated_at' => now()->subMinutes(20)]);

    $this->artisan('imports:tidy')->assertSuccessful();

    $moves = Imports::moves($import);
    expect($moves['postgres:pg_shop']['state'])->toBe(ImportItem::DONE)
        ->and($moves['application:app_www']['state'])->toBe(ImportItem::FAILED)
        ->and($moves['compose:cmp_edge'])->toMatchArray(['state' => ImportItem::FAILED, 'error' => 'Its deploy didn’t start. Move it again.'])
        ->and($moves['application:app_store']['state'])->toBe(ImportItem::DEPLOYING)
        ->and(Project::query()->sole()->nodes()->pluck('name')->all())->not->toContain('edge');
});

test('a move’s deploy cancelled and retried from its job page is settled from the retry, which is never taken off', function () {
    [$workspace, $machine] = moveMachine();
    $import = movableImport($workspace, $machine);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move");
    $items = $import->items()->whereNotNull('daemon_job_id')->get()->keyBy('service');
    // web's and storefront's deploys were cancelled long ago, and each retried from its job page.
    $retried = function (string $service) use ($items, $workspace, $machine): DaemonJob {
        $cancelled = DaemonJob::query()->findOrFail($items[$service]->daemon_job_id);
        $cancelled->forceFill(['state' => 'cancelled', 'finished_at' => now()->subHour(), 'created_at' => now()->subHours(2), 'updated_at' => now()->subHour()])->save();
        $id = $this->actingAs($workspace->owner)->postJson($workspace->url()."/machines/{$machine->id}/jobs/{$cancelled->id}/retry")->assertAccepted()->json('jobId');

        return DaemonJob::query()->findOrFail($id);
    };
    $web = $retried('web');
    $store = $retried('storefront');
    expect($web->trigger)->toBeNull();
    // web's retry worked; its word found no item, since the item follows the cancelled deploy. storefront's is still going.
    $web->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    Imports::jobFinished($web);
    $machine->forceFill(['inventory' => ['services' => [
        ['key' => 'docker:web1', 'name' => 'serveros-web-1', 'details' => ['compose_project' => 'serveros-web']],
        ['key' => 'docker:store1', 'name' => 'serveros-storefront-1', 'details' => ['compose_project' => 'serveros-storefront']],
    ]]])->save();
    ImportItem::query()->whereIn('id', $items->pluck('id'))->update(['updated_at' => now()->subMinutes(20)]);

    $this->artisan('imports:tidy')->assertSuccessful();

    expect($items['web']->fresh())->state->toBe(ImportItem::DONE)->daemon_job_id->toBe($web->id)
        ->and($items['storefront']->fresh())->state->toBe(ImportItem::DEPLOYING)->daemon_job_id->toBe($store->id)
        ->and(DaemonJob::query()->where('kind', 'service_remove')->exists())->toBeFalse()
        ->and(Project::query()->sole()->nodes()->pluck('name')->all())->toContain('web', 'storefront');

    // storefront's retry fails too: it's taken off like any deploy of the move that failed, and Move tries it again under its name.
    $store->forceFill(['state' => 'failed', 'finished_at' => now(), 'error' => ['message' => 'build failed']])->save();
    Imports::jobFinished($store);
    expect($items['storefront']->fresh())->state->toBe(ImportItem::FAILED)->error->toBe('build failed')
        ->and(DaemonJob::query()->where('kind', 'service_remove')->pluck('service')->all())->toBe(['docker:store1']);
    DaemonJob::query()->where('kind', 'service_remove')->update(['state' => 'succeeded', 'finished_at' => now()]);
    expect(Imports::pinned($import->fresh())['application:app_store'] ?? null)->toBe('storefront');
});

test('a move’s retry cancelled moments ago isn’t taken off until its time is up, since it may still be running', function () {
    [$workspace, $machine] = moveMachine();
    $import = movableImport($workspace, $machine);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move");
    $item = $import->items()->where('service', 'storefront')->sole();
    // storefront's deploy was cancelled long ago and retried from its job page, and the retry was just cancelled too.
    $cancelled = DaemonJob::query()->findOrFail($item->daemon_job_id);
    $cancelled->forceFill(['state' => 'cancelled', 'finished_at' => now()->subHour(), 'created_at' => now()->subHours(2), 'updated_at' => now()->subHour()])->save();
    $id = $this->actingAs($workspace->owner)->postJson($workspace->url()."/machines/{$machine->id}/jobs/{$cancelled->id}/retry")->assertAccepted()->json('jobId');
    $retry = DaemonJob::query()->findOrFail($id);
    $retry->forceFill(['state' => 'cancelled', 'finished_at' => now(), 'error' => ['phase' => 'panel', 'stopped' => true, 'message' => DaemonJob::STOPPED_WAITING]])->save();
    $machine->forceFill(['inventory' => ['services' => [
        ['key' => 'docker:store1', 'name' => 'serveros-storefront-1', 'details' => ['compose_project' => 'serveros-storefront']],
    ]]])->save();
    ImportItem::query()->whereKey($item->id)->update(['updated_at' => now()->subMinutes(20)]);

    $this->artisan('imports:tidy')->assertSuccessful();

    expect($item->fresh())->state->toBe(ImportItem::DEPLOYING)->daemon_job_id->toBe($retry->id)
        ->and(DaemonJob::query()->where('kind', 'service_remove')->exists())->toBeFalse()
        ->and(Project::query()->sole()->nodes()->pluck('name')->all())->toContain('storefront');

    // Once its time is up, it's settled as failed and taken off like any deploy of the move that failed.
    $this->travel(DaemonJobQueue::DEPLOY_TIMEOUT_SECS + 120)->seconds();
    $this->artisan('imports:tidy')->assertSuccessful();

    expect($item->fresh())->state->toBe(ImportItem::FAILED)->daemon_job_id->toBe($retry->id)
        ->and(DaemonJob::query()->where('kind', 'service_remove')->pluck('service')->all())->toBe(['docker:store1'])
        ->and(Project::query()->sole()->nodes()->pluck('name')->all())->not->toContain('storefront');
});

test('a deploy whose worker stopped before noting it is settled from it, and trying it again keeps its name', function () {
    [$workspace, $machine] = moveMachine();
    $import = movableImport($workspace, $machine);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move");
    $items = $import->items()->whereNotNull('daemon_job_id')->get()->keyBy('service');
    // The worker stopped between sending each deploy and noting it on its item.
    $unnoted = fn (string $service) => tap(DaemonJob::query()->findOrFail($items[$service]->daemon_job_id), function (DaemonJob $job) use ($items, $service) {
        ImportItem::query()->whereKey($items[$service]->id)->update(['daemon_job_id' => null, 'updated_at' => now()->subMinutes(20)]);
        $job->forceFill(['created_at' => now()->subMinutes(19)])->save();
    });
    $web = $unnoted('web');
    $store = $unnoted('storefront');
    $db = $unnoted('shop-db');
    // web's failed, and is on the machine; storefront's is still going; shop-db's moved.
    $web->forceFill(['state' => 'failed', 'finished_at' => now(), 'error' => ['message' => 'health check failed']])->save();
    $db->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    $machine->forceFill(['inventory' => ['services' => [['key' => 'docker:web1', 'name' => 'serveros-web-1', 'details' => ['compose_project' => 'serveros-web']]]]])->save();

    $this->artisan('imports:tidy')->assertSuccessful();

    $moves = Imports::moves($import);
    expect($moves['postgres:pg_shop']['state'])->toBe(ImportItem::DONE)
        ->and($moves['application:app_store']['state'])->toBe(ImportItem::DEPLOYING)
        ->and($items['storefront']->fresh()->daemon_job_id)->toBe($store->id)
        ->and($moves['application:app_www'])->toMatchArray(['state' => ImportItem::FAILED, 'error' => 'health check failed']);
    $remove = DaemonJob::query()->where('kind', 'service_remove')->where('service', 'docker:web1')->sole();

    // Not while what it left is being taken off: that would take the new copy's data with it.
    expect(collect(Imports::preview($import->fresh())['rows'])->firstWhere('key', 'application:app_www')['target'])->toBe('web-2');

    // Once it's off, web goes back under its own name, not beside itself as web-2.
    $remove->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202), 'api.github.com/*' => Http::response(['sha' => MOVE_COMMIT])]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasNoErrors();
    expect(collect(movedDeploys())->pluck('service')->all())->toBe(['web'])
        ->and(Imports::moves($import)['application:app_www'])->toMatchArray(['state' => ImportItem::DEPLOYING, 'service' => 'web']);
});

test('an import whose every service failed isn’t kept, and a moved one forgets what it read after a month', function () {
    [$workspace, $machine] = moveMachine();
    $failed = movableImport($workspace, $machine);
    ImportItem::query()->forceCreate(['import_id' => $failed->id, 'key' => 'application:app_www', 'service' => 'web', 'state' => ImportItem::FAILED]);
    $moved = $failed->replicate();
    $moved->save();
    ImportItem::query()->forceCreate(['import_id' => $moved->id, 'key' => 'application:app_www', 'service' => 'web-2', 'state' => ImportItem::DONE]);
    Import::query()->whereKey([$failed->id, $moved->id])->update(['created_at' => now()->subDays(40)]);

    $this->artisan('imports:tidy')->assertSuccessful();

    expect(Import::query()->find($failed->id))->toBeNull()
        ->and($moved->fresh())->not->toBeNull()->snapshot->toBeNull();
});

test('an import a week old whose services are all still moving is kept', function () {
    [$workspace, $machine] = moveMachine();
    $import = movableImport($workspace, $machine);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move");
    Import::query()->whereKey($import->id)->update(['created_at' => now()->subDays(8)]);
    expect(collect(Imports::moves($import))->pluck('state')->unique()->all())->toBe([ImportItem::DEPLOYING]);

    $this->artisan('imports:tidy')->assertSuccessful();

    expect($import->fresh())->not->toBeNull()
        ->and(collect(Imports::moves($import))->pluck('state')->unique()->all())->toBe([ImportItem::DEPLOYING]);
});

test('once what it read is cleared, moving asks for it to be read again rather than starting', function () {
    [$workspace, $machine] = moveMachine();
    $import = movableImport($workspace, $machine);
    ImportItem::query()->forceCreate(['import_id' => $import->id, 'key' => 'application:app_www', 'service' => 'web', 'state' => ImportItem::DONE]);
    Import::query()->whereKey($import->id)->update(['created_at' => now()->subDays(40), 'read_at' => now()->subDays(40)]);
    $this->artisan('imports:tidy')->assertSuccessful();
    Queue::fake();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")
        ->assertSessionHasErrors(['import' => 'What it read was cleared after 30 days, since it holds every app’s secrets. Read it again, then move the rest.']);
    Queue::assertNothingPushed();

    $this->actingAs($workspace->owner)->get($workspace->url()."/imports/{$import->id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('summary.cleared', true)->where('preview', null));
});

test('a moved database’s host and port are pointed at it, but not a URL’s scheme or user', function () {
    [$workspace, $machine] = moveMachine();
    $import = movableImport($workspace, $machine);
    $snapshot = $import->snapshot;
    foreach ($snapshot['projects'][0]['environments'][0]['services'] as $i => $service) {
        if ($service['name'] === 'shop-db') {
            $snapshot['projects'][0]['environments'][0]['services'][$i]['appName'] = 'postgres';
        }
        if ($service['name'] === 'storefront') {
            $snapshot['projects'][0]['environments'][0]['services'][$i]['env'] = "DATABASE_URL=postgres://postgres:pg-secret@postgres:5432/shop\nPGHOST=postgres\nPGPORT=5432\nOTHER_PORT=5432";
        }
    }
    $import->forceFill(['snapshot' => $snapshot])->save();
    DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'other-pg',
        'state' => 'succeeded', 'finished_at' => now(), 'command' => ['job' => ['type' => 'deploy', 'service' => 'other-pg', 'port' => 5432]]]);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasNoErrors();

    $db = collect(movedDeploys())->firstWhere('service', 'shop-db');
    $app = collect(movedDeploys())->firstWhere('service', 'storefront');
    expect($db['port'])->toBe(5433)
        ->and($app['env'])->toMatchArray([
            'DATABASE_URL' => 'postgres://postgres:pg-secret@172.17.0.1:5433/shop',
            'PGHOST' => '172.17.0.1',
            'PGPORT' => '5433',
            // Not beside its host, so not the database's.
            'OTHER_PORT' => '5432',
        ]);
});

test('a service stuck moving isn’t settled from someone’s own deploy of a service with its name', function () {
    [$workspace, $machine] = moveMachine();
    $import = movableImport($workspace, $machine);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move");
    $web = $import->items()->where('service', 'web')->sole();
    expect(DaemonJob::query()->findOrFail($web->daemon_job_id)->trigger)->toBe("import:{$import->id}");

    // web's deploy never went out; then someone deployed a web of their own on the machine, which failed.
    DaemonJob::query()->whereKey($web->daemon_job_id)->delete();
    ImportItem::query()->whereKey($web->id)->update(['daemon_job_id' => null, 'updated_at' => now()->subMinutes(20)]);
    $colleague = User::factory()->create();
    $theirs = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $colleague->id, 'kind' => 'deploy', 'service' => 'web',
        'command' => ['job' => ['type' => 'deploy', 'service' => 'web']], 'state' => 'failed', 'finished_at' => now(),
        'error' => ['message' => 'health check failed'], 'created_at' => now()->subMinutes(10),
    ]);
    $machine->forceFill(['inventory' => ['services' => [['key' => 'docker:web1', 'name' => 'serveros-web-1', 'details' => ['compose_project' => 'serveros-web']]]]])->save();

    $this->artisan('imports:tidy')->assertSuccessful();

    expect($web->fresh())->daemon_job_id->toBeNull()
        ->state->toBe(ImportItem::FAILED)
        ->error->toBe('Its deploy didn’t start. Move it again.')
        ->and(DaemonJob::query()->where('kind', 'service_remove')->exists())->toBeFalse()
        ->and($theirs->fresh()->state)->toBe('failed');
});

test('a Compose file that publishes ports or names its containers says so, and one with nothing to take out is sent as it was', function () {
    [$workspace, $machine] = moveMachine();
    $import = movableImport($workspace, $machine);
    $file = "services:\n  web:\n    image: nginx:1.27-alpine\n    container_name: shop-web\n    ports:\n      - \"8080:80\"\n    environment:\n      SINCE: 2024-01-01\n";
    $snapshot = $import->snapshot;
    foreach ($snapshot['projects'][0]['environments'][0]['services'] as $i => $service) {
        if ($service['kind'] === 'compose') {
            $snapshot['projects'][0]['environments'][0]['services'][$i]['composeFile'] = $file;
        }
    }
    $import->forceFill(['snapshot' => $snapshot])->save();

    $row = collect(Imports::preview($import)['rows'])->firstWhere('key', 'compose:cmp_edge');
    expect(collect($row['notes'])->pluck('text')->all())->toContain('Its Compose file publishes ports on the machine or names its containers, which Dokploy’s copy is still using, so it may not start until Dokploy’s copy stops.');

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move");
    expect(collect(movedDeploys())->firstWhere('service', 'edge')['files']['compose.yaml'])->toBe($file);
});

/** The import's Compose service, with another Compose file. */
function withCompose(Import $import, string $file): Import
{
    $snapshot = $import->snapshot;
    foreach ($snapshot['projects'][0]['environments'][0]['services'] as $i => $service) {
        if ($service['kind'] === 'compose') {
            $snapshot['projects'][0]['environments'][0]['services'][$i]['composeFile'] = $file;
        }
    }
    $import->forceFill(['snapshot' => $snapshot])->save();

    return $import;
}

test('a Compose app on data Dokploy’s copy also uses waits, and isn’t deployed', function (string $file, string $what) {
    [$workspace, $machine] = moveMachine();
    $import = withCompose(movableImport($workspace, $machine), $file);

    $row = collect(Imports::preview($import)['rows'])->firstWhere('key', 'compose:cmp_edge');
    expect($row['state'])->toBe('input')
        ->and($row['notes'][0])->toBe(['tone' => 'input', 'text' => "Its Compose file uses {$what}, which Dokploy’s copy also uses, and two copies on the same files can corrupt them. Give it volumes of its own in Dokploy, then read it again."]);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasNoErrors();
    expect(collect(movedDeploys())->pluck('service')->all())->toBe(['shop-db', 'storefront', 'web'])
        ->and(Imports::moves($import))->not->toHaveKey('compose:cmp_edge');
})->with([
    'a host path' => ["services:\n  db:\n    image: postgres:16\n    volumes:\n      - /srv/pg:/var/lib/postgresql/data\n", '/srv/pg'],
    'a host path, long form' => ["services:\n  db:\n    image: postgres:16\n    volumes:\n      - type: bind\n        source: /srv/pg\n        target: /var/lib/postgresql/data\n", '/srv/pg'],
    'a path from a variable' => ["services:\n  db:\n    image: postgres:16\n    volumes:\n      - \${DATA_DIR}:/var/lib/postgresql/data\n", '${DATA_DIR}'],
    'an external volume' => ["services:\n  db:\n    image: postgres:16\n    volumes:\n      - pg:/var/lib/postgresql/data\nvolumes:\n  pg:\n    external: true\n", 'pg'],
    'a named volume' => ["services:\n  db:\n    image: postgres:16\n    volumes:\n      - pg:/var/lib/postgresql/data\nvolumes:\n  pg:\n    name: shop-pg\n", 'pg'],
    'a volume bound to a host path' => ["services:\n  db:\n    image: postgres:16\n    volumes:\n      - pg:/var/lib/postgresql/data\nvolumes:\n  pg:\n    driver: local\n    driver_opts:\n      type: none\n      o: bind\n      device: /srv/pg\n", 'pg'],
    'a volume on NFS' => ["services:\n  db:\n    image: postgres:16\n    volumes:\n      - type: volume\n        source: pg\n        target: /var/lib/postgresql/data\nvolumes:\n  pg:\n    driver_opts:\n      type: nfs\n      o: addr=10.0.0.5,rw\n      device: ':/exports/pg'\n", 'pg'],
    'a volume from another driver' => ["services:\n  db:\n    image: postgres:16\n    volumes:\n      - pg:/var/lib/postgresql/data\nvolumes:\n  pg:\n    driver: rexray/ebs\n", 'pg'],
    'another container’s volumes' => ["services:\n  db:\n    image: postgres:16\n    volumes_from:\n      - container:shop-pg-1:ro\n", 'volumes_from: container:shop-pg-1'],
    'another service’s volumes' => ["services:\n  db:\n    image: postgres:16\n  backup:\n    image: alpine\n    volumes_from:\n      - db\n", 'volumes_from: db'],
]);

test('a Compose app that keeps files in its Compose folder waits, since every deploy empties that folder', function (string $file, string $paths) {
    [$workspace, $machine] = moveMachine();
    $import = withCompose(movableImport($workspace, $machine), $file);

    $row = collect(Imports::preview($import)['rows'])->firstWhere('key', 'compose:cmp_edge');
    expect($row['state'])->toBe('input')
        ->and($row['notes'][0])->toBe(['tone' => 'input', 'text' => "Its Compose file keeps files in {$paths}, in the folder ServerOS empties on every deploy. Give it a named volume in Dokploy, then read it again."]);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasNoErrors();
    expect(collect(movedDeploys())->pluck('service')->all())->toBe(['shop-db', 'storefront', 'web'])
        ->and(Imports::moves($import))->not->toHaveKey('compose:cmp_edge');
})->with([
    'a folder next to the file' => ["services:\n  db:\n    image: postgres:16\n    volumes:\n      - ./data:/var/lib/postgresql/data\n", './data'],
    'a folder by its name, long form' => ["services:\n  db:\n    image: postgres:16\n    volumes:\n      - type: bind\n        source: data\n        target: /var/lib/postgresql/data\n", 'data'],
    'a path that climbs back in' => ["services:\n  db:\n    image: postgres:16\n    volumes:\n      - ./a/../b:/srv/b\n      - ../compose/c:/srv/c\n", './a/../b, ../compose/c'],
    'the folder itself' => ["services:\n  web:\n    image: nginx:1.27-alpine\n    volumes:\n      - .:/usr/share/nginx/html\n", '.'],
]);

test('a Compose app that mounts a folder above its own waits, since other apps keep theirs there', function (string $file, string $paths) {
    [$workspace, $machine] = moveMachine();
    $import = withCompose(movableImport($workspace, $machine), $file);

    $row = collect(Imports::preview($import)['rows'])->firstWhere('key', 'compose:cmp_edge');
    expect($row['state'])->toBe('input')
        ->and($row['notes'][0])->toBe(['tone' => 'input', 'text' => "Its Compose file mounts {$paths}, outside its own folder on the machine, where other apps keep their files. Give it a named volume in Dokploy, then read it again."]);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasNoErrors();
    expect(Imports::moves($import))->not->toHaveKey('compose:cmp_edge');
})->with([
    'two levels up' => ["services:\n  db:\n    image: postgres:16\n    volumes:\n      - ../../shared:/srv/shared\n", '../../shared'],
    'another app’s files' => ["services:\n  db:\n    image: postgres:16\n    volumes:\n      - type: bind\n        source: ../files/../../storefront/files/x\n        target: /srv/x\n", '../files/../../storefront/files/x'],
]);

test('a Compose app that can control the machine isn’t deployed, and says to check it first', function (string $file) {
    [$workspace, $machine] = moveMachine();
    $import = withCompose(movableImport($workspace, $machine), $file);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasNoErrors();

    $moves = Imports::moves($import);
    expect($moves['compose:cmp_edge']['state'])->toBe(ImportItem::FAILED)
        ->and($moves['compose:cmp_edge']['error'])->toBe('Its Compose file can control the machine (the Docker socket or privileged), so deploy it yourself after checking it.')
        ->and(collect(movedDeploys())->pluck('service')->all())->toBe(['shop-db', 'storefront', 'web']);
})->with([
    'privileged' => ["services:\n  agent:\n    image: alpine\n    privileged: true\n"],
    'privileged, written as yes' => ["services:\n  agent:\n    image: alpine\n    privileged: 'yes'\n"],
    'the Docker socket' => ["services:\n  agent:\n    image: docker:27-cli\n    environment:\n      DOCKER_HOST: unix:///var/run/docker.sock\n"],
    'another runtime’s socket' => ["services:\n  agent:\n    image: alpine\n    environment:\n      CONTAINER_HOST: unix:///run/podman/podman.sock\n"],
]);

test('a Compose app with volumes and folders of its own moves, and says they start empty', function () {
    [$workspace, $machine] = moveMachine();
    // The daemon runs it from /var/lib/serveros/apps/edge/compose: ../files and ../../edge/… are edge's own, and last.
    $file = "services:\n  db:\n    image: postgres:16\n    volumes:\n      - pg:/var/lib/postgresql/data\n      - ../files/conf:/etc/conf\n      - type: bind\n        source: ../../edge/uploads\n        target: /srv/uploads\n      - /tmp/scratch\nvolumes:\n  pg:\n    driver: local\n";
    $import = withCompose(movableImport($workspace, $machine), $file);

    $row = collect(Imports::preview($import)['rows'])->firstWhere('key', 'compose:cmp_edge');
    expect($row['state'])->toBe('ready')
        ->and($row['notes'])->toContain(['tone' => 'warn', 'text' => 'Its volumes start empty here. Their files stay with Dokploy’s copy.'])
        ->and($row['notes'])->toContain(['tone' => 'warn', 'text' => 'Its folder ../files/conf starts empty here. Dokploy’s copy keeps its files.'])
        ->and($row['notes'])->toContain(['tone' => 'warn', 'text' => 'Its folder ../../edge/uploads starts empty here. Dokploy’s copy keeps its files.']);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move");
    expect(collect(movedDeploys())->firstWhere('service', 'edge')['files']['compose.yaml'])->toBe($file);
});

test('an app’s bind mounts and files are said not to come along, and its volumes to start empty', function () {
    [$workspace, $machine] = moveMachine();
    $import = movableImport($workspace, $machine);
    $snapshot = $import->snapshot;
    foreach ($snapshot['projects'][0]['environments'][1]['services'] as $i => $service) {
        if ($service['name'] === 'web') {
            $snapshot['projects'][0]['environments'][1]['services'][$i]['mounts'] = [
                ['type' => 'bind', 'name' => null, 'hostPath' => '/srv/web/uploads', 'filePath' => null, 'content' => null, 'mountPath' => '/usr/share/nginx/html/uploads'],
                ['type' => 'file', 'name' => null, 'hostPath' => null, 'filePath' => 'nginx.conf', 'content' => 'server {}', 'mountPath' => '/etc/nginx/conf.d/default.conf'],
                ['type' => 'volume', 'name' => 'web-cache', 'hostPath' => null, 'filePath' => null, 'content' => null, 'mountPath' => '/var/cache/nginx'],
            ];
        }
    }
    $import->forceFill(['snapshot' => $snapshot])->save();

    $row = collect(Imports::preview($import)['rows'])->firstWhere('key', 'application:app_www');
    expect($row['state'])->toBe('ready')
        ->and($row['notes'])->toBe([
            ['tone' => 'warn', 'text' => 'Its bind mount of /srv/web/uploads at /usr/share/nginx/html/uploads doesn’t come along, so it starts without those files.'],
            ['tone' => 'warn', 'text' => 'Its file at /etc/nginx/conf.d/default.conf doesn’t come along. Add it again after it moves.'],
            ['tone' => 'warn', 'text' => 'Its volume at /var/cache/nginx starts empty here. Its files stay with Dokploy’s copy.'],
        ]);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move");
    expect(collect(movedDeploys())->firstWhere('service', 'web')['volumes'])->toBe([['name' => 'var-cache-nginx', 'path' => '/var/cache/nginx']]);
});

test('an app’s volumes at folders with the same name get names of their own, the same each time it moves', function () {
    [$workspace, $machine] = moveMachine();
    $import = movableImport($workspace, $machine);
    $long = '/srv/'.str_repeat('very-long-folder/', 5).'cache';
    $mounts = fn (array $paths) => array_map(fn (string $path) => ['type' => 'volume', 'name' => 'web-'.md5($path), 'hostPath' => null, 'filePath' => null, 'content' => null, 'mountPath' => $path], $paths);
    $withMounts = function (array $paths) use ($import, $mounts) {
        $snapshot = $import->fresh()->snapshot;
        foreach ($snapshot['projects'][0]['environments'][1]['services'] as $i => $service) {
            if ($service['name'] === 'web') {
                $snapshot['projects'][0]['environments'][1]['services'][$i]['mounts'] = $mounts($paths);
            }
        }
        $import->forceFill(['snapshot' => $snapshot])->save();
    };
    $withMounts(['/app/cache', '/var/cache', '/App/Cache', '/app-cache', $long]);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move");
    expect(Imports::moves($import)['application:app_www'])->toMatchArray(['state' => ImportItem::DEPLOYING, 'error' => null]);
    $first = collect(collect(movedDeploys())->firstWhere('service', 'web')['volumes'])->pluck('name', 'path')->all();
    expect(array_slice($first, 0, 2))->toBe(['/app/cache' => 'app-cache', '/var/cache' => 'var-cache'])
        ->and(array_unique($first))->toHaveCount(5)
        ->and(collect($first)->every(fn (string $name) => preg_match('/^[a-z0-9][a-z0-9_.-]{0,62}$/', $name) === 1))->toBeTrue()
        ->and($first['/App/Cache'])->toStartWith('app-cache-')
        ->and($first['/app-cache'])->toStartWith('app-cache-');

    // It fails, and Dokploy gains another volume and lists them in another order: each keeps its name when it moves again.
    $job = DaemonJob::query()->findOrFail($import->items()->where('service', 'web')->sole()->daemon_job_id);
    $job->forceFill(['state' => 'failed', 'finished_at' => now()])->save();
    Imports::jobFinished($job);
    $withMounts(['/srv/cache', $long, '/app-cache', '/App/Cache', '/var/cache', '/app/cache']);
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasNoErrors();

    $again = collect(collect(movedDeploys())->firstWhere('service', 'web')['volumes'])->pluck('name', 'path')->all();
    expect(array_intersect_key($again, $first))->toEqual($first)
        ->and($again['/srv/cache'])->toBe('srv-cache');
});

test('the preview says a moved app shares what’s outside the machine with Dokploy’s copy', function () {
    [$workspace, $machine] = moveMachine();
    $import = movableImport($workspace, $machine);
    $line = 'A moved app runs next to Dokploy’s copy with the same env, so both copies use anything outside the machine at once: a managed database, a queue, S3, scheduled jobs, mail.';

    $this->actingAs($workspace->owner)->get($workspace->url()."/imports/{$import->id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('preview.warnings', fn ($warnings) => collect($warnings)->contains($line)));

    // Databases alone are new ones here, so there's nothing outside for two copies to share.
    $snapshot = $import->snapshot;
    $snapshot['projects'][0]['environments'] = array_map(fn (array $environment) => [...$environment,
        'services' => array_values(array_filter($environment['services'], fn (array $service) => $service['kind'] === 'postgres'))], $snapshot['projects'][0]['environments']);
    $import->forceFill(['snapshot' => $snapshot])->save();
    expect(Imports::preview($import)['warnings'])->not->toContain($line);
});

test('moving from the page may deploy Compose apps on every run, and a run that may not leaves them and says why', function () {
    [$workspace, $machine] = moveMachine();
    $import = movableImport($workspace, $machine);
    Queue::fake();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasNoErrors();
    Queue::assertPushed(MoveImport::class, fn (MoveImport $job) => $job->compose === true);

    app(DokployMove::class)->run($import, $workspace->owner);
    expect(collect(movedDeploys())->pluck('service')->all())->toBe(['shop-db', 'storefront', 'web'])
        ->and(Imports::moves($import)['compose:cmp_edge'])->toMatchArray(['state' => ImportItem::FAILED, 'service' => 'edge',
            'error' => 'Moving a Compose app takes a connection allowed to run commands. Move it from the import page.'])
        ->and(Project::query()->sole()->nodes()->pluck('name')->all())->not->toContain('edge');

    // A run that may tries it again.
    app(DokployMove::class)->run($import->fresh(), $workspace->owner, compose: true);
    expect(collect(movedDeploys())->pluck('service')->all())->toBe(['shop-db', 'storefront', 'web', 'edge'])
        ->and(Imports::moves($import)['compose:cmp_edge']['state'])->toBe(ImportItem::DEPLOYING);
});

/** The import with its database in a second project, read after the app's that uses it. */
function withDatabaseInLaterProject(Import $import): Import
{
    $snapshot = $import->snapshot;
    $services = $snapshot['projects'][0]['environments'][0]['services'];
    $database = collect($services)->firstWhere('kind', 'postgres');
    $snapshot['projects'][0]['environments'][0]['services'] = array_values(array_filter($services, fn (array $service) => $service['kind'] !== 'postgres'));
    $snapshot['projects'][] = ['id' => 'prj_data', 'name' => 'Data', 'env' => '', 'tags' => [],
        'environments' => [['id' => 'env_data', 'name' => 'production', 'env' => '', 'services' => [$database]]]];
    $import->forceFill(['snapshot' => $snapshot])->save();

    return $import;
}

test('an app is pointed at a database in a project read after its own, and the database goes out first', function () {
    [$workspace, $machine] = moveMachine();
    DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'kind' => 'deploy', 'service' => 'other-db',
        'state' => 'succeeded', 'command' => ['job' => ['type' => 'deploy', 'service' => 'other-db', 'port' => 5432]]]);
    $import = withDatabaseInLaterProject(movableImport($workspace, $machine));

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasNoErrors();

    $deploys = collect(movedDeploys())->keyBy('service');
    expect($deploys->keys()->all())->toBe(['shop-db', 'storefront', 'edge', 'web'])
        ->and($deploys['shop-db']['port'])->toBe(5433)
        ->and($deploys['storefront']['env'])->toMatchArray([
            'DATABASE_URL' => 'postgres://shop:pg-secret@172.17.0.1:5433/shop',
            'DB_HOST' => '172.17.0.1',
        ])
        ->and(Project::query()->where('name', 'Data')->sole()->nodes()->pluck('name')->all())->toBe(['shop-db']);
});

test('an app moved before its database says its env still names Dokploy’s once the database moves', function () {
    [$workspace, $machine] = moveMachine();
    $import = movableImport($workspace, $machine);
    // The database waits on a Dokploy server that isn't joined yet.
    $snapshot = $import->snapshot;
    $snapshot['servers'] = [['id' => 'srv_db', 'name' => 'db-box', 'ip' => '198.51.100.9']];
    foreach ($snapshot['projects'][0]['environments'][0]['services'] as $i => $service) {
        if ($service['kind'] === 'postgres') {
            $snapshot['projects'][0]['environments'][0]['services'][$i]['server'] = 'srv_db';
        }
    }
    $import->forceFill(['snapshot' => $snapshot])->save();

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasNoErrors();
    expect(collect(movedDeploys())->pluck('service')->all())->toBe(['storefront', 'edge', 'web'])
        ->and(collect(movedDeploys())->firstWhere('service', 'storefront')['env']['DB_HOST'])->toBe('shop-db-k2j8x1');
    $store = DaemonJob::query()->findOrFail($import->items()->where('service', 'storefront')->value('daemon_job_id'));
    $store->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    Imports::jobFinished($store);

    // Its server is joined now, so it moves on the next run.
    Machine::factory()->for($workspace)->create(['name' => 'db-box', 'ip_address' => '198.51.100.9']);
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasNoErrors();

    $moves = Imports::moves($import);
    expect(collect(movedDeploys())->pluck('service')->all())->toBe(['shop-db'])
        ->and($moves['application:app_store'])->toMatchArray(['state' => ImportItem::DONE,
            'error' => 'shop-db moved after this app, so its env still names Dokploy’s shop-db-k2j8x1. Point it at 172.17.0.1:5432 and deploy the app again.'])
        // An app that doesn't use it says nothing.
        ->and($moves['application:app_www']['error'])->toBeNull();
});

test('a database whose deploy doesn’t go out leaves the apps after it on Dokploy’s name, and they say so once it moves', function () {
    [$workspace, $machine] = moveMachine();
    $import = movableImport($workspace, $machine);
    // The gateway turns down the database's deploy, so it never goes out.
    Http::swap(new HttpFactory);
    Http::fake([
        '127.0.0.1:8090/*' => fn (GatewayRequest $request) => str_contains($request->body(), '"service":"shop-db"')
            ? Http::response(['error' => 'busy'], 500) : Http::response(['queued' => true], 202),
        'api.github.com/*' => Http::response(['sha' => MOVE_COMMIT]),
    ]);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasNoErrors();
    expect(Imports::moves($import)['postgres:pg_shop']['state'])->toBe(ImportItem::FAILED)
        ->and(collect(movedDeploys())->firstWhere('service', 'storefront')['env']['DB_HOST'])->toBe('shop-db-k2j8x1');

    Http::swap(new HttpFactory);
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202), 'api.github.com/*' => Http::response(['sha' => MOVE_COMMIT])]);
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasNoErrors();
    $port = collect(movedDeploys())->firstWhere('service', 'shop-db')['port'] ?? null;
    expect(collect(movedDeploys())->pluck('service')->all())->toBe(['shop-db'])
        ->and(Imports::moves($import)['application:app_store']['error'])
        ->toBe("shop-db moved after this app, so its env still names Dokploy’s shop-db-k2j8x1. Point it at 172.17.0.1:{$port} and deploy the app again.");
});

/** The import with its database as $kind, on Dokploy's image $image. */
function withDatabaseImage(Import $import, string $kind, string $image): Import
{
    $snapshot = $import->snapshot;
    foreach ($snapshot['projects'][0]['environments'][0]['services'] as $i => $service) {
        if ($service['kind'] === 'postgres') {
            $snapshot['projects'][0]['environments'][0]['services'][$i] = [...$service, 'kind' => $kind, 'image' => $image];
        }
    }
    $import->forceFill(['snapshot' => $snapshot])->save();

    return $import;
}

test('a database is made on Dokploy’s version of its engine’s official image', function (string $kind, string $image, string $runs, string $volume) {
    [$workspace, $machine] = moveMachine();
    $import = withDatabaseImage(movableImport($workspace, $machine), $kind, $image);

    $row = collect(Imports::preview($import)['rows'])->firstWhere('key', "{$kind}:pg_shop");
    expect($row['state'])->toBe('ready');

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasNoErrors();
    $compose = collect(movedDeploys())->firstWhere('service', 'shop-db')['files']['compose.yaml'];
    expect($compose)->toContain("image: {$runs}\n")
        ->toContain("- {$volume}\n");
})->with([
    'PostgreSQL' => ['postgres', 'postgres:16', 'postgres:16', 'data:/var/lib/postgresql/data'],
    'PostgreSQL on Alpine' => ['postgres', 'postgres:15-alpine', 'postgres:15-alpine', 'data:/var/lib/postgresql/data'],
    'PostgreSQL by its full name' => ['postgres', 'docker.io/library/postgres:14.11', 'postgres:14.11', 'data:/var/lib/postgresql/data'],
    'PostgreSQL 18' => ['postgres', 'postgres:18', 'postgres:18', 'data:/var/lib/postgresql'],
    'MySQL' => ['mysql', 'mysql:8.0', 'mysql:8.0', 'data:/var/lib/mysql'],
    'MariaDB' => ['mariadb', 'mariadb:10.11', 'mariadb:10.11', 'data:/var/lib/mysql'],
    'MongoDB' => ['mongo', 'mongo:7', 'mongo:7', 'data:/data/db'],
    'Redis' => ['redis', 'redis:7', 'redis:7', 'data:/data'],
]);

test('a database on an image that isn’t its engine’s official one waits, names the image, and isn’t made', function (string $kind, string $image, string $engine) {
    [$workspace, $machine] = moveMachine();
    $import = withDatabaseImage(movableImport($workspace, $machine), $kind, $image);

    $row = collect(Imports::preview($import)['rows'])->firstWhere('key', "{$kind}:pg_shop");
    expect($row['state'])->toBe('input')
        ->and($row['notes'][0])->toBe(['tone' => 'input', 'text' => "It runs {$image}, not the official {$engine} image ServerOS uses, so its data might not load here. Move it yourself, or use the official image in Dokploy and read it again."]);

    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasNoErrors();
    expect(collect(movedDeploys())->pluck('service')->all())->not->toContain('shop-db')
        ->and(Imports::moves($import))->not->toHaveKey("{$kind}:pg_shop");
})->with([
    'pgvector' => ['postgres', 'pgvector/pgvector:pg16', 'PostgreSQL'],
    'PostGIS' => ['postgres', 'postgis/postgis:16-3.4', 'PostgreSQL'],
    'Timescale' => ['postgres', 'timescale/timescaledb:latest-pg16', 'PostgreSQL'],
    'a private registry' => ['postgres', 'registry.example.com/postgres:16', 'PostgreSQL'],
    'pinned to a digest' => ['postgres', 'postgres:16@sha256:'.str_repeat('a', 64), 'PostgreSQL'],
    'another engine' => ['mysql', 'mariadb:11', 'MySQL'],
    'Bitnami' => ['redis', 'bitnami/redis:7.2', 'Redis'],
]);

/** @return array{0: Workspace, 1: Machine, 2: Import, 3: User} someone who may change settings but not machines, and the rest */
function settingsOnlyImport(): array
{
    [, $machine] = moveMachine();
    $workspace = $machine->workspace;
    $workspace->forceFill(['plan' => Plan::Business, 'trial_ends_at' => null])->save();
    $import = movableImport($workspace, $machine);
    $role = WorkspaceCustomRole::query()->forceCreate(['workspace_id' => $workspace->id, 'name' => 'Settings only', 'permissions' => [WorkspacePermission::ManageSettings->value]]);
    $sam = User::factory()->create();
    $workspace->members()->attach($sam, ['role' => 'member', 'custom_role_id' => $role->id]);

    return [$workspace, $machine, $import, $sam];
}

test('an import isn’t read again, or sent to another machine, while it moves', function () {
    [$workspace, , $import, $sam] = settingsOnlyImport();
    $other = Machine::factory()->for($workspace)->create();
    Queue::fake();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasNoErrors();

    $this->actingAs($sam)->post($workspace->url()."/imports/{$import->id}/read", ['api_key' => 'theirs'])
        ->assertSessionHasErrors(['import' => 'It’s still moving. Wait for it to finish, then read it again.']);
    $this->actingAs($sam)->patch($workspace->url()."/imports/{$import->id}", ['machine' => $other->id])
        ->assertSessionHasErrors(['machine' => 'It’s still moving. Wait for it to finish, then change it.']);
    expect(mcpCall($workspace, mcpKey($workspace), 'import_from_dokploy', ['import' => $import->id, 'api_key' => 'theirs']))
        ->toMatchArray(['error' => true, 'data' => ['error' => 'That import is still moving. Follow it with get_import, then read it again once that’s done.']])
        ->and($import->fresh()->status)->toBe(Import::READY)
        ->and($import->fresh()->machine_id)->toBe($import->machine_id);
    Queue::assertNotPushed(ReadImport::class);
});

test('a move stops when what it read or its machine changed after it was started', function (Closure $change) {
    [$workspace, , $import] = settingsOnlyImport();
    Queue::fake();
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasNoErrors();
    // Its lock ran out in a long queue, so the change got past the page.
    Cache::flush();
    $change($import, $workspace);

    Queue::pushed(MoveImport::class)->sole()->handle(app(DokployMove::class));

    expect(movedDeploys())->toBe([])
        ->and($import->fresh()->error)->toBe('What it read or its machine changed after the move started. Check what would move, then move it again.')
        ->and($import->fresh()->error_field)->toBe(Import::MOVE_FAILED);
    Queue::assertPushed(MoveImport::class, 1);

    // Started again by someone who may, it moves what's there now.
    $this->actingAs($workspace->owner)->post($workspace->url()."/imports/{$import->id}/move")->assertSessionHasNoErrors();
    Queue::pushed(MoveImport::class)->last()->handle(app(DokployMove::class));
    expect(movedDeploys())->not->toBe([]);
})->with([
    'read again' => [fn (Import $import) => $import->fresh()->forceFill(['snapshot' => [...$import->snapshot, 'version' => 'v9'], 'read_at' => now()])->save()],
    'another machine' => [function (Import $import, Workspace $workspace) {
        $other = Machine::factory()->for($workspace)->create(['name' => 'other-box', 'ip_address' => '203.0.113.8']);
        $other->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => '0.1.1-pre.53', 'facts' => $import->machine->facts])->save();
        $import->fresh()->forceFill(['machine_id' => $other->id])->save();
    }],
]);

test('a run of a move that stopped partway leaves the import as it was started, so the next run goes on', function () {
    [$workspace, , $import] = settingsOnlyImport();
    Queue::fake();
    MoveImport::start($import, $workspace->owner, compose: true);
    $started = Queue::pushed(MoveImport::class)->sole()->revision;
    Cache::flush();

    $import = $import->fresh();
    expect(app(DokployMove::class)->run($import, $workspace->owner, microtime(true) - 1)['more'])->toBeTrue();
    MoveImport::start($import, $workspace->owner, compose: true);

    $next = Queue::pushed(MoveImport::class)->last();
    expect($next->revision)->toBe($started)->not->toBeNull();
    $next->handle(app(DokployMove::class));
    expect(collect(movedDeploys())->pluck('service')->all())->toBe(['shop-db', 'storefront', 'edge', 'web']);
});
