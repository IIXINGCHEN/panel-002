<?php

use App\Enums\Plan;
use App\Models\Activity;
use App\Models\AppRemote;
use App\Models\DaemonJob;
use App\Models\Integration;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\AppDatabase;
use App\Support\Deploys\AppNodes;
use App\Support\Deploys\BuildSettings;
use App\Support\Deploys\DeployHooks;
use App\Support\Deploys\DeployOnPush;
use App\Support\Integrations\IntegrationFailed;
use App\Support\Integrations\OpenBao\OpenBaoClient;
use App\Support\Integrations\OpenBao\OpenBaoProvider;
use App\Support\Integrations\OpenBao\SecretReferences;
use App\Support\Integrations\OpenBao\SecretRotation;
use App\Support\Monitors\HostResolver;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Promise\Create;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeOpenBao;

/** When the fake OpenBao's tokens run out: its creation_time, 2026-12-06T09:00:00.123456789Z, plus the 180 seconds asked for. */
const SECRETS_EXPIRE = 1796547780;

beforeEach(function () {
    Sleep::fake();
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');

    app()->instance(HostResolver::class, new class extends HostResolver
    {
        protected function addresses(string $host): array
        {
            return ['93.184.215.14'];
        }
    });
});

/** A fake OpenBao holding one secret with a value that must never reach the panel, and the gateway. */
function secretsBao(): FakeOpenBao
{
    $bao = FakeOpenBao::install();
    $bao->secrets = ['secret/data/shop' => ['DB_PASSWORD' => 'value-the-panel-never-sees', 'stripe' => 'sk_value-the-panel-never-sees']];
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);

    return $bao;
}

/** @param  array<string, string>  $credentials */
function secretsAccount(Workspace $workspace, array $credentials = [], string $mount = 'secret', int $kv = 2): Integration
{
    $credentials = ['url' => 'https://bao.example.com:8200', 'secret' => FakeOpenBao::TOKEN, 'mount' => $mount, 'namespace' => '', ...$credentials];

    return Integration::query()->create([
        'workspace_id' => $workspace->id,
        'provider' => 'openbao',
        'label' => 'bao.example.com',
        'fingerprint' => Integration::fingerprintOf('openbao', $credentials),
        'credentials' => $credentials,
        'meta' => ['address' => $credentials['url'], 'mount' => $mount, 'kv' => $kv, 'namespace' => $credentials['namespace'] === '' ? null : $credentials['namespace'], 'auth' => isset($credentials['role_id']) ? 'approle' : 'token'],
        'status' => Integration::CONNECTED,
    ]);
}

/** A machine whose daemon said in its hello whether deploys can carry `secrets`. */
function secretsMachine(Workspace $workspace, bool $deploySecrets = true): Machine
{
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => '0.2.0', 'deploy_secrets' => $deploySecrets])->save();

    return $machine;
}

/**
 * @param  array<string, string>  $env
 * @param  array<string, mixed>  $more  the rest of the job, like its build
 */
function secretsDeploy(Machine $machine, array $env, array $more = []): DaemonJob
{
    return app(DaemonJobQueue::class)->deploy($machine, $machine->workspace->owner, [
        'type' => 'deploy', 'service' => 'shop', 'repo' => 'https://example.com/acme/shop.git', 'commit' => str_repeat('a', 40), 'env' => $env, ...$more,
    ]);
}

/** @return list<array<string, mixed>> the jobs the gateway was handed */
function secretsSent(): array
{
    return collect(Http::recorded())
        ->map(fn (array $pair) => $pair[0])
        ->filter(fn (HttpRequest $request) => str_ends_with($request->url(), '/commands'))
        ->map(fn (HttpRequest $request) => json_decode($request->body(), true)['command']['job'])
        ->values()
        ->all();
}

test('on a version 2 mount a reference with data/ in front is the secret as written, and one without it gets data/ added', function () {
    $bao = secretsBao();
    $bao->secrets = [
        'secret/data/x' => ['KEY' => 'the-secret-x'],
        'secret/data/data/x' => ['KEY' => 'the-secret-data-x'],
    ];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $machine = secretsMachine($workspace);

    // secret/x and secret/data/x are the secret x. Only secret/data/data/x reaches the secret named data/x.
    secretsDeploy($machine, ['A' => 'bao://secret/x#KEY', 'B' => 'bao://secret/data/x#KEY', 'C' => 'bao://secret/data/data/x#KEY']);

    [$sent] = secretsSent();
    expect($bao->called())->toBe(['GET secret/metadata/x', 'GET secret/data/x', 'GET secret/metadata/data/x', 'GET secret/data/data/x'])
        ->and(array_column($sent['secrets']['wraps'], 'env'))->toBe([['A' => 'KEY', 'B' => 'KEY'], ['C' => 'KEY']]);
});

test('a setting that points at a secret is sent as a one-time token, and neither the value nor the token is kept', function () {
    $bao = secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $machine = secretsMachine($workspace);

    $job = secretsDeploy($machine, [
        'APP_ENV' => 'production',
        'DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD',
        'STRIPE_KEY' => 'bao://secret/data/shop#stripe',
    ]);

    [$sent] = secretsSent();
    expect($sent['env'])->toBe(['APP_ENV' => 'production'])
        ->and($sent['secrets'])->toBe([
            'address' => 'https://bao.example.com:8200',
            'kv' => 2,
            'wraps' => [['token' => 's.wrap-1', 'expires_at' => SECRETS_EXPIRE, 'env' => ['DB_PASSWORD' => 'DB_PASSWORD', 'STRIPE_KEY' => 'stripe']]],
        ])
        // The secret's version, then one wrapped read for it, with the account's token.
        ->and($bao->called())->toBe(['GET secret/metadata/shop', 'GET secret/data/shop'])
        ->and($bao->calls[1])->toMatchArray(['token' => FakeOpenBao::TOKEN, 'wrap' => (string) SecretReferences::WRAP_TTL, 'query' => ''])
        ->and($bao->wrapped)->toHaveCount(1);

    // The job keeps the references, as written. Nothing kept holds a token or a value.
    $kept = json_encode([DaemonJob::query()->get()->map->toArray(), Activity::query()->pluck('meta')]);
    expect($job->fresh()->command['job']['env']['DB_PASSWORD'])->toBe('bao://secret/shop#DB_PASSWORD')
        ->and($job->fresh()->command['job'])->not->toHaveKey('secrets')
        ->and($kept)->not->toContain('s.wrap-1')->not->toContain('value-the-panel-never-sees');
    // And no answer from OpenBao carried a value: every read was asked for wrapped.
    expect(collect($bao->calls)->where('path', 'secret/data/shop')->pluck('wrap')->all())->toBe([(string) SecretReferences::WRAP_TTL]);
});

test('every hand-off is in the activity log by app, machine and secret, and on the account’s page', function () {
    secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $provider = new OpenBaoProvider;

    expect($provider->usage($account))->toBe(['No app reads its settings from it yet. Point one at a secret, like bao://secret/shop#DB_PASSWORD.']);

    $job = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD', 'STRIPE_KEY' => 'bao://secret/shop#stripe']);

    $read = Activity::query()->where('action', 'secret.read')->sole();
    expect($read)->subject->toBe('shop')->machine_id->toBe($machine->id)->user_id->toBe($workspace->owner->id)
        ->and($read->meta)->toMatchArray(['integration' => $account->id, 'account' => 'bao.example.com', 'secrets' => ['secret/shop'], 'settings' => ['DB_PASSWORD', 'STRIPE_KEY'], 'job' => $job->id])
        ->and(ActivityLine::describe($read, true))->toMatchArray([
            'verb' => 'sent one-time tokens for secrets to',
            'subject' => 'shop',
            'after' => 'DB_PASSWORD, STRIPE_KEY from secret/shop (OpenBao at bao.example.com)',
        ])
        ->and($provider->usage($account)[0])->toBe('1 app read its settings from it in the last 30 days.')
        ->and($provider->usage($account)[1])->toStartWith('Last: shop on web-1, ');
});

test('the account’s page counts apps by machine and name, with an app’s copies on other machines as that app', function () {
    secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $env = ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD'];
    $web = secretsMachine($workspace);
    $other = secretsMachine($workspace);
    $other->forceFill(['name' => 'web-2'])->save();

    // Two apps that are both called shop, on two machines.
    secretsDeploy($web, $env);
    secretsDeploy($other, $env);
    expect((new OpenBaoProvider)->usage($account)[0])->toBe('2 apps read their settings from it in the last 30 days.');

    // The first one's copies on a third machine are still that app.
    $node = secretsMachine($workspace);
    $node->forceFill(['name' => 'web-3'])->save();
    AppRemote::query()->create(['machine_id' => $web->id, 'service' => 'shop', 'node_machine_id' => $node->id]);
    app(DaemonJobQueue::class)->deploy($node, $workspace->owner, ['type' => 'deploy', 'service' => 'shop', 'repo' => 'https://example.com/acme/shop.git', 'commit' => str_repeat('a', 40), 'env' => $env], trigger: AppNodes::TRIGGER);

    expect(Activity::query()->where('action', 'secret.read')->count())->toBe(3)
        ->and((new OpenBaoProvider)->usage($account))->sequence(
            fn ($line) => $line->toBe('2 apps read their settings from it in the last 30 days.'),
            fn ($line) => $line->toStartWith('Last: shop on web-3, '),
        );
});

test('a read says what started the deploy: a push held until the one before it finished, a deploy hook, or a retry that keeps the cause', function () {
    secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $queue = app(DaemonJobQueue::class);
    $env = ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD'];

    // A push deploy runs as whoever turned deploying on push on, so the person alone doesn't say why.
    $first = secretsDeploy($machine, $env, ['commit' => str_repeat('b', 40)]);
    $machine->forceFill(['app_settings' => ['shop' => ['deploy_on_push' => true]]])->save();
    $pushes = app(DeployOnPush::class);
    // As GitLab's webhook asks, with its own test for the repository: the deploy before it is still running, so it waits.
    expect($pushes->handle([$workspace->id], 'acme/shop', 'main', str_repeat('c', 40), fn (?string $url) => $url === 'https://example.com/acme/shop.git'))->toBe(['started' => 1, 'skipped' => 0]);
    $held = DaemonJob::query()->where('held', true)->sole();
    expect(Activity::query()->where('action', 'secret.read')->count())->toBe(1);
    $first->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    $queue->release($held->refresh());
    $held->refresh()->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    // What DeployHooks asks for a push GitLab sent to the app's deploy hook.
    expect($pushes->deployCommit($machine, 'shop', str_repeat('d', 40), 'main', DeployHooks::GENERIC.':gitlab')['started'])->toBeTrue();
    expect($queue->retry($held->refresh(), $workspace->owner)->trigger)->toBe('push');

    $reads = Activity::query()->where('action', 'secret.read')->orderBy('id')->get();
    expect($reads)->toHaveCount(4)
        ->and($reads->every(fn (Activity $read) => $read->user_id === $workspace->owner->id))->toBeTrue()
        ->and($reads->map(fn (Activity $read) => array_intersect_key($read->meta, array_flip(['trigger', 'held', 'retry'])))->all())->toBe([
            [],
            ['held' => true, 'trigger' => 'push'],
            ['trigger' => 'hook:gitlab'],
            ['retry' => true, 'trigger' => 'push'],
        ])
        ->and($reads->map(fn (Activity $read) => ActivityLine::describe($read, true)['after'])->all())->toBe([
            'DB_PASSWORD from secret/shop (OpenBao at bao.example.com)',
            'DB_PASSWORD from secret/shop (OpenBao at bao.example.com), after a push to its repository, once the deploy before it finished',
            'DB_PASSWORD from secret/shop (OpenBao at bao.example.com), from a GitLab push to its deploy hook',
            'DB_PASSWORD from secret/shop (OpenBao at bao.example.com), for a deploy sent again, after a push to its repository',
        ])
        // The deploy's own line says the same, from the same words.
        ->and(Activity::query()->where('action', 'service.deploy')->orderBy('id')->get()->map(fn (Activity $deploy) => ActivityLine::describe($deploy, true)['after'])->all())
        ->toBe([null, 'after a push to its repository', 'from a GitLab push to its deploy hook', 'after a push to its repository']);
});

test('the hand-off is newer than the deploy’s own line, sent now, again or by a retry', function () {
    secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $env = ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD'];

    $job = secretsDeploy($machine, $env);
    app(DaemonJobQueue::class)->retry($job->refresh(), $workspace->owner);
    // Sent once a transaction commits, as a request's own deploys are.
    DaemonJobQueue::afterCommit(fn () => secretsDeploy($machine, $env));

    $actions = Activity::query()->whereIn('action', ['service.deploy', 'secret.read'])->orderBy('id')->pluck('action')->all();
    expect($actions)->toBe(['service.deploy', 'secret.read', 'service.deploy', 'secret.read', 'service.deploy', 'secret.read']);
});

test('a line names a few settings and secrets, then how many more, in the log and in its export', function () {
    $names = array_map(fn (int $n) => "SETTING_{$n}", range(1, 12));
    $read = (new Activity)->forceFill(['action' => 'secret.read', 'subject' => 'shop', 'meta' => ['account' => 'bao.example.com', 'secrets' => ['secret/a', 'secret/b'], 'settings' => $names]]);
    $few = (new Activity)->forceFill(['action' => 'secret.read', 'subject' => 'shop', 'meta' => ['secrets' => ['secret/a'], 'settings' => array_slice($names, 0, 5)]]);
    $token = fn (string $action, array $meta = []) => (new Activity)->forceFill(['action' => $action, 'subject' => 'shop', 'meta' => ['host' => 'bao.example.com', 'settings' => $names, ...$meta]]);

    expect(ActivityLine::describe($read, true)['after'])->toBe('SETTING_1, SETTING_2, SETTING_3, SETTING_4, SETTING_5 and 7 more from secret/a, secret/b (OpenBao at bao.example.com)')
        ->and(ActivityLine::describe($few, true)['after'])->toBe('SETTING_1, SETTING_2, SETTING_3, SETTING_4, SETTING_5 from secret/a');
    foreach ([$token('secret.token_used'), $token('secret.token_invalid'), $token('secret.token_mismatch', ['path' => 'secret/data/shop', 'reason' => 'other_path'])] as $entry) {
        expect(ActivityLine::describe($entry, true)['after'])->toStartWith('(SETTING_1, SETTING_2, SETTING_3, SETTING_4, SETTING_5 and 7 more from OpenBao at bao.example.com): ');
    }

    app()->setLocale('de');
    expect(ActivityLine::describe($read, true)['after'])->toContain('SETTING_5 und 7 weitere');
});

test('a held push released by someone else’s cancel is recorded apart from that request', function () {
    secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $machine->forceFill(['app_settings' => ['shop' => ['deploy_on_push' => true]]])->save();
    $first = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD'], ['commit' => str_repeat('b', 40)]);
    app(DeployOnPush::class)->handle([$workspace->id], 'acme/shop', 'main', str_repeat('c', 40), fn (?string $url) => $url === 'https://example.com/acme/shop.git');
    $held = DaemonJob::query()->where('held', true)->sole();
    Activity::query()->where('action', 'secret.read')->delete();

    // The push runs as the workspace owner, who cancels the deploy before it from their browser.
    $this->actingAs($workspace->owner)->withHeader('User-Agent', 'Owner browser')
        ->postJson(route('workspace.machines.jobs.abandon', [$workspace, $machine, $first]))->assertOk();

    $read = Activity::query()->where('action', 'secret.read')->sole();
    expect($held->refresh()->held)->toBeFalse()
        ->and($read->user_id)->toBe($workspace->owner->id)
        ->and($read->meta)->toMatchArray(['held' => true, 'trigger' => 'push', 'job' => $held->id])->not->toHaveKeys(['via', 'client', 'call'])
        ->and($read->source)->toBe('system')
        ->and([$read->ip, $read->user_agent, $read->request_id])->toBe([null, null, null])
        ->and($read->impersonation_session_id)->toBeNull();
});

test('a read for a copy on another machine, an import or another trigger says so', function (string $trigger, string $cause) {
    $read = (new Activity)->forceFill(['action' => 'secret.read', 'subject' => 'shop', 'meta' => ['account' => 'bao.example.com', 'secrets' => ['secret/shop'], 'settings' => ['DB_PASSWORD'], 'trigger' => $trigger]]);

    expect(ActivityLine::describe($read, true)['after'])->toBe('DB_PASSWORD from secret/shop (OpenBao at bao.example.com), '.$cause);
})->with([
    'a copy' => [AppNodes::TRIGGER, 'as a copy kept in step with its app'],
    'an import' => ['import:12', 'while moving it from another panel'],
    'a push' => [DeployOnPush::TRIGGER, 'after a push to its repository'],
    'a deploy hook' => [DeployHooks::GENERIC, 'from its deploy hook'],
    'anything else' => ['something_new', 'after something new'],
]);

test('an account still at an http address isn’t asked, and keeps what was seen before', function () {
    $bao = secretsBao();
    $bao->versions = ['secret/metadata/shop' => 3];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    // AppRole: its sign-in is a request, which OpenBaoClient refuses at an http address.
    $account = secretsAccount($workspace, ['role_id' => FakeOpenBao::ROLE_ID, 'secret' => FakeOpenBao::SECRET_ID, 'auth_mount' => 'approle']);
    $machine = secretsMachine($workspace);
    $job = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $job->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    SecretRotation::deployed($job);
    $bao->versions['secret/metadata/shop'] = 4;
    $this->artisan('secrets:check')->assertSuccessful();

    // Saved at http:// before OpenBao was https only, and not moved yet: nothing can sign in to it.
    $account->forceFill(['credentials' => [...$account->credentials, 'url' => 'http://bao.example.com:8200'], 'meta' => [...$account->meta, 'address' => 'http://bao.example.com:8200']])->save();
    $bao->calls = [];
    $bao->versions['secret/metadata/shop'] = 5;
    $this->artisan('secrets:check')
        ->expectsOutput('checked 1 OpenBao accounts, 1 apps with a newer secret')
        ->doesntExpectOutputToContain('couldn’t check')
        ->assertSuccessful();
    // Said once two checks in a row couldn't ask, like any secret that can't be checked.
    expect(Activity::query()->where('action', 'secret.unchecked')->exists())->toBeFalse();
    $this->artisan('secrets:check')->assertSuccessful();

    expect($bao->calls)->toBe([])
        ->and($account->refresh()->setting('apps')[$machine->id.':shop']['newer'])->toBe(['secret/shop' => 4])
        ->and(Activity::query()->where('action', 'secret.changed')->count())->toBe(1);

    // Its secrets are said as unchecked, saying why.
    $said = Activity::query()->where('action', 'secret.unchecked')->sole();
    expect($said->meta)->toMatchArray(['integration' => $account->id, 'secrets' => ['secret/shop'], 'http' => true])
        ->and(ActivityLine::describe($said, true)['after'])->toBe('(secret/shop). Its address uses http, so nothing signs in to it, and a change to them isn’t noticed until it’s moved to https.');
});

test('a check that can’t sign in says why by its reason, never in OpenBao’s words', function () {
    $bao = secretsBao();
    $bao->versions = ['secret/metadata/shop' => 3];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace, ['role_id' => FakeOpenBao::ROLE_ID, 'secret' => FakeOpenBao::SECRET_ID, 'auth_mount' => 'approle']);
    $machine = secretsMachine($workspace);
    $job = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $job->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    SecretRotation::deployed($job);

    // A 400 with OpenBao's own words, which can echo back what it was sent.
    $bao->loginRefused = 'source address not allowed for fake-secret-id-echo';
    $this->artisan('secrets:check')
        ->expectsOutputToContain('bao.example.com: couldn’t check its secrets (credentials)')
        ->doesntExpectOutputToContain('fake-secret-id-echo')
        ->assertSuccessful();
});

test('a secret that changes after a deploy is noticed once per new version, and deploying again clears it', function () {
    $bao = secretsBao();
    $bao->versions = ['secret/metadata/shop' => 3];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $deploy = function () use ($machine): DaemonJob {
        $job = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
        $job->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
        SecretRotation::deployed($job);

        return $job;
    };

    $first = $deploy();
    expect(Activity::query()->where('action', 'secret.read')->sole()->meta['versions'])->toBe(['secret/shop' => 3])
        ->and($account->refresh()->setting('apps'))->toBe([$machine->id.':shop' => ['machine' => $machine->id, 'service' => 'shop', 'job' => $first->id, 'versions' => ['secret/shop' => 3], 'newer' => []]]);

    // Nothing changed: nothing to say.
    $this->artisan('secrets:check')->assertSuccessful();
    expect(Activity::query()->where('action', 'secret.changed')->exists())->toBeFalse()
        ->and(SecretRotation::waiting($account->refresh()))->toBe([]);

    // A new version in OpenBao: said once, however often it's checked.
    $bao->versions['secret/metadata/shop'] = 4;
    $this->artisan('secrets:check')->assertSuccessful();
    $this->artisan('secrets:check')->assertSuccessful();
    $changed = Activity::query()->where('action', 'secret.changed')->sole();
    expect($changed)->subject->toBe('shop')->machine_id->toBe($machine->id)->user_id->toBeNull()
        ->and($changed->meta)->toMatchArray(['integration' => $account->id, 'secrets' => ['secret/shop']])
        ->and(ActivityLine::describe($changed, true))->toMatchArray([
            'verb' => 'noticed a secret changed in OpenBao for',
            'subject' => 'shop',
            'after' => '(secret/shop). Deploy it again to pick it up.',
            'tone' => 'warn',
        ])
        ->and($account->refresh()->setting('apps')[$machine->id.':shop']['newer'])->toBe(['secret/shop' => 4])
        ->and(SecretRotation::waiting($account))->toBe([['service' => 'shop', 'machine' => 'web-1', 'secrets' => ['secret/shop']]])
        ->and((new OpenBaoProvider)->usage($account)[0])->toBe('shop on web-1 was deployed with an older version of secret/shop. Deploy it again to pick up the change.')
        // Only version numbers were asked for: no read of the secret without a wrap.
        ->and(collect($bao->calls)->where('path', 'secret/data/shop')->pluck('wrap')->unique()->all())->toBe([(string) SecretReferences::WRAP_TTL])
        // The read is pinned to the version noted, and the token was made at the path without the query.
        ->and(collect($bao->calls)->where('path', 'secret/data/shop')->pluck('query')->all())->toBe(['version=3'])
        ->and($bao->wrapped[0]['path'])->toBe('secret/data/shop');

    // Another new version before it was deployed again: said again, once.
    $bao->versions['secret/metadata/shop'] = 5;
    $this->artisan('secrets:check')->assertSuccessful();
    $this->artisan('secrets:check')->assertSuccessful();
    expect(Activity::query()->where('action', 'secret.changed')->count())->toBe(2)
        ->and($account->refresh()->setting('apps')[$machine->id.':shop']['newer'])->toBe(['secret/shop' => 5]);

    $deploy();
    expect(SecretRotation::waiting($account->refresh()))->toBe([])
        ->and($account->setting('apps')[$machine->id.':shop']['versions'])->toBe(['secret/shop' => 5]);
});

test('a deploy that reports finished before the gateway has answered still keeps its versions', function () {
    $bao = FakeOpenBao::install();
    $bao->secrets = ['secret/data/shop' => ['DB_PASSWORD' => 'fake-db-password']];
    $bao->versions = ['secret/metadata/shop' => 3];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $reported = false;
    // The daemon's report that the job is done lands while the gateway's answer to the dispatch is still on its way.
    Http::fake(['127.0.0.1:8090/*' => function (HttpRequest $request) use ($machine, &$reported) {
        if (str_ends_with($request->url(), '/commands')) {
            $reported = true;
            test()->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', ['envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => [
                'job_id' => $request->data()['id'], 'state' => 'succeeded',
            ]]]], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
        }

        return Http::response(['queued' => true], 202);
    }]);

    $job = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);

    expect($reported)->toBeTrue()
        ->and($job->refresh()->state)->toBe('succeeded')
        ->and($account->refresh()->setting('apps'))->toBe([$machine->id.':shop' => ['machine' => $machine->id, 'service' => 'shop', 'job' => $job->id, 'versions' => ['secret/shop' => 3], 'newer' => []]]);
});

test('a deploy the machine reported on is kept, with its read and versions, when the gateway’s answer is lost', function (string $reported, string $state, ?array $kept) {
    $bao = FakeOpenBao::install();
    $bao->secrets = ['secret/data/shop' => ['DB_PASSWORD' => 'fake-db-password']];
    $bao->versions = ['secret/metadata/shop' => 3];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    // The machine took the job and reported on it, then the gateway's answer to the dispatch never arrives.
    Http::fake(['127.0.0.1:8090/*' => function (HttpRequest $request) use ($machine, $reported) {
        if (! str_ends_with($request->url(), '/commands')) {
            return Http::response(['ok' => true]);
        }
        test()->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', ['envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => [
            'job_id' => $request->data()['id'], 'state' => $reported,
        ]]]], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();

        return Http::failedConnection('cURL error 28: Operation timed out after 5001 milliseconds');
    }]);

    $job = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);

    expect($job->refresh()->state)->toBe($state)
        ->and(Activity::query()->where('action', 'secret.read')->sole()->meta['job'])->toBe($job->id)
        ->and($account->refresh()->setting('apps')[$machine->id.':shop']['versions'] ?? null)->toBe($kept);
})->with([
    'done' => ['succeeded', 'succeeded', ['secret/shop' => 3]],
    'only accepted, as the daemon says before it starts' => ['accepted', 'queued', null],
]);

/** A /commands request that ends with the transfer error $class, as Guzzle reports it. */
function gatewayFails(string $class, string $message): Closure
{
    return fn (HttpRequest $request) => Create::rejectionFor(new $class($message, $request->toPsrRequest()));
}

test('a deploy that may have reached the gateway stays queued with its read, and the machine’s later report keeps its versions', function (string $class, string $message) {
    $bao = FakeOpenBao::install();
    [$bao->secrets, $bao->versions] = [['secret/data/shop' => ['DB_PASSWORD' => 'fake-db-password']], ['secret/metadata/shop' => 3]];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    // The request could have gone out, then the gateway's answer never comes and the machine hasn't said anything yet.
    Http::fake(['127.0.0.1:8090/*/control' => Http::response(['ok' => true]), '127.0.0.1:8090/*/commands' => gatewayFails($class, $message)]);

    $job = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $read = Activity::query()->where('action', 'secret.read')->sole();
    expect($job->refresh()->state)->toBe('queued')
        ->and($job->log)->toContain('The gateway didn’t answer, so it isn’t known yet whether the machine got the job.')
        ->and($read->meta)->toMatchArray(['job' => $job->id, 'unconfirmed' => true])
        ->and(ActivityLine::describe($read, true)['after'])->toEndWith('though the gateway didn’t confirm it took the job');

    $this->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', ['envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => [
        'job_id' => $job->id, 'state' => 'succeeded',
    ]]]], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
    expect($job->refresh()->state)->toBe('succeeded')
        ->and($account->refresh()->setting('apps')[$machine->id.':shop']['versions'])->toBe(['secret/shop' => 3]);
})->with([
    'no answer in time' => [NetworkTimeoutException::class, 'cURL error 28: Operation timed out after 5001 milliseconds with 0 bytes received'],
    'closed after reading the request' => [NetworkException::class, 'cURL error 52: Empty reply from server'],
    'reset after sending' => [NetworkException::class, 'cURL error 56: Recv failure: Connection reset by peer'],
]);

test('a deploy whose request couldn’t go out is still refused, since the machine never got it', function (string $class, string $message) {
    FakeOpenBao::install()->secrets = ['secret/data/shop' => ['DB_PASSWORD' => 'fake-db-password']];
    Http::fake(['127.0.0.1:8090/*/control' => Http::response(['ok' => true]), '127.0.0.1:8090/*/commands' => gatewayFails($class, $message)]);
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $machine = secretsMachine($workspace);

    expect(fn () => secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']))->toThrow(RuntimeException::class, 'The daemon gateway is unreachable.')
        ->and(DaemonJob::query()->sole()->state)->toBe('refused')
        ->and(Activity::query()->where('action', 'secret.read')->exists())->toBeFalse();
})->with([
    'no such host' => [ConnectException::class, 'cURL error 6: Could not resolve host: gateway'],
    'connection refused' => [ConnectException::class, 'cURL error 7: Failed to connect to 127.0.0.1 port 8090'],
    'TLS handshake' => [ConnectException::class, 'cURL error 35: SSL connect error'],
    'no connection in time' => [ConnectTimeoutException::class, 'cURL error 28: Connection timed out after 5001 milliseconds'],
]);

test('a gateway that redirects the job is never followed, and the job is refused for the answer it gave', function () {
    FakeOpenBao::install()->secrets = ['secret/data/shop' => ['DB_PASSWORD' => 'fake-db-password']];
    // The gateway read the job and answered 307; the place it points to can't be reached.
    Http::fake([
        '127.0.0.1:8090/*/control' => Http::response(['ok' => true]),
        '127.0.0.1:8090/*/commands' => Http::response('', 307, ['Location' => 'http://127.0.0.1:8090/moved']),
        '127.0.0.1:8090/moved' => Http::failedConnection('cURL error 7: Failed to connect to 127.0.0.1 port 8090'),
    ]);
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $machine = secretsMachine($workspace);

    expect(fn () => secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']))->toThrow(RuntimeException::class, 'The gateway could not queue the deploy job.')
        ->and(collect(Http::recorded())->filter(fn (array $pair) => str_ends_with($pair[0]->url(), '/moved')))->toBeEmpty()
        ->and(DaemonJob::query()->sole()->state)->toBe('refused');
});

test('a deploy whose versions can’t be kept is still reported as finished, and the rest of the report runs', function () {
    secretsBao()->versions = ['secret/metadata/shop' => 3];
    Exceptions::fake();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $job = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);

    // Keeping the versions fails, like a lock that timed out.
    Integration::retrieved(fn () => throw new RuntimeException('Lock wait timeout exceeded.'));
    $this->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', ['envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => [
        'job_id' => $job->id, 'state' => 'succeeded', 'result' => ['pre_deploy_snapshots' => [['service' => 'shop', 'snapshot' => 'snap-1']]],
    ]]]], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
    Integration::flushEventListeners();

    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Lock wait timeout exceeded.');
    expect($job->refresh()->state)->toBe('succeeded')
        ->and($machine->backups()->where('daemon_job_id', $job->id)->sole()->snapshot)->toBe('snap-1')
        ->and($account->refresh()->setting('apps'))->toBeEmpty();
});

test('a secret named data/x is watched at its own metadata, not the one of the secret x', function () {
    $bao = secretsBao();
    $bao->secrets = ['secret/data/x' => ['KEY' => 'the-secret-x'], 'secret/data/data/x' => ['KEY' => 'the-secret-data-x']];
    $bao->versions = ['secret/metadata/x' => 1, 'secret/metadata/data/x' => 7];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $job = secretsDeploy($machine, ['A' => 'bao://secret/data/data/x#KEY']);
    $job->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    SecretRotation::deployed($job);

    // Kept as it's written, so it reads back as the secret data/x and not x.
    expect($account->refresh()->setting('apps')[$machine->id.':shop']['versions'])->toBe(['secret/data/data/x' => 7]);

    // Only the secret x changed: nothing to say about data/x.
    $bao->versions['secret/metadata/x'] = 2;
    $this->artisan('secrets:check')->assertSuccessful();
    expect(Activity::query()->where('action', 'secret.changed')->exists())->toBeFalse()
        ->and(SecretRotation::waiting($account->refresh()))->toBe([]);

    $bao->versions['secret/metadata/data/x'] = 8;
    $this->artisan('secrets:check')->assertSuccessful();
    expect(Activity::query()->where('action', 'secret.changed')->sole()->meta['secrets'])->toBe(['secret/data/data/x'])
        ->and($account->refresh()->setting('apps')[$machine->id.':shop']['newer'])->toBe(['secret/data/data/x' => 8]);
});

test('a secret deleted and made again is noticed, though its versions start at 1 again', function () {
    $bao = secretsBao();
    $bao->versions = ['secret/metadata/shop' => 5];
    $bao->created = ['secret/metadata/shop' => '2026-12-01T10:00:00Z'];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $deploy = fn (): DaemonJob => tap(secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']), function (DaemonJob $job) {
        $job->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
        SecretRotation::deployed($job);
    });
    $deploy();
    expect($account->refresh()->setting('apps')[$machine->id.':shop']['created'])->toBe(['secret/shop' => '2026-12-01T10:00:00Z']);

    $bao->versions['secret/metadata/shop'] = 1;
    $bao->created['secret/metadata/shop'] = '2026-12-02T10:00:00Z';
    $this->artisan('secrets:check')->assertSuccessful();
    $this->artisan('secrets:check')->assertSuccessful();
    expect(Activity::query()->where('action', 'secret.changed')->sole()->meta['secrets'])->toBe(['secret/shop'])
        ->and(SecretRotation::waiting($account->refresh()))->toBe([['service' => 'shop', 'machine' => 'web-1', 'secrets' => ['secret/shop']]]);

    // Deployed with the new one: nothing waiting.
    $deploy();
    expect(SecretRotation::waiting($account->refresh()))->toBe([])
        ->and($account->setting('apps')[$machine->id.':shop'])->toMatchArray(['versions' => ['secret/shop' => 1], 'created' => ['secret/shop' => '2026-12-02T10:00:00Z']]);
});

test('creation times are compared as times, not as text', function (string $kept, string $now, bool $changed) {
    $bao = secretsBao();
    $bao->versions = ['secret/metadata/shop' => 5];
    $bao->created = ['secret/metadata/shop' => $kept];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $job = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $job->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    SecretRotation::deployed($job);

    $bao->versions['secret/metadata/shop'] = $changed ? 1 : 5;
    $bao->created['secret/metadata/shop'] = $now;
    $this->artisan('secrets:check')->assertSuccessful();

    expect(Activity::query()->where('action', 'secret.changed')->exists())->toBe($changed)
        ->and(SecretRotation::waiting($account->refresh()) !== [])->toBe($changed);
})->with([
    // The same moment written another way is the same secret, though the text differs.
    'the same moment, another offset' => ['2026-12-01T10:00:00Z', '2026-12-01T11:00:00+01:00', false],
    'the same moment, more fractional digits' => ['2026-12-01T10:00:00.5Z', '2026-12-01T10:00:00.500000000Z', false],
    // Made again later, though as text it sorts first.
    'made again later, sorting first as text' => ['2026-12-01T10:00:00.9+01:00', '2026-12-01T09:30:00.1Z', true],
]);

test('a secret whose newest version can’t be read is said once, saying why, not as a change, and watched again once it can', function (Closure $remove, Closure $restore, string $reason, string $why) {
    $bao = secretsBao();
    $bao->versions = ['secret/metadata/shop' => 3];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $job = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $job->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    SecretRotation::deployed($job);

    $remove($bao);
    $this->artisan('secrets:check')->assertSuccessful();
    $this->artisan('secrets:check')->assertSuccessful();
    $said = Activity::query()->where('action', 'secret.unreadable')->sole();
    expect($said->meta)->toMatchArray(['secrets' => ['secret/shop'], 'reason' => $reason])
        ->and(ActivityLine::describe($said, true))->toMatchArray([
            'verb' => 'noticed a secret can’t be read in OpenBao for',
            'after' => '(secret/shop). '.$why,
            'tone' => 'warn',
        ])
        ->and(Activity::query()->where('action', 'secret.changed')->exists())->toBeFalse()
        ->and(SecretRotation::waiting($account->refresh()))->toBe([]);

    // Readable again at the version deployed: nothing more to say.
    $restore($bao);
    $this->artisan('secrets:check')->assertSuccessful();
    expect($account->refresh()->setting('apps')[$machine->id.':shop'])->not->toHaveKey('gone')
        ->and(Activity::query()->whereIn('action', ['secret.unreadable', 'secret.changed'])->count())->toBe(1);
})->with([
    'deleted' => [fn (FakeOpenBao $bao) => $bao->deleted['secret/metadata/shop'] = '2026-12-01T10:00:00Z', fn (FakeOpenBao $bao) => $bao->deleted = [], 'deleted', 'Its newest version was deleted, so deploying it again fails until there is one to read.'],
    'destroyed' => [fn (FakeOpenBao $bao) => $bao->destroyed = ['secret/metadata/shop'], fn (FakeOpenBao $bao) => $bao->destroyed = [], 'destroyed', 'Its newest version was destroyed, so deploying it again fails until there is a newer one.'],
    'deleted, then destroyed' => [fn (FakeOpenBao $bao) => [$bao->deleted['secret/metadata/shop'], $bao->destroyed] = ['2026-12-01T10:00:00Z', ['secret/metadata/shop']], fn (FakeOpenBao $bao) => [$bao->deleted, $bao->destroyed] = [[], []], 'destroyed', 'Its newest version was destroyed, so deploying it again fails until there is a newer one.'],
    'no such secret' => [fn (FakeOpenBao $bao) => $bao->versions = [], fn (FakeOpenBao $bao) => $bao->versions = ['secret/metadata/shop' => 3], 'missing', 'The secret no longer exists, so deploying it again fails until it’s made again.'],
    'metadata with no version' => [fn (FakeOpenBao $bao) => $bao->versions['secret/metadata/shop'] = 0, fn (FakeOpenBao $bao) => $bao->versions['secret/metadata/shop'] = 3, 'missing', 'The secret no longer exists, so deploying it again fails until it’s made again.'],
]);

test('an entry from before it said why reads as a deleted version', function () {
    $said = (new Activity)->forceFill(['action' => 'secret.unreadable', 'subject' => 'shop', 'meta' => ['account' => 'bao.example.com', 'secrets' => ['secret/shop']]]);

    expect(ActivityLine::describe($said, true)['after'])->toBe('(secret/shop). Its newest version was deleted, so deploying it again fails until there is one to read.');
});

test('secrets of one app that can’t be read for different reasons get an entry for each reason', function () {
    $bao = secretsBao();
    $bao->secrets['secret/data/mail'] = ['KEY' => 'value-the-panel-never-sees'];
    $bao->versions = ['secret/metadata/shop' => 3, 'secret/metadata/mail' => 2];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $job = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD', 'MAIL_KEY' => 'bao://secret/mail#KEY']);
    $job->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    SecretRotation::deployed($job);

    $bao->destroyed = ['secret/metadata/shop'];
    unset($bao->versions['secret/metadata/mail']);
    $this->artisan('secrets:check')->assertSuccessful();

    expect(Activity::query()->where('action', 'secret.unreadable')->orderBy('id')->get()->map(fn (Activity $said) => [$said->meta['reason'], $said->meta['secrets']])->all())
        ->toBe([['destroyed', ['secret/shop']], ['missing', ['secret/mail']]]);
});

test('a version said as deleted that is then destroyed gets a second entry, saying so, and nothing more after that', function () {
    $bao = secretsBao();
    $bao->versions = ['secret/metadata/shop' => 3];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $job = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $job->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    SecretRotation::deployed($job);
    $said = fn () => Activity::query()->where('action', 'secret.unreadable')->orderBy('id')->get()->map(fn (Activity $entry) => [$entry->meta['reason'], $entry->meta['secrets']])->all();

    $bao->deleted['secret/metadata/shop'] = '2026-12-01T10:00:00Z';
    $this->artisan('secrets:check')->assertSuccessful();
    expect($said())->toBe([['deleted', ['secret/shop']]]);

    // The same version 3, now destroyed.
    $bao->destroyed = ['secret/metadata/shop'];
    $this->artisan('secrets:check')->assertSuccessful();
    expect($said())->toBe([['deleted', ['secret/shop']], ['destroyed', ['secret/shop']]]);

    $this->artisan('secrets:check')->assertSuccessful();
    expect($said())->toHaveCount(2)
        ->and($account->refresh()->setting('apps')[$machine->id.':shop']['gone'])->toBe(['secret/shop' => ['version' => 3, 'reason' => 'destroyed']]);
});

test('a version kept as unreadable before the reason was kept takes the reason without a second entry, and a new version is said', function () {
    $bao = secretsBao();
    $bao->versions = ['secret/metadata/shop' => 3];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $job = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $job->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    SecretRotation::deployed($job);
    // What an earlier release kept: the version only, said already.
    $key = $machine->id.':shop';
    $apps = $account->refresh()->setting('apps');
    $apps[$key]['gone'] = ['secret/shop' => 3];
    $account->forceFill(['settings' => [...$account->settings, 'apps' => $apps]])->save();

    $bao->destroyed = ['secret/metadata/shop'];
    $this->artisan('secrets:check')->assertSuccessful();
    expect(Activity::query()->where('action', 'secret.unreadable')->exists())->toBeFalse()
        ->and($account->refresh()->setting('apps')[$key]['gone'])->toBe(['secret/shop' => ['version' => 3, 'reason' => 'destroyed']]);

    $bao->versions['secret/metadata/shop'] = 4;
    $this->artisan('secrets:check')->assertSuccessful();
    expect(Activity::query()->where('action', 'secret.unreadable')->sole()->meta)->toMatchArray(['secrets' => ['secret/shop'], 'reason' => 'destroyed']);
});

test('metadata the sign-in can’t read, or a deletion set for later, says nothing and changes nothing', function (Closure $arrange) {
    $bao = secretsBao();
    $bao->versions = ['secret/metadata/shop' => 3];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $job = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $job->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    SecretRotation::deployed($job);
    $kept = $account->refresh()->setting('apps');

    $arrange($bao);
    $this->artisan('secrets:check')->assertSuccessful();

    expect($account->refresh()->setting('apps'))->toBe($kept)
        ->and(Activity::query()->whereIn('action', ['secret.unreadable', 'secret.changed'])->exists())->toBeFalse();
})->with([
    'no read on the metadata' => [fn (FakeOpenBao $bao) => $bao->unreadable = ['secret/metadata/shop']],
    'deleted later' => [fn (FakeOpenBao $bao) => $bao->deleted['secret/metadata/shop'] = now()->addDay()->toRfc3339String()],
]);

test('a secret deployed apps read that can’t be checked any more is said once a day for the account', function (Closure $arrange) {
    $bao = secretsBao();
    $bao->versions = ['secret/metadata/shop' => 3];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $job = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $job->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    SecretRotation::deployed($job);

    $arrange($bao);
    $this->artisan('secrets:check')->assertSuccessful();
    $this->artisan('secrets:check')->assertSuccessful();
    $said = Activity::query()->where('action', 'secret.unchecked')->sole();
    expect($said)->subject->toBe('bao.example.com')->machine_id->toBeNull()
        ->and(ActivityLine::describe($said, true))->toMatchArray([
            'verb' => 'couldn’t check secrets in OpenBao with',
            'after' => '(secret/shop). Its sign-in can’t read their metadata, or OpenBao didn’t answer, so a change to them isn’t noticed until it can.',
        ]);

    $this->travel(25)->hours();
    $this->artisan('secrets:check')->assertSuccessful();
    expect(Activity::query()->where('action', 'secret.unchecked')->count())->toBe(2);
})->with([
    'no read on the metadata any more' => [fn (FakeOpenBao $bao) => $bao->unreadable = ['secret/metadata/shop']],
    'OpenBao not answering' => [fn (FakeOpenBao $bao) => $bao->hanging = ['secret/metadata/shop']],
]);

test('a secret.unchecked waits for two checks in a row that couldn’t read the secret, and a read in between starts over', function () {
    $bao = secretsBao();
    $bao->versions = ['secret/metadata/shop' => 3];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $job = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $job->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    SecretRotation::deployed($job);
    $said = fn () => Activity::query()->where('action', 'secret.unchecked')->count();

    // One request that timed out says nothing.
    $bao->hanging = ['secret/metadata/shop'];
    $this->artisan('secrets:check')->assertSuccessful();
    expect($said())->toBe(0);

    // A read in between starts over, so the next miss is a first one again.
    $bao->hanging = [];
    $this->artisan('secrets:check')->assertSuccessful();
    $bao->hanging = ['secret/metadata/shop'];
    $this->artisan('secrets:check')->assertSuccessful();
    expect($said())->toBe(0);

    // Two in a row say it, still once a day.
    $this->artisan('secrets:check')->assertSuccessful();
    $this->artisan('secrets:check')->assertSuccessful();
    expect($said())->toBe(1)
        ->and(Activity::query()->where('action', 'secret.unchecked')->sole()->meta['secrets'])->toBe(['secret/shop']);
});

test('a secret.unchecked that can’t be written doesn’t stop the check, and the next check says it', function () {
    $bao = secretsBao();
    $bao->versions = ['secret/metadata/shop' => 3];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $job = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $job->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    SecretRotation::deployed($job);
    $bao->unreadable = ['secret/metadata/shop'];
    $this->artisan('secrets:check')->assertSuccessful();

    // Writing it fails, like a database that went away.
    Activity::creating(fn (Activity $activity) => $activity->action === 'secret.unchecked' ? throw new RuntimeException('Server has gone away.') : null);
    $this->artisan('secrets:check')->assertSuccessful();
    Activity::flushEventListeners();
    expect(Activity::query()->where('action', 'secret.unchecked')->exists())->toBeFalse();

    $this->artisan('secrets:check')->assertSuccessful();
    expect(Activity::query()->where('action', 'secret.unchecked')->sole()->meta['secrets'])->toBe(['secret/shop']);
});

test('a check that missed a secret never undoes the read of a check that started later and was applied before it finished', function () {
    $bao = secretsBao();
    $bao->secrets['secret/data/mail'] = ['KEY' => 'value-the-panel-never-sees'];
    $bao->versions = ['secret/metadata/shop' => 3, 'secret/metadata/mail' => 2];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $job = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD', 'MAIL_KEY' => 'bao://secret/mail#KEY']);
    $job->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    SecretRotation::deployed($job);

    // The first check can't read shop and sees mail changed. Once it's applied, while it writes its entries, a second
    // check starts, reads shop and is applied.
    $bao->unreadable = ['secret/metadata/shop'];
    $bao->versions['secret/metadata/mail'] = 3;
    $second = false;
    Activity::created(function (Activity $activity) use ($bao, &$second) {
        if ($activity->action === 'secret.changed' && ! $second) {
            $second = true;
            $bao->unreadable = [];
            test()->artisan('secrets:check')->assertSuccessful();
        }
    });
    $this->artisan('secrets:check')->assertSuccessful();
    Activity::flushEventListeners();
    expect($second)->toBeTrue();

    // That read started over, so the next miss is a first one and says nothing.
    $bao->unreadable = ['secret/metadata/shop'];
    $this->artisan('secrets:check')->assertSuccessful();
    expect(Activity::query()->where('action', 'secret.unchecked')->exists())->toBeFalse();

    $this->artisan('secrets:check')->assertSuccessful();
    expect(Activity::query()->where('action', 'secret.unchecked')->sole()->meta['secrets'])->toBe(['secret/shop']);
});

test('an older look at a secret applied after a newer one, by two checks at once, changes nothing', function () {
    $bao = secretsBao();
    $bao->versions = ['secret/metadata/shop' => 3];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $job = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $job->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    SecretRotation::deployed($job);

    // One check reads version 4; before it writes, version 5 is out and a second check reads and writes that.
    $bao->versions['secret/metadata/shop'] = 4;
    $bao->whileReadingVersion = function () use ($bao) {
        $bao->whileReadingVersion = null;
        $bao->versions['secret/metadata/shop'] = 5;
        test()->artisan('secrets:check')->assertSuccessful();
    };
    $this->artisan('secrets:check')->assertSuccessful();
    $this->artisan('secrets:check')->assertSuccessful();

    expect($account->refresh()->setting('apps')[$machine->id.':shop']['newer'])->toBe(['secret/shop' => 5])
        ->and(Activity::query()->where('action', 'secret.changed')->count())->toBe(1);
});

test('a check applied after one that started later counts the apps that one kept', function () {
    $bao = secretsBao();
    $bao->versions = ['secret/metadata/shop' => 3];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $job = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $job->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    SecretRotation::deployed($job);

    // Before the first check writes, a second one reads version 4 and keeps it as newer.
    $bao->whileReadingVersion = function () use ($bao) {
        $bao->whileReadingVersion = null;
        $bao->versions['secret/metadata/shop'] = 4;
        test()->artisan('secrets:check')->assertSuccessful();
    };

    expect(SecretRotation::check($account->refresh()))->toBe(1)
        ->and(SecretRotation::waiting($account->refresh()))->toHaveCount(1);
});

test('an older answer that a secret was deleted, applied after a newer one that it was undeleted, changes nothing', function () {
    $bao = secretsBao();
    $bao->versions = ['secret/metadata/shop' => 3];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $job = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $job->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    SecretRotation::deployed($job);

    // One check reads version 3 as deleted; before it writes, it's undeleted and a second check reads and writes that.
    $bao->deleted['secret/metadata/shop'] = '2026-12-01T10:00:00Z';
    $bao->whileReadingVersion = function () use ($bao) {
        $bao->whileReadingVersion = null;
        $bao->deleted = [];
        test()->artisan('secrets:check')->assertSuccessful();
    };
    $this->artisan('secrets:check')->assertSuccessful();

    expect($account->refresh()->setting('apps')[$machine->id.':shop'])->not->toHaveKey('gone')
        ->and(Activity::query()->where('action', 'secret.unreadable')->exists())->toBeFalse();
});

test('metadata read before a deploy of the app finished never undoes what that deploy kept', function () {
    $bao = secretsBao();
    [$bao->versions, $bao->created] = [['secret/metadata/shop' => 5], ['secret/metadata/shop' => '2026-12-01T10:00:00Z']];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $deploy = fn (): DaemonJob => tap(secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']), function (DaemonJob $job) {
        $job->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
        SecretRotation::deployed($job);
    });
    $deploy();

    // The check reads the old metadata; then the secret is made again and the app deployed with it, before the check writes.
    $bao->whileReadingVersion = function () use ($bao, $deploy, &$newer) {
        $bao->whileReadingVersion = null;
        [$bao->versions, $bao->created] = [['secret/metadata/shop' => 1], ['secret/metadata/shop' => '2026-12-02T10:00:00Z']];
        $newer = $deploy();
    };
    $this->artisan('secrets:check')->assertSuccessful();

    expect($account->refresh()->setting('apps')[$machine->id.':shop'])->toMatchArray(['job' => $newer->id, 'versions' => ['secret/shop' => 1], 'created' => ['secret/shop' => '2026-12-02T10:00:00Z'], 'newer' => []])
        ->and(Activity::query()->where('action', 'secret.changed')->exists())->toBeFalse();
});

test('a deploy that failed changes nothing, and a newer one without secrets takes the app off the list', function () {
    $bao = secretsBao();
    $bao->versions = ['secret/metadata/shop' => 3];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $live = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $live->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    SecretRotation::deployed($live);

    $failed = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $failed->forceFill(['state' => 'failed', 'finished_at' => now()])->save();
    SecretRotation::deployed($failed);
    expect($account->refresh()->setting('apps')[$machine->id.':shop']['job'])->toBe($live->id);

    $plain = secretsDeploy($machine, ['DB_PASSWORD' => 'a-plain-value']);
    $plain->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    SecretRotation::deployed($plain);
    $bao->versions['secret/metadata/shop'] = 4;
    $this->artisan('secrets:check')->assertSuccessful();

    expect($account->refresh()->setting('apps'))->toBe([])
        ->and(SecretRotation::waiting($account))->toBe([])
        ->and(Activity::query()->where('action', 'secret.changed')->exists())->toBeFalse();
});

test('a newer deploy that reads from another OpenBao takes the app off the first one’s list', function () {
    $bao = secretsBao();
    $bao->secrets['kv/data/shop'] = ['DB_PASSWORD' => 'value-the-panel-never-sees'];
    $bao->versions = ['secret/metadata/shop' => 3, 'kv/metadata/shop' => 7];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $first = secretsAccount($workspace);
    $second = secretsAccount($workspace, mount: 'kv');
    $machine = secretsMachine($workspace);
    foreach (['bao://secret/shop#DB_PASSWORD', 'bao://kv/shop#DB_PASSWORD'] as $reference) {
        $job = secretsDeploy($machine, ['DB_PASSWORD' => $reference]);
        $job->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
        SecretRotation::deployed($job);
    }

    $bao->versions['secret/metadata/shop'] = 4;
    $this->artisan('secrets:check')->assertSuccessful();

    expect($first->refresh()->setting('apps'))->toBe([])
        ->and($second->refresh()->setting('apps')[$machine->id.':shop'])->toMatchArray(['job' => $job->id, 'versions' => ['kv/shop' => 7], 'newer' => []])
        ->and(Activity::query()->where('action', 'secret.changed')->exists())->toBeFalse();
});

test('a deploy that finishes while a check is asking OpenBao is kept', function () {
    $bao = secretsBao();
    $bao->versions = ['secret/metadata/shop' => 3];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $deploy = fn (): DaemonJob => tap(secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']), fn (DaemonJob $job) => $job->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save());
    SecretRotation::deployed($deploy());

    // The secret changes and the app is deployed with it, but that deploy reports back while the check is asking for versions.
    $bao->versions['secret/metadata/shop'] = 4;
    $newer = $deploy();
    $newerId = $newer->id;
    $bao->whileReadingVersion = function () use (&$newer) {
        if ($newer !== null) {
            SecretRotation::deployed($newer);
            $newer = null;
        }
    };
    $this->artisan('secrets:check')->assertSuccessful();

    $kept = $account->refresh()->setting('apps')[$machine->id.':shop'];
    expect($kept['versions'])->toBe(['secret/shop' => 4])
        ->and($kept['job'])->toBe($newerId)
        ->and($kept['newer'])->toBe([])
        ->and(Activity::query()->where('action', 'secret.changed')->exists())->toBeFalse();
});

test('a newer deploy clears an entry an older one writes just after the newer one read the accounts', function () {
    $bao = secretsBao();
    $bao->versions = ['secret/metadata/shop' => 3];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $older = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $older->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    $newer = secretsDeploy($machine, ['APP_ENV' => 'production']);
    $newer->forceFill(['state' => 'succeeded', 'finished_at' => now()->addSecond()])->save();
    $entry = [$machine->id.':shop' => ['machine' => $machine->id, 'service' => 'shop', 'job' => $older->id, 'versions' => ['secret/shop' => 3], 'newer' => []]];

    // The older deploy decided before the newer one finished, and its write commits right after the newer one read the accounts.
    $committed = false;
    Integration::retrieved(function (Integration $loaded) use ($account, $entry, &$committed) {
        if (! $committed && $loaded->id === $account->id) {
            $committed = true;
            DB::table('integrations')->where('id', $account->id)->update(['settings' => json_encode(['apps' => $entry])]);
        }
    });
    SecretRotation::deployed($newer);

    expect($committed)->toBeTrue()
        ->and($account->refresh()->setting('apps'))->toBe([]);
});

test('an older deploy that reports after a newer one, even while that one is deciding, never changes what the newer one kept', function (array $env, ?array $kept) {
    $bao = secretsBao();
    $bao->secrets['secret/data/web'] = ['DB_PASSWORD' => 'fake-web-password'];
    $bao->versions = ['secret/metadata/shop' => 3, 'secret/metadata/web' => 5];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $older = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $older->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    $newer = secretsDeploy($machine, $env);
    $newer->forceFill(['state' => 'succeeded', 'finished_at' => now()->addSecond()])->save();

    // The older deploy's report lands right after the newer one read the accounts, and again once it's done.
    $pending = $older;
    Integration::retrieved(function () use (&$pending) {
        if ($pending !== null) {
            $job = $pending;
            $pending = null;
            SecretRotation::deployed($job);
        }
    });
    SecretRotation::deployed($newer);
    Integration::flushEventListeners();
    SecretRotation::deployed($older);

    expect($account->refresh()->setting('apps')[$machine->id.':shop']['versions'] ?? null)->toBe($kept);
})->with([
    'a newer deploy without secrets' => [['DB_PASSWORD' => 'a-plain-value'], null],
    'a newer deploy with another secret' => [['DB_PASSWORD' => 'bao://secret/web#DB_PASSWORD'], ['secret/web' => 5]],
]);

test('the same deploy reported twice keeps what was noted since the first time', function () {
    $bao = secretsBao();
    $bao->versions = ['secret/metadata/shop' => 3];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $job = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $job->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    SecretRotation::deployed($job);
    $noted = [...$account->refresh()->setting('apps'), $machine->id.':shop' => [...$account->setting('apps')[$machine->id.':shop'], 'newer' => ['secret/shop' => 4]]];
    $account->forceFill(['settings' => [...$account->settings, 'apps' => $noted]])->save();

    SecretRotation::deployed($job);

    expect($account->refresh()->setting('apps'))->toBe($noted);
});

test('a deploy that is refused leaves no read in the activity log', function () {
    secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);

    expect(fn () => secretsDeploy(secretsMachine($workspace), ['API_KEY' => 'bao://secret/missing#key']))->toThrow(RuntimeException::class);

    expect(Activity::query()->where('action', 'secret.read')->exists())->toBeFalse();
});

test('a deploy the gateway turns down leaves no read in the activity log', function () {
    FakeOpenBao::install()->secrets = ['secret/data/shop' => ['DB_PASSWORD' => 'value-the-panel-never-sees']];
    Http::fake(['127.0.0.1:8090/*/control' => Http::response(['ok' => true]), '127.0.0.1:8090/*/commands' => Http::response(['error' => 'busy'], 500)]);
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);

    expect(fn () => secretsDeploy(secretsMachine($workspace), ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']))->toThrow(RuntimeException::class, 'The gateway could not queue the deploy job.');

    expect(DaemonJob::query()->sole()->state)->toBe('refused')
        ->and(Activity::query()->where('action', 'secret.read')->exists())->toBeFalse();
});

test('an AppRole account signs in for the wrapped reads in its namespace, then gives its token back', function () {
    $bao = secretsBao();
    $bao->secrets = ['apps/shop/db' => ['password' => 'value-the-panel-never-sees'], 'apps/shop/mail' => ['key' => 'value-the-panel-never-sees']];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace, ['role_id' => FakeOpenBao::ROLE_ID, 'secret' => FakeOpenBao::SECRET_ID, 'namespace' => 'team-a', 'auth_mount' => 'approle'], mount: 'apps', kv: 1);

    secretsDeploy(secretsMachine($workspace), ['DB_PASSWORD' => 'bao://apps/shop/db#password', 'MAIL_KEY' => 'bao://apps/shop/mail#key']);

    [$sent] = secretsSent();
    expect($sent['secrets'])->toBe([
        'address' => 'https://bao.example.com:8200',
        'namespace' => 'team-a',
        'kv' => 1,
        'wraps' => [['token' => 's.wrap-1', 'expires_at' => SECRETS_EXPIRE, 'env' => ['DB_PASSWORD' => 'password']], ['token' => 's.wrap-2', 'expires_at' => SECRETS_EXPIRE, 'env' => ['MAIL_KEY' => 'key']]],
    ])
        ->and($bao->called())->toBe(['POST auth/approle/login', 'GET apps/shop/db', 'GET apps/shop/mail', 'POST auth/token/revoke-self'])
        ->and($bao->calls[1])->toMatchArray(['token' => FakeOpenBao::LOGIN_TOKEN, 'namespace' => 'team-a', 'wrap' => '180'])
        ->and(json_encode($sent))->not->toContain(FakeOpenBao::LOGIN_TOKEN)->not->toContain(FakeOpenBao::SECRET_ID);
});

test('a deploy without references is sent as before, and OpenBao isn’t asked anything', function () {
    $bao = secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);

    secretsDeploy(secretsMachine($workspace, deploySecrets: false), ['APP_ENV' => 'production', 'DOCS' => 'see bao://secret/shop#KEY']);

    [$sent] = secretsSent();
    expect($sent['env'])->toBe(['APP_ENV' => 'production', 'DOCS' => 'see bao://secret/shop#KEY'])
        ->and($sent)->not->toHaveKey('secrets')
        ->and($bao->calls)->toBe([]);
});

test('a deploy that can’t get its secrets is refused with the reason, and nothing is sent', function (Closure $arrange, array $env, string $message) {
    $bao = secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $arranged = $arrange($workspace, $bao);
    $machine = $arranged instanceof Machine ? $arranged : secretsMachine($workspace);

    // A build that is given SITE_KEY, as a Dockerfile app's build is when the setting's Build switch is on.
    $build = ['build' => ['method' => 'dockerfile', 'args' => ['SITE_KEY' => 'bao://secret/shop#site']]];
    expect(fn () => secretsDeploy($machine, $env, isset($env['APP_ENV']) ? $build : []))->toThrow(RuntimeException::class, $message);

    $job = DaemonJob::query()->sole();
    expect($job->state)->toBe('refused')
        ->and($job->error['message'])->toBe($message)
        ->and(secretsSent())->toBe([]);
})->with([
    'a daemon that can’t fetch secrets yet' => [
        fn (Workspace $w) => tap(secretsMachine($w, deploySecrets: false), function () use ($w) {
            // No first release named, so the refusal can’t tell the daemon from the gateway.
            config()->set('daemon.deploy_secrets_since', null);
            secretsAccount($w);
        }),
        ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD'],
        'This machine’s daemon, or the gateway between it and ServerOS, is too old to fetch secrets from OpenBao. Update whichever is older, then deploy again.',
    ],
    'a reference outside the connected mount' => [
        fn (Workspace $w) => secretsAccount($w),
        ['DB_PASSWORD' => 'bao://kv/shop#DB_PASSWORD'],
        'DB_PASSWORD points at kv/shop, which isn’t in the mount of a connected OpenBao. Start it with the mount, like bao://secret/shop#KEY.',
    ],
    'a reference that isn’t one' => [
        fn (Workspace $w) => secretsAccount($w),
        ['DB_PASSWORD' => 'bao://secret/shop'],
        'DB_PASSWORD isn’t a secret reference ServerOS can read. Write it like bao://secret/shop#DB_PASSWORD: the mount, the secret, then the key.',
    ],
    'a reference with a newline at the end' => [
        fn (Workspace $w) => secretsAccount($w),
        ['DB_PASSWORD' => "bao://secret/shop#DB_PASSWORD\n"],
        'DB_PASSWORD has spaces or quotes around a secret reference. Take them out, so it reads like bao://secret/shop#DB_PASSWORD.',
    ],
    'a reference with a newline before its key' => [
        fn (Workspace $w) => secretsAccount($w),
        ['DB_PASSWORD' => "bao://secret/shop\n#DB_PASSWORD"],
        'DB_PASSWORD isn’t a secret reference ServerOS can read. Write it like bao://secret/shop#DB_PASSWORD: the mount, the secret, then the key.',
    ],
    'a reference pasted with a space in front' => [
        fn (Workspace $w) => secretsAccount($w),
        ['DB_PASSWORD' => ' bao://secret/shop#DB_PASSWORD'],
        'DB_PASSWORD has spaces or quotes around a secret reference. Take them out, so it reads like bao://secret/shop#DB_PASSWORD.',
    ],
    'a reference pasted in quotes' => [
        fn (Workspace $w) => secretsAccount($w),
        ['DB_PASSWORD' => '"bao://secret/shop#DB_PASSWORD"'],
        'DB_PASSWORD has spaces or quotes around a secret reference. Take them out, so it reads like bao://secret/shop#DB_PASSWORD.',
    ],
    'a key longer than machines take' => [
        fn (Workspace $w) => secretsAccount($w),
        ['DB_PASSWORD' => 'bao://secret/shop#'.str_repeat('k', 129)],
        'DB_PASSWORD isn’t a secret reference ServerOS can read. Write it like bao://secret/shop#DB_PASSWORD: the mount, the secret, then the key.',
    ],
    'a path longer than machines take' => [
        fn (Workspace $w) => secretsAccount($w),
        ['DB_PASSWORD' => 'bao://secret/'.str_repeat('p', 501).'#DB_PASSWORD'],
        'DB_PASSWORD points at a secret path longer than 507 characters, which machines can’t take. Use a shorter path.',
    ],
    'a reference only the build would get' => [
        fn (Workspace $w) => secretsAccount($w),
        ['APP_ENV' => 'production'],
        'SITE_KEY points at a secret in OpenBao, and only the running app gets those, not its build. Tick Runtime for it, or give the build a plain value.',
    ],
    'a secret OpenBao doesn’t have' => [
        fn (Workspace $w) => secretsAccount($w),
        ['API_KEY' => 'bao://secret/missing#key'],
        'The secrets for this deploy couldn’t be fetched from OpenBao (bao.example.com). It has no secret at secret/data/missing, which API_KEY points at.',
    ],
    'a newest version that was deleted' => [
        function (Workspace $w, FakeOpenBao $bao) {
            secretsAccount($w);
            [$bao->versions, $bao->deleted] = [['secret/metadata/shop' => 3], ['secret/metadata/shop' => '2026-12-01T10:00:00Z']];
        },
        ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD'],
        'The secrets for this deploy couldn’t be fetched from OpenBao (bao.example.com). The newest version of secret/data/shop (version 3) was deleted or destroyed, so DB_PASSWORD can’t be read. Undelete it or write a new version, then deploy again.',
    ],
    'a newest version with a deletion time that isn’t one' => [
        function (Workspace $w, FakeOpenBao $bao) {
            secretsAccount($w);
            [$bao->versions, $bao->deleted] = [['secret/metadata/shop' => 3], ['secret/metadata/shop' => 'not a time']];
        },
        ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD'],
        'The secrets for this deploy couldn’t be fetched from OpenBao (bao.example.com). The newest version of secret/data/shop (version 3) was deleted or destroyed, so DB_PASSWORD can’t be read. Undelete it or write a new version, then deploy again.',
    ],
    'a newest version that was destroyed' => [
        function (Workspace $w, FakeOpenBao $bao) {
            secretsAccount($w);
            [$bao->versions, $bao->destroyed] = [['secret/metadata/shop' => 3], ['secret/metadata/shop']];
        },
        ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD'],
        'The secrets for this deploy couldn’t be fetched from OpenBao (bao.example.com). The newest version of secret/data/shop (version 3) was deleted or destroyed, so DB_PASSWORD can’t be read. Undelete it or write a new version, then deploy again.',
    ],
    'a secret the sign-in can’t read' => [
        function (Workspace $w, FakeOpenBao $bao) {
            secretsAccount($w);
            $bao->unreadable = ['secret/data/shop'];
        },
        ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD'],
        'The secrets for this deploy couldn’t be fetched from OpenBao (bao.example.com). Its sign-in can’t read the secret for DB_PASSWORD. Give its policy read on secret/data/shop.',
    ],
    'an OpenBao address with a newline at the end' => [
        fn (Workspace $w) => secretsAccount($w, ['url' => "https://bao.example.com:8200\n"]),
        ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD'],
        "Machines fetch secrets from OpenBao over https at its own address, and https://bao.example.com:8200\n isn’t one. Connect it at an address like https://bao.example.com:8200.",
    ],
    'an OpenBao machines can’t reach over https' => [
        fn (Workspace $w) => secretsAccount($w, ['url' => 'https://bao.example.com:8200/bao']),
        ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD'],
        'Machines fetch secrets from OpenBao over https at its own address, and https://bao.example.com:8200/bao isn’t one. Connect it at an address like https://bao.example.com:8200.',
    ],
]);

test('a retried deploy asks for fresh tokens', function () {
    $bao = secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $job = secretsDeploy(secretsMachine($workspace), ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $job->forceFill(['state' => 'failed', 'finished_at' => now()])->save();

    app(DaemonJobQueue::class)->retry($job, $workspace->owner);

    expect(array_column(array_column(array_column(secretsSent(), 'secrets'), 'wraps'), 0))
        ->toBe([['token' => 's.wrap-1', 'expires_at' => SECRETS_EXPIRE, 'env' => ['DB_PASSWORD' => 'DB_PASSWORD']], ['token' => 's.wrap-2', 'expires_at' => SECRETS_EXPIRE, 'env' => ['DB_PASSWORD' => 'DB_PASSWORD']]])
        ->and($bao->wrapped)->toHaveCount(2);
});

test('each token says when it runs out, from OpenBao’s creation time and ttl, and is sent without one OpenBao didn’t date', function (?string $created, ?int $expires) {
    $bao = secretsBao();
    $bao->wrapCreated = $created;
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);

    secretsDeploy(secretsMachine($workspace), ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);

    expect(secretsSent()[0]['secrets']['wraps'])->toBe([array_filter(['token' => 's.wrap-1', 'expires_at' => $expires, 'env' => ['DB_PASSWORD' => 'DB_PASSWORD']], fn (mixed $value) => $value !== null)]);
})->with([
    'nanoseconds, in UTC' => ['2026-12-06T09:00:00.123456789Z', SECRETS_EXPIRE],
    'another offset' => ['2026-12-06T10:00:00+01:00', SECRETS_EXPIRE],
    'not given' => [null, null],
    'not a time' => ['soon', null],
]);

test('a daemon says in its hello whether deploys can carry secrets, and one that leaves it out is never sent them', function () {
    config()->set('daemon.deploy_secrets_since', null);
    secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $machine = secretsMachine($workspace, deploySecrets: false);
    $machine->forceFill(['certificate_serial' => 'abc123'])->save();
    $hello = fn (array $extra) => $this->postJson('/api/gateway/hello', [
        'serial' => 'abc123',
        'hello' => ['machine_id' => $machine->uid, 'daemon_version' => '0.2.0', 'supported_majors' => [1], 'facts' => ['hostname' => 'web-1'], ...$extra],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();

    $hello(['deploy_secrets' => true]);
    expect($machine->refresh()->deploy_secrets)->toBeTrue();
    secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    expect(secretsSent())->toHaveCount(1);

    // The same machine on an older daemon again: nothing in its hello, so the next deploy is refused.
    $hello([]);
    expect($machine->refresh()->deploy_secrets)->toBeFalse()
        ->and(fn () => secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']))
        ->toThrow(RuntimeException::class, 'This machine’s daemon, or the gateway between it and ServerOS, is too old to fetch secrets from OpenBao. Update whichever is older, then deploy again.')
        ->and(secretsSent())->toHaveCount(1);
});

test('a daemon that says in its hello it checks where a token was made is sent each token’s path, and one that leaves it out isn’t', function () {
    $bao = secretsBao();
    $bao->secrets['secret/data/apps/web'] = ['KEY' => 'the-web-key'];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $machine->forceFill(['certificate_serial' => 'abc123'])->save();
    $hello = fn (array $extra) => $this->postJson('/api/gateway/hello', [
        'serial' => 'abc123',
        'hello' => ['machine_id' => $machine->uid, 'daemon_version' => '0.2.0', 'supported_majors' => [1], 'facts' => ['hostname' => 'web-1'], 'deploy_secrets' => true, ...$extra],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
    $env = ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD', 'WEB_KEY' => 'bao://secret/apps/web#KEY'];

    // A daemon from before the check: no path, as before.
    $hello([]);
    expect($machine->refresh()->deploy_secrets_path)->toBeFalse();
    secretsDeploy($machine, $env);
    expect(array_map(fn (array $wrap) => array_key_exists('path', $wrap), secretsSent()[0]['secrets']['wraps']))->toBe([false, false]);

    // One that checks it: each token with the API path it was made by reading, the same as OpenBao's creation_path.
    $hello(['deploy_secrets_path' => true]);
    expect($machine->refresh()->deploy_secrets_path)->toBeTrue();
    secretsDeploy($machine, $env);
    expect(array_column(secretsSent()[1]['secrets']['wraps'], 'path'))->toBe(['secret/data/shop', 'secret/data/apps/web'])
        ->and(array_column(secretsSent()[1]['secrets']['wraps'], 'env'))->toBe([['DB_PASSWORD' => 'DB_PASSWORD'], ['WEB_KEY' => 'KEY']]);

    // The longest path a reference can have fits what the daemon takes, data/ and all.
    $longest = str_repeat('p', SecretReferences::MAX_PATH - strlen('secret/'));
    $bao->secrets['secret/data/'.$longest] = ['KEY' => 'the-long-key'];
    secretsDeploy($machine, ['LONG_KEY' => 'bao://secret/'.$longest.'#KEY']);
    expect(strlen(secretsSent()[2]['secrets']['wraps'][0]['path']))->toBe(512);

    // The same machine on an older daemon again, whose hello leaves it out, stops getting it.
    $hello([]);
    expect($machine->refresh()->deploy_secrets_path)->toBeFalse();
    secretsDeploy($machine, $env);
    expect(array_map(fn (array $wrap) => array_key_exists('path', $wrap), secretsSent()[3]['secrets']['wraps']))->toBe([false, false]);
});

test('a machine that isn’t sent secrets is told which side to update, once the first daemon release that says so is known', function (?string $since, string $version, string $message) {
    secretsBao();
    config()->set('daemon.deploy_secrets_since', $since);
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $machine = secretsMachine($workspace, deploySecrets: false);
    $machine->forceFill(['daemon_version' => $version])->save();

    expect(fn () => secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']))->toThrow(RuntimeException::class, $message)
        ->and(DaemonJob::query()->sole()->error['message'])->toBe($message)
        ->and(secretsSent())->toBe([]);
})->with([
    // The daemon says deploy_secrets from 0.1.1-pre.60, so one at or past it lost it on the way: the gateway is older.
    'a daemon that says it, through a gateway that drops it' => ['0.1.1-pre.60', '0.1.1-pre.61', 'This machine’s daemon can fetch secrets from OpenBao, but the gateway between it and ServerOS is older and leaves that out. Update the gateway, then deploy again.'],
    'a daemon older than that' => ['0.1.1-pre.60', '0.1.1-pre.59', 'This machine’s daemon can’t fetch secrets from OpenBao yet. Update it, then deploy again.'],
    'a daemon version the panel can’t read' => ['0.1.1-pre.60', 'nightly', 'This machine’s daemon, or the gateway between it and ServerOS, is too old to fetch secrets from OpenBao. Update whichever is older, then deploy again.'],
    // Built from source, it may be from before the capability or after it: only a release number says.
    'a build made on the machine' => ['0.1.1-pre.60', '0.1.1-pre.61-local', 'This machine’s daemon, or the gateway between it and ServerOS, is too old to fetch secrets from OpenBao. Update whichever is older, then deploy again.'],
    'no release known to say it yet' => [null, '0.1.1-pre.61', 'This machine’s daemon, or the gateway between it and ServerOS, is too old to fetch secrets from OpenBao. Update whichever is older, then deploy again.'],
]);

test('unless told otherwise, the panel takes v0.1.1-pre.59 as the first daemon release that says deploy_secrets', function (string $version, string $message) {
    secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $machine = secretsMachine($workspace, deploySecrets: false);
    $machine->forceFill(['daemon_version' => $version])->save();

    expect(fn () => secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']))->toThrow(RuntimeException::class, $message);
})->with([
    'the release before' => ['v0.1.1-pre.58', 'This machine’s daemon can’t fetch secrets from OpenBao yet. Update it, then deploy again.'],
    'that release' => ['v0.1.1-pre.59', 'This machine’s daemon can fetch secrets from OpenBao, but the gateway between it and ServerOS is older and leaves that out. Update the gateway, then deploy again.'],
]);

test('a token turned down with time left is in the activity log by app, machine and setting, never said to be used, and other events are left alone', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = secretsMachine($workspace);
    $event = fn (string $kind) => ['v' => 1, 'kind' => 'event', 'payload' => [
        'kind' => $kind, 'severity' => 'warning', 'summary' => 'A one-time OpenBao token for API_KEY, DB_PASSWORD was already used before this machine could unwrap it',
        'detail' => 'OpenBao at bao.example.com:8200 turned the token down before it ran out.', 'service' => 'shop',
        'data' => ['host' => 'bao.example.com:8200', 'settings' => 'API_KEY,DB_PASSWORD'],
    ]];

    $this->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', ['envelopes' => [$event('secret_token_used'), $event('disk_threshold')]], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();

    $used = Activity::query()->sole();
    expect($used)->action->toBe('secret.token_used')->subject->toBe('shop')->machine_id->toBe($machine->id)->user_id->toBeNull()
        // What an older daemon sends is kept as it was: the host and the settings, nothing more.
        ->and($used->meta)->toBe(['host' => 'bao.example.com:8200', 'settings' => ['API_KEY', 'DB_PASSWORD']])
        ->and(ActivityLine::describe($used, true))->toMatchArray([
            'verb' => 'stopped a deploy of',
            'subject' => 'shop',
            'after' => '(API_KEY, DB_PASSWORD from OpenBao at bao.example.com:8200): OpenBao turned down its one-time token before it was due to run out, so it may already have been used. Have an OpenBao operator look for its wrap and any unwrap of it in the audit log.',
            'tone' => 'bad',
        ]);
});

/** A daemon's event about a one-time token for the shop app, through the gateway, with $data added to the host and settings. */
function secretTokenEvent(Machine $machine, string $kind, array $data = [], string $service = 'shop'): void
{
    test()->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', ['envelopes' => [['v' => 1, 'kind' => 'event', 'payload' => [
        'kind' => $kind, 'severity' => 'warning', 'summary' => 'A one-time OpenBao token for API_KEY wasn’t made for the path the panel named', 'service' => $service,
        'detail' => 'the one-time token for API_KEY wasn’t made for secret/data/shop. The deploy of shop stopped before anything was built.',
        'data' => ['host' => 'bao.example.com:8200', 'settings' => 'API_KEY', ...$data],
    ]]]], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
}

test('a token made for another path, or by sys/wrapping/wrap, is in the activity log with the path and why, never said to be used', function () {
    $machine = secretsMachine(Workspace::factory()->onPlan(Plan::Pro)->create());

    secretTokenEvent($machine, 'secret_token_mismatch', ['path' => 'secret/data/shop', 'reason' => 'other_path']);
    secretTokenEvent($machine, 'secret_token_mismatch', ['path' => 'secret/data/blog', 'reason' => 'wrap_route'], 'blog');

    [$other, $wrap] = Activity::query()->orderBy('id')->get()->all();
    expect($other)->action->toBe('secret.token_mismatch')->subject->toBe('shop')->machine_id->toBe($machine->id)->user_id->toBeNull()
        ->and($other->meta)->toBe(['host' => 'bao.example.com:8200', 'settings' => ['API_KEY'], 'path' => 'secret/data/shop', 'reason' => 'other_path'])
        ->and(ActivityLine::describe($other, true))->toMatchArray([
            'verb' => 'stopped a deploy of',
            'subject' => 'shop',
            'after' => '(API_KEY from OpenBao at bao.example.com:8200): its one-time token wasn’t made for secret/data/shop, so it wasn’t unwrapped. Have an OpenBao operator look for its wrap in the audit log.',
            'tone' => 'bad',
        ])
        ->and($wrap->meta)->toBe(['host' => 'bao.example.com:8200', 'settings' => ['API_KEY'], 'path' => 'secret/data/blog', 'reason' => 'wrap_route'])
        ->and(ActivityLine::describe($wrap, true)['after'])->toBe('(API_KEY from OpenBao at bao.example.com:8200): its one-time token was made with sys/wrapping/wrap, which wraps whatever it is given, so it wasn’t unwrapped. Have an OpenBao operator look for its wrap in the audit log.');
});

test('a mismatch keeps only a path the panel could have sent and a reason it knows, and nothing else the daemon adds', function (array $data, array $kept) {
    $machine = secretsMachine(Workspace::factory()->onPlan(Plan::Pro)->create());

    SecretReferences::tokenMismatch($machine, ['kind' => 'secret_token_mismatch', 'service' => 'shop', 'data' => [
        'host' => 'bao.example.com:8200', 'settings' => 'API_KEY', ...$data, 'token' => 'fake-wrap-token-not-real', 'value' => 'fake-secret-value',
    ]]);

    $entry = Activity::query()->sole();
    expect($entry->meta)->toBe(['host' => 'bao.example.com:8200', 'settings' => ['API_KEY'], ...$kept])
        ->and(ActivityLine::describe($entry, true)['after'])->toBe('(API_KEY from OpenBao at bao.example.com:8200): its one-time token wasn’t made for the path ServerOS read, so it wasn’t unwrapped. Have an OpenBao operator look for its wrap in the audit log.');
})->with([
    'neither' => [[], []],
    'a reason it doesn’t know' => [['reason' => 'someone_else', 'path' => 'secret/data/shop'], ['path' => 'secret/data/shop']],
    'a path with a space' => [['reason' => 'other_path', 'path' => 'secret/data/my shop'], ['reason' => 'other_path']],
    'a path that climbs out' => [['reason' => 'other_path', 'path' => 'secret/../sys/raw'], ['reason' => 'other_path']],
    'a path with a line break' => [['reason' => 'other_path', 'path' => "secret/data/shop\n"], ['reason' => 'other_path']],
    'a path longer than the daemon takes' => [['reason' => 'other_path', 'path' => 'secret/data/'.str_repeat('a', 501)], ['reason' => 'other_path']],
    'neither is text' => [['reason' => ['other_path'], 'path' => ['secret/data/shop']], []],
]);

test('a path as long as the daemon takes is kept', function () {
    $machine = secretsMachine(Workspace::factory()->onPlan(Plan::Pro)->create());
    $path = 'secret/data/'.str_repeat('a', 500);

    secretTokenEvent($machine, 'secret_token_mismatch', ['path' => $path, 'reason' => 'other_path']);

    expect(strlen($path))->toBe(SecretReferences::MAX_PATH + 5)
        ->and(Activity::query()->sole()->meta['path'])->toBe($path);
});

test('a token OpenBao turned down with no time left is in the activity log as invalid or unavailable, never said to be used', function () {
    $machine = secretsMachine(Workspace::factory()->onPlan(Plan::Pro)->create());

    secretTokenEvent($machine, 'secret_token_invalid', ['path' => 'secret/data/shop', 'reason' => 'other_path']);

    $entry = Activity::query()->sole();
    expect($entry)->action->toBe('secret.token_invalid')->subject->toBe('shop')
        // Only the host and settings: this kind has no path or reason to keep.
        ->and($entry->meta)->toBe(['host' => 'bao.example.com:8200', 'settings' => ['API_KEY']])
        ->and(ActivityLine::describe($entry, true))->toMatchArray([
            'verb' => 'stopped a deploy of',
            'after' => '(API_KEY from OpenBao at bao.example.com:8200): OpenBao says its one-time token is invalid or unavailable. It may have run out, been revoked or been used. Check whether the deploy waited until the token ran out, and look in OpenBao’s audit log for a revoke or unwrap of it.',
            'tone' => 'warn',
        ]);
});

test('each kind of token event gets one entry per app and machine every 5 minutes, and a few names the panel can’t name', function (string $kind, string $action) {
    $machine = secretsMachine(Workspace::factory()->onPlan(Plan::Pro)->create());
    DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'kind' => 'deploy', 'service' => 'shop', 'state' => 'failed', 'log' => [], 'command' => ['job' => ['type' => 'deploy', 'service' => 'shop']]]);
    $entries = fn () => Activity::query()->where('action', $action)->orderBy('id')->pluck('subject')->all();

    secretTokenEvent($machine, $kind);
    secretTokenEvent($machine, $kind);
    // Another kind for the same app has its own slot.
    secretTokenEvent($machine, 'secret_token_used');
    foreach (range(0, 9) as $i) {
        secretTokenEvent($machine, $kind, [], "made-up-{$i}");
    }
    expect($entries())->toBe(['shop', 'made-up-0', 'made-up-1', 'made-up-2', 'made-up-3', 'made-up-4'])
        ->and(Activity::query()->where('action', 'secret.token_used')->count())->toBe(1);

    $this->travel(SecretReferences::TOKEN_USED_QUIET + 1)->seconds();
    secretTokenEvent($machine, $kind);
    expect($entries())->toBe(['shop', 'made-up-0', 'made-up-1', 'made-up-2', 'made-up-3', 'made-up-4', 'shop']);
})->with([
    'made elsewhere' => ['secret_token_mismatch', 'secret.token_mismatch'],
    'invalid or unavailable' => ['secret_token_invalid', 'secret.token_invalid'],
]);

test('a machine can’t fill the activity log by changing the app it names: only a few names the panel never deployed there get an entry', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = secretsMachine($workspace);
    $other = secretsMachine($workspace);
    foreach ([[$machine, 'shop'], [$machine, 'blog'], [$other, 'made-up-0']] as [$on, $service]) {
        DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $on->id, 'kind' => 'deploy', 'service' => $service, 'state' => 'failed', 'log' => [], 'command' => ['job' => ['type' => 'deploy', 'service' => $service]]]);
    }
    $used = fn (Machine $on, string $service) => SecretReferences::tokenUsed($on, ['kind' => 'secret_token_used', 'service' => $service, 'data' => ['host' => 'bao.example.com:8200', 'settings' => 'DB_PASSWORD']]);

    // Twenty names it was never sent a deploy for, one of them deployed on another machine: the first few get an entry, each once.
    foreach ([...range(0, 19), 0, 1] as $i) {
        $used($machine, "made-up-{$i}");
    }
    expect(Activity::query()->pluck('subject')->all())->toBe(['made-up-0', 'made-up-1', 'made-up-2', 'made-up-3', 'made-up-4'])
        ->and(SecretReferences::TOKEN_USED_UNNAMED)->toBe(5);

    // Each app it was sent a deploy for gets its own entry, once.
    $used($machine, 'shop');
    $used($machine, 'shop');
    $used($machine, 'blog');
    expect(Activity::query()->orderBy('id')->pluck('subject')->all())->toBe(['made-up-0', 'made-up-1', 'made-up-2', 'made-up-3', 'made-up-4', 'shop', 'blog']);

    // An app's deploy from long ago doesn't count, and a new window starts after 5 minutes.
    DaemonJob::query()->where('service', 'blog')->update(['updated_at' => now()->subDays(2)]);
    $this->travel(10)->minutes();
    $used($machine, 'blog');
    $used($machine, 'made-up-5');
    expect(Activity::query()->orderBy('id')->pluck('subject')->all())->toBe(['made-up-0', 'made-up-1', 'made-up-2', 'made-up-3', 'made-up-4', 'shop', 'blog', 'blog', 'made-up-5']);
});

test('two apps the panel can’t name each get an entry from the same machine within 5 minutes', function () {
    $machine = secretsMachine(Workspace::factory()->onPlan(Plan::Pro)->create());
    $used = fn (string $service) => SecretReferences::tokenUsed($machine, ['kind' => 'secret_token_used', 'service' => $service, 'data' => ['host' => 'bao.example.com:8200', 'settings' => 'DB_PASSWORD']]);

    $used('shop');
    $used('blog');
    $used('shop');

    expect(Activity::query()->orderBy('id')->pluck('subject')->all())->toBe(['shop', 'blog']);
});

test('an app’s database is never found from a setting that points at a secret', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = secretsMachine($workspace);
    $machine->forceFill(['inventory' => ['services' => [['key' => 'docker:pg', 'name' => 'secret', 'kind' => 'database', 'ports' => [5432], 'details' => ['managed' => 'true', 'backup' => 'pg_dumpall']]]]])->save();

    // Read as a URL, bao://secret/shop#url is at the host secret, which is the database's name here.
    expect(AppDatabase::detect($machine, ['DATABASE_URL' => 'bao://secret/shop#url', 'DB_HOST' => 'bao://secret/shop#host']))->toBeNull()
        ->and(AppDatabase::detect($machine, ['DATABASE_URL' => 'postgres://app:pw@secret:5432/app'])['key'] ?? null)->toBe('docker:pg');
});

test('a build is never given a reference, only the running app its value', function () {
    $bao = secretsBao();
    $bao->secrets['secret/data/shop']['site'] = 'value-the-panel-never-sees';
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $file = BuildSettings::BUILD_ENV_FILE;

    $job = secretsDeploy(secretsMachine($workspace), ['NEXT_PUBLIC_SITE' => 'bao://secret/shop#site', 'NEXT_PUBLIC_NAME' => 'Shop'], [
        'build' => ['method' => 'dockerfile', 'args' => ['NEXT_PUBLIC_SITE' => 'bao://secret/shop#site', 'NEXT_PUBLIC_NAME' => 'Shop']],
        'files' => [$file => "NEXT_PUBLIC_NAME=\"Shop\"\nNEXT_PUBLIC_SITE=\"bao://secret/shop#site\"\n"],
    ]);

    [$sent] = secretsSent();
    expect($sent['build']['args'])->toBe(['NEXT_PUBLIC_NAME' => 'Shop'])
        ->and($sent['files'][$file])->toBe("NEXT_PUBLIC_NAME=\"Shop\"\n")
        ->and($sent['env'])->toBe(['NEXT_PUBLIC_NAME' => 'Shop'])
        ->and($sent['secrets']['wraps'][0]['env'])->toBe(['NEXT_PUBLIC_SITE' => 'site'])
        // The job keeps what was asked for: it's only left out as it goes to the machine.
        ->and($job->fresh()->command['job']['build']['args']['NEXT_PUBLIC_SITE'])->toBe('bao://secret/shop#site');

    // A build that held nothing else is sent an empty list, never none, as BuildSettings sends one.
    secretsDeploy(secretsMachine($workspace), ['SITE' => 'bao://secret/shop#site'], ['build' => ['method' => 'dockerfile', 'args' => ['SITE' => 'bao://secret/shop#site']]]);
    expect(json_decode(collect(Http::recorded())->map(fn (array $pair) => $pair[0])->filter(fn (HttpRequest $request) => str_ends_with($request->url(), '/commands'))->last()->body())->command->job->build->args)->toEqual((object) []);
});

test('a namespace longer than machines take is refused when connecting', function () {
    expect(fn () => (new OpenBaoProvider)->verify(['url' => 'https://bao.example.com:8200', 'secret' => FakeOpenBao::TOKEN, 'namespace' => str_repeat('a', 257)]))
        ->toThrow(fn (IntegrationFailed $e) => expect($e->field)->toBe('namespace'));
});

test('an OpenBao that never answers holds a deploy for one short try, then it is refused', function (array $credentials, string $hangs) {
    $bao = secretsBao();
    $bao->hanging = [$hangs];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace, $credentials);
    $machine = secretsMachine($workspace);
    $timeouts = [];
    // What each request to OpenBao was allowed, as Guzzle is handed it.
    Http::globalMiddleware(function (callable $handler) use (&$timeouts) {
        return function ($request, array $options) use ($handler, &$timeouts) {
            if (str_contains((string) $request->getUri(), '/v1/')) {
                $timeouts[] = $options['timeout'] ?? null;
            }

            return $handler($request, $options);
        };
    });

    expect(fn () => secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']))->toThrow(RuntimeException::class, 'The secrets for this deploy couldn’t be fetched from OpenBao (bao.example.com).');

    expect(collect($bao->calls)->where('path', $hangs)->count())->toBe(1)
        ->and(array_unique($timeouts))->toBe([OpenBaoClient::QUICK_TIMEOUT])
        ->and(DaemonJob::query()->sole()->state)->toBe('refused')
        ->and(secretsSent())->toBe([]);
    Sleep::assertNeverSlept();
})->with([
    'the wrapped read' => [[], 'secret/data/shop'],
    'the AppRole sign-in' => [['role_id' => FakeOpenBao::ROLE_ID, 'secret' => FakeOpenBao::SECRET_ID, 'auth_mount' => 'approle'], 'auth/approle/login'],
]);

test('a deploy refused as it is sent never mints a token, since tokens are asked for last', function () {
    $bao = secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    // A private repository on a daemon too old to be given its token: GitHubAppTest's set-up, refused as the repository token is added.
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $pem);
    config()->set('services.github_app', ['id' => '12345', 'slug' => 'serveros', 'client_id' => 'Iv1.abc', 'client_secret' => 'shh', 'private_key' => base64_encode($pem)]);
    config()->set('daemon.repo_token_since', '9.0.0');
    $workspace->githubInstallations()->create(['installation_id' => 777, 'account_login' => 'acme', 'account_type' => 'Organization']);
    Http::fake(['api.github.com/app/installations/777/access_tokens' => Http::response(['token' => 'ghs_deploy'], 201)]);
    $machine = secretsMachine($workspace);

    expect(fn () => app(DaemonJobQueue::class)->deploy($machine, $workspace->owner, [
        'type' => 'deploy', 'service' => 'shop', 'repo' => 'https://github.com/acme/shop', 'commit' => str_repeat('a', 40), 'env' => ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD'],
    ]))->toThrow(RuntimeException::class, 'daemon is too old to deploy private repositories');

    expect($bao->wrapped)->toBe([])
        ->and($bao->calls)->toBe([])
        ->and(DaemonJob::query()->sole()->state)->toBe('refused');
});

test('a deploy whose settings are all references still sends its settings as a map', function () {
    secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);

    secretsDeploy(secretsMachine($workspace), ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);

    $body = collect(Http::recorded())->map(fn (array $pair) => $pair[0])->filter(fn (HttpRequest $request) => str_ends_with($request->url(), '/commands'))->sole()->body();
    expect($body)->toContain('"env":{}');
});

test('a daemon that says a token was used again and again gets one entry per app and machine every 5 minutes', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = secretsMachine($workspace);
    foreach (['shop', 'blog'] as $service) {
        DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'kind' => 'deploy', 'service' => $service, 'state' => 'failed', 'log' => [], 'command' => ['job' => ['type' => 'deploy', 'service' => $service]]]);
    }
    $used = fn (string $service) => test()->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', ['envelopes' => [['v' => 1, 'kind' => 'event', 'payload' => [
        'kind' => 'secret_token_used', 'severity' => 'warning', 'summary' => 'A one-time OpenBao token was already used', 'service' => $service,
        'data' => ['host' => 'bao.example.com:8200', 'settings' => 'DB_PASSWORD'],
    ]]]], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
    $entries = fn () => Activity::query()->where('action', 'secret.token_used')->pluck('subject')->all();

    $used('shop');
    $used('shop');
    $used('shop');
    // Another app on the same machine is its own entry.
    $used('blog');
    expect($entries())->toBe(['shop', 'blog']);

    $this->travel(SecretReferences::TOKEN_USED_QUIET + 1)->seconds();
    $used('shop');
    expect($entries())->toBe(['shop', 'blog', 'shop']);
});

test('a proxy that drops the wrap header gets the deploy refused, and the plain value it let through is kept nowhere', function () {
    $bao = secretsBao();
    $bao->dropsWrapHeader = true;
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $message) use (&$logged) {
        $logged[] = $message->message.json_encode($message->context);
    });
    Exceptions::fake();

    expect(fn () => secretsDeploy(secretsMachine($workspace), ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']))
        ->toThrow(RuntimeException::class, 'OpenBao answered without a one-time token for the secret. Check nothing between ServerOS and OpenBao drops the X-Vault-Wrap-TTL header.');

    // OpenBao did answer with the value: the panel read it and threw it away.
    expect(collect($bao->calls)->where('path', 'secret/data/shop')->count())->toBe(1)
        ->and(secretsSent())->toBe([]);
    $kept = json_encode([DaemonJob::query()->get()->toArray(), Activity::query()->get()->toArray(), $logged]);
    expect($kept)->not->toContain('value-the-panel-never-sees');
    Exceptions::assertNothingReported();
});

test('a deploy reading many secrets from a slow OpenBao waits 20 seconds in all, then it is refused', function (array $credentials) {
    $bao = secretsBao();
    $env = [];
    foreach (range(1, 10) as $n) {
        $bao->secrets["secret/data/app{$n}"] = ['KEY' => 'value-the-panel-never-sees'];
        $env["SETTING_{$n}"] = "bao://secret/app{$n}#KEY";
    }
    // Each call answers, just before its own 5 second timeout would.
    $bao->takes = 4;
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace, $credentials);
    $machine = secretsMachine($workspace);
    $timeouts = [];
    Http::globalMiddleware(function (callable $handler) use (&$timeouts) {
        return function ($request, array $options) use ($handler, &$timeouts) {
            if (str_contains((string) $request->getUri(), '/v1/')) {
                $timeouts[] = $options['timeout'] ?? null;
            }

            return $handler($request, $options);
        };
    });
    $this->freezeTime();

    expect(fn () => secretsDeploy($machine, $env))->toThrow(RuntimeException::class, 'The secrets for this deploy couldn’t be fetched from OpenBao (bao.example.com). OpenBao took longer than 20 seconds in all to answer for this deploy. Check it’s answering quickly, then deploy again.');

    // Five calls of 4 seconds fill the 20: the last is given only what was left, and nothing is asked after it, not even to give the token back.
    expect($timeouts)->toBe([5, 5, 5, 5, 4.0])
        ->and(count($bao->calls))->toBe(5)
        ->and($bao->called())->not->toContain('POST auth/token/revoke-self')
        ->and(DaemonJob::query()->sole()->state)->toBe('refused')
        ->and(secretsSent())->toBe([]);
    // Well inside the 3 minutes a token lasts, so the first one is still good when the job goes.
    expect(OpenBaoClient::DEADLINE)->toBeLessThan(SecretReferences::WRAP_TTL / 2);
})->with([
    'a token' => [[]],
    'an AppRole' => [['role_id' => FakeOpenBao::ROLE_ID, 'secret' => FakeOpenBao::SECRET_ID, 'auth_mount' => 'approle']],
]);

test('a deploy reading many secrets inside the 20 seconds is sent, and an AppRole gives its token back', function () {
    $bao = secretsBao();
    $env = [];
    foreach (range(1, 6) as $n) {
        $bao->secrets["secret/data/app{$n}"] = ['KEY' => 'value-the-panel-never-sees'];
        $env["SETTING_{$n}"] = "bao://secret/app{$n}#KEY";
    }
    $bao->takes = 1;
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace, ['role_id' => FakeOpenBao::ROLE_ID, 'secret' => FakeOpenBao::SECRET_ID, 'auth_mount' => 'approle']);
    $this->freezeTime();

    secretsDeploy(secretsMachine($workspace), $env);

    // The sign-in, each secret's version and wrapped read, and the revoke: 14 seconds.
    expect($bao->called())->toHaveCount(14)
        ->and(end($bao->calls)['path'])->toBe('auth/token/revoke-self')
        ->and(secretsSent()[0]['secrets']['wraps'])->toHaveCount(6);
});

test('with no OpenBao connected, a value that starts with bao:// is a plain value and goes as it is', function () {
    $bao = secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = secretsMachine($workspace, deploySecrets: false);

    secretsDeploy($machine, ['NOTE' => 'bao://secret/shop#DB_PASSWORD', 'SITE_KEY' => ' bao://x'], ['build' => ['method' => 'dockerfile', 'args' => ['SITE_KEY' => ' bao://x']]]);

    $job = secretsSent()[0];
    expect($job['env'])->toBe(['NOTE' => 'bao://secret/shop#DB_PASSWORD', 'SITE_KEY' => ' bao://x'])
        ->and($job['build']['args'])->toBe(['SITE_KEY' => ' bao://x'])
        ->and($job)->not->toHaveKey('secrets')
        ->and($bao->calls)->toBe([]);
});

test('a build argument that is a reference pasted in quotes is refused, not given to the build as text', function () {
    secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);

    expect(fn () => secretsDeploy(secretsMachine($workspace), ['APP_ENV' => 'production'], ['build' => ['method' => 'dockerfile', 'args' => ['SITE_KEY' => "'bao://secret/shop#site'"]]]))
        ->toThrow(RuntimeException::class, 'SITE_KEY has spaces or quotes around a secret reference. Take them out, so it reads like bao://secret/shop#DB_PASSWORD.');
    expect(secretsSent())->toBe([]);
});

/** A resolver that counts its lookups of OpenBao's host, each taking $takes seconds on the app's clock. */
function countingResolver(float $takes = 0): HostResolver
{
    $resolver = new class extends HostResolver
    {
        public int $lookups = 0;

        public float $takes = 0;

        protected function addresses(string $host): array
        {
            if ($host === 'bao.example.com') {
                $this->lookups++;
                if ($this->takes > 0) {
                    Carbon::setTestNow(Carbon::now()->addMilliseconds((int) round($this->takes * 1000)));
                }
            }

            return ['93.184.215.14'];
        }
    };
    $resolver->takes = $takes;
    app()->instance(HostResolver::class, $resolver);

    return $resolver;
}

test('a deploy looks OpenBao’s host up once, however many calls it makes', function () {
    $bao = secretsBao();
    $bao->secrets['secret/data/web'] = ['KEY' => 'value-the-panel-never-sees'];
    $bao->secrets['secret/data/api'] = ['KEY' => 'value-the-panel-never-sees'];
    $resolver = countingResolver();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace, ['role_id' => FakeOpenBao::ROLE_ID, 'secret' => FakeOpenBao::SECRET_ID, 'auth_mount' => 'approle']);

    secretsDeploy(secretsMachine($workspace), ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD', 'WEB' => 'bao://secret/web#KEY', 'API' => 'bao://secret/api#KEY']);

    // The sign-in, each secret's version and wrapped read, and the revoke, all pinned to one lookup.
    expect($bao->called())->toHaveCount(8)
        ->and($resolver->lookups)->toBe(1)
        ->and(secretsSent())->toHaveCount(1);
});

test('a lookup of OpenBao’s host that ends after the deadline refuses the deploy before anything is sent', function () {
    $bao = secretsBao();
    $resolver = countingResolver(takes: OpenBaoClient::DEADLINE + 5);
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    secretsAccount($workspace);
    $this->freezeTime();

    expect(fn () => secretsDeploy(secretsMachine($workspace), ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']))
        ->toThrow(RuntimeException::class, 'The secrets for this deploy couldn’t be fetched from OpenBao (bao.example.com). OpenBao took longer than 20 seconds in all to answer for this deploy. Check it’s answering quickly, then deploy again.');

    expect($resolver->lookups)->toBe(1)
        ->and($bao->calls)->toBe([])
        ->and(DaemonJob::query()->sole()->state)->toBe('refused')
        ->and(secretsSent())->toBe([]);
});

test('no lookup of OpenBao’s host is started once the deadline has passed', function () {
    $bao = secretsBao();
    $resolver = countingResolver();

    expect(fn () => (new OpenBaoClient('https://bao.example.com:8200', FakeOpenBao::TOKEN))->quick(within: 0)->wrapped('secret/data/shop', SecretReferences::WRAP_TTL))
        ->toThrow(IntegrationFailed::class, 'OpenBao took longer than 20 seconds in all to answer for this deploy.');

    expect($resolver->lookups)->toBe(0)
        ->and($bao->calls)->toBe([]);
});

/** A deployed app reading DB_PASSWORD from OpenBao at version 3, live. */
function rotatingApp(): array
{
    $bao = secretsBao();
    $bao->versions = ['secret/metadata/shop' => 3];
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = secretsAccount($workspace);
    $machine = secretsMachine($workspace);
    $live = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $live->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    SecretRotation::deployed($live);

    return [$bao, $workspace, $account, $machine, $live];
}

test('the app’s page says which secret changed', function () {
    [$bao, $workspace, , $machine] = rotatingApp();
    $machine->forceFill(['inventory' => ['scanned_at' => now()->getTimestamp(), 'complete' => true, 'listeners' => [], 'services' => [
        ['key' => 'docker:shop00000001', 'name' => 'serveros-shop-0123456789ab', 'kind' => 'container', 'manager' => 'docker', 'status' => 'running', 'ports' => [], 'confidence' => 90, 'details' => ['managed' => 'true']],
    ]]])->save();
    $this->withoutVite();
    $page = fn () => $this->actingAs($workspace->owner)->get($workspace->url()."/machines/{$machine->id}/services/app:shop")->assertOk();

    $page()->assertInertia(fn (Assert $p) => $p->component('workspace/ServiceShow')
        ->where('app.secrets', ['newer' => [], 'gone' => [], 'account' => 'bao.example.com']));

    $bao->versions['secret/metadata/shop'] = 4;
    $this->artisan('secrets:check')->assertSuccessful();
    $page()->assertInertia(fn (Assert $p) => $p->where('app.secrets.newer', ['secret/shop']));

    // Its newest version deleted or destroyed, or the secret gone: each said on the page too, by the one row for all three.
    foreach ([
        'deleted' => [fn () => $bao->deleted['secret/metadata/shop'] = '2026-12-07T09:00:00Z', fn () => $bao->deleted = []],
        'destroyed' => [fn () => $bao->destroyed = ['secret/metadata/shop'], fn () => $bao->destroyed = []],
        'missing' => [fn () => $bao->versions = [], fn () => $bao->versions = ['secret/metadata/shop' => 4]],
    ] as $reason => [$break, $mend]) {
        $break();
        $this->artisan('secrets:check')->assertSuccessful();
        $page()->assertInertia(fn (Assert $p) => $p->where('app.secrets', ['newer' => [], 'gone' => ['secret/shop'], 'account' => 'bao.example.com']));
        expect(Activity::query()->where('action', 'secret.unreadable')->latest('id')->first()->meta['reason'])->toBe($reason);
        $mend();
        $this->artisan('secrets:check')->assertSuccessful();
        $page()->assertInertia(fn (Assert $p) => $p->where('app.secrets.gone', []));
    }

    // Rolled back, even to the same release: what's kept is about the deploy, not the rollback, so nothing to say about it.
    $rollback = fn (int $at) => DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'user_id' => $workspace->owner_id, 'service' => 'shop', 'log' => [],
        'kind' => 'rollback', 'state' => 'succeeded', 'command' => ['job' => ['type' => 'rollback', 'service' => 'shop', 'release' => str_repeat('a', 40)]],
        'created_at' => now()->addSeconds($at), 'finished_at' => now()->addSeconds($at),
    ]);
    $rollback(1);
    $page()->assertInertia(fn (Assert $p) => $p->where('app.secrets.newer', []));

    // An app without a bao:// setting has nothing to say.
    $plain = secretsDeploy($machine, ['APP_ENV' => 'production'], ['commit' => str_repeat('b', 40)]);
    $plain->forceFill(['state' => 'succeeded', 'finished_at' => now()->addSeconds(2)])->save();
    $page()->assertInertia(fn (Assert $p) => $p->where('app.secrets', null));

    // Rolled back to the release that reads OpenBao: the card is back, from the live release's settings.
    $rollback(3);
    $page()->assertInertia(fn (Assert $p) => $p->where('app.secrets.account', 'bao.example.com'));
});

test('the app’s page doesn’t look up the live release when the workspace has no OpenBao', function () {
    secretsBao();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = secretsMachine($workspace);
    $machine->forceFill(['inventory' => ['scanned_at' => now()->getTimestamp(), 'complete' => true, 'listeners' => [], 'services' => [
        ['key' => 'docker:shop00000001', 'name' => 'serveros-shop-0123456789ab', 'kind' => 'container', 'manager' => 'docker', 'status' => 'running', 'ports' => [], 'confidence' => 90, 'details' => ['managed' => 'true']],
    ]]])->save();
    // Without OpenBao, bao://… is a plain value: nothing on the page is about it.
    $live = secretsDeploy($machine, ['DB_PASSWORD' => 'bao://secret/shop#DB_PASSWORD']);
    $live->forceFill(['state' => 'succeeded', 'finished_at' => now()])->save();
    $this->withoutVite();
    // The live release's query (AppNodes::liveJob()), counted while the page loads.
    $lookups = function () use ($workspace, $machine): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($workspace->owner)->get($workspace->url()."/machines/{$machine->id}/services/app:shop")->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('workspace/ServiceShow'));
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        return count(array_filter($queries, fn (array $q) => str_contains($q['query'], 'limit 20') && $q['bindings'] === [$machine->id, 'shop', 'deploy', 'rollback', 'succeeded']));
    };

    $without = $lookups();
    $this->actingAs($workspace->owner)->get($workspace->url()."/machines/{$machine->id}/services/app:shop")
        ->assertInertia(fn (Assert $p) => $p->where('app.secrets', null));

    secretsAccount($workspace);
    expect($lookups())->toBe($without + 1);
});
