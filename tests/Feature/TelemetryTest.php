<?php

use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\LogEntry;
use App\Models\Machine;
use App\Models\OtelCollector;
use App\Models\OtelDestination;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Monitors\HostResolver;
use App\Support\Otel\CollectorConfig;
use App\Support\Otel\Collectors;
use App\Support\Otel\Sender;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Yaml\Yaml;

beforeEach(function () {
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    config()->set('app.url', 'https://panel.example.com');
    $this->withoutDefer();
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        protected function addresses(string $host): array
        {
            return [str_ends_with($host, '.internal') ? '10.0.0.5' : '104.18.2.115'];
        }
    });
});

/** @param  array<string, mixed>  $more */
function telemetryMachine(?Workspace $workspace = null, array $more = []): Machine
{
    $machine = Machine::factory()->for($workspace ?? Workspace::factory()->create())->create(['name' => $more['name'] ?? 'web-1']);
    $machine->forceFill([
        'uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => '0.1.1-pre.68',
        // As daemons report it: Docker's version is always null in the facts, and Docker itself is one of the services.
        'facts' => ['docker_version' => null, 'kernel' => '6.8.0-45-generic'], 'inventory' => ['services' => [['key' => 'systemd:docker.service', 'name' => 'docker']]], ...$more,
    ])->save();

    return $machine;
}

/** @param  array<string, mixed>  $more */
function telemetryForm(array $more = []): array
{
    return [
        'name' => '', 'endpoint' => 'https://otlp.example.com', 'headers' => [['name' => 'X-Api-Key', 'value' => 'secret-key-1']],
        'traces' => true, 'metrics' => true, 'logs' => true, 'rules' => [], ...$more,
    ];
}

/** @param  array<string, mixed>  $more */
function telemetryDestination(Workspace $workspace, array $more = []): OtelDestination
{
    return tap((new OtelDestination)->forceFill([
        'workspace_id' => $workspace->id, 'user_id' => $workspace->owner_id, 'name' => 'Mine', 'endpoint' => 'https://otlp.example.com',
        'headers' => ['x-api-key' => 'secret-key-1'], 'traces' => true, 'metrics' => true, 'logs' => true, ...$more,
    ]))->save();
}

function telemetrySave(Workspace $workspace, array $form, ?OtelDestination $destination = null, ?User $as = null): TestResponse
{
    $url = $workspace->url('/monitors/telemetry');
    $test = test()->actingAs($as ?? $workspace->owner)->from($url);

    return $destination === null ? $test->post($url, $form) : $test->put($url.'/'.$destination->id, $form);
}

/** @return array<string, mixed> the OTLP body, unpacked */
function telemetryBody(Sent $request): array
{
    $body = $request->hasHeader('Content-Encoding', 'gzip') ? (string) gzdecode($request->body()) : $request->body();

    return (array) json_decode($body, true);
}

/** @return list<array<string, mixed>> every body sent of one signal */
function telemetrySent(string $signal): array
{
    return Http::recorded(fn (Sent $request) => str_ends_with($request->url(), '/v1/'.$signal))->map(fn (array $pair) => telemetryBody($pair[0]))->values()->all();
}

test('a destination is saved once it has taken one of everything it gets', function () {
    Http::fake(['otlp.example.com/*' => Http::response([])]);
    $workspace = Workspace::factory()->create();

    telemetrySave($workspace, telemetryForm(['endpoint' => 'https://otlp.example.com/v1/traces/']))->assertSessionHasNoErrors();

    $saved = OtelDestination::query()->sole();
    expect($saved->name)->toBe('otlp.example.com')->and($saved->endpoint)->toBe('https://otlp.example.com')->and($saved->headers)->toBe(['x-api-key' => 'secret-key-1'])
        ->and($saved->getRawOriginal('headers'))->not->toContain('secret-key-1');
    Http::assertSentCount(3);
    foreach (['traces', 'metrics', 'logs'] as $signal) {
        Http::assertSent(fn (Sent $r) => $r->url() === 'https://otlp.example.com/v1/'.$signal && $r->hasHeader('x-api-key', 'secret-key-1') && $r->hasHeader('Content-Type', 'application/json'));
    }
    $line = Activity::query()->where('action', 'telemetry.add')->sole();
    expect(json_encode($line->toArray()))->not->toContain('secret-key-1');
});

test('a wrong key or address is said on its own field, and nothing is saved', function (mixed $answer, string $field, string $says) {
    Http::fake(['otlp.example.com/*' => $answer]);
    $workspace = Workspace::factory()->create();

    $response = telemetrySave($workspace, telemetryForm());

    $response->assertSessionHasErrors($field);
    expect(session('errors')->first($field))->toContain($says)->not->toContain('secret-key-1')
        ->and(OtelDestination::query()->count())->toBe(0);
})->with([
    'key' => [fn () => Http::response(['message' => 'no'], 401), 'headers', 'turned the headers down (401)'],
    'path' => [fn () => Http::response('', 404), 'endpoint', 'without /v1/traces'],
    'down' => [fn () => Http::failedConnection(), 'endpoint', 'couldn’t be reached'],
    'echoed key' => [fn () => Http::response(['message' => 'bad token secret-key-1'], 400), 'endpoint', 'turned the request down (HTTP 400)'],
    'part turned away' => [fn () => Http::response(['partialSuccess' => ['rejectedSpans' => 1, 'errorMessage' => 'too old']]), 'endpoint', 'turned the traces away'],
]);

test('the page never gets a header’s value', function () {
    $workspace = Workspace::factory()->create();
    telemetryDestination($workspace);

    $this->actingAs($workspace->owner)->get($workspace->url('/monitors/telemetry'))->assertOk()->assertDontSee('secret-key-1')
        ->assertInertia(fn (Assert $page) => $page->component('workspace/Telemetry')->where('destinations.0.headers', ['x-api-key'])->where('canManage', true)->where('panel.shown', false));
});

test('an empty header keeps its value, but never for a new address', function () {
    Http::fake(['*' => Http::response([])]);
    $workspace = Workspace::factory()->create();
    $destination = telemetryDestination($workspace);
    $kept = ['headers' => [['name' => 'x-api-key', 'value' => '']]];

    telemetrySave($workspace, telemetryForm(['name' => 'Ours', ...$kept]), $destination)->assertSessionHasNoErrors();
    expect($destination->fresh()->headers)->toBe(['x-api-key' => 'secret-key-1'])->and($destination->fresh()->name)->toBe('Ours');

    telemetrySave($workspace, telemetryForm(['endpoint' => 'https://elsewhere.example.net', ...$kept]), $destination)->assertSessionHasErrors('headers.0.value');
    expect($destination->fresh()->endpoint)->toBe('https://otlp.example.com');
    Http::assertNotSent(fn (Sent $r) => str_contains($r->url(), 'elsewhere'));
});

test('addresses inside our network and headers of the request itself are refused', function () {
    Http::fake();
    $workspace = Workspace::factory()->create();

    foreach (['http://otlp.example.com', 'https://127.0.0.1', 'https://metadata.internal', 'ftp://x', 'https://user:pass@otlp.example.com'] as $address) {
        telemetrySave($workspace, telemetryForm(['endpoint' => $address]))->assertSessionHasErrors('endpoint');
    }
    telemetrySave($workspace, telemetryForm(['headers' => [['name' => 'Host', 'value' => 'x']]]))->assertSessionHasErrors('headers.0.name');
    telemetrySave($workspace, telemetryForm(['headers' => [['name' => 'x-key', 'value' => "a\r\nHost: b"]]]))->assertSessionHasErrors('headers.0.value');
    telemetrySave($workspace, telemetryForm(['traces' => false, 'metrics' => false, 'logs' => false]))->assertSessionHasErrors('traces');
    Http::assertNothingSent();
    expect(OtelDestination::query()->count())->toBe(0);
});

test('only people who can change settings touch destinations, and only their own workspace’s', function () {
    Http::fake(['*' => Http::response([])]);
    $workspace = Workspace::factory()->create();
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    $destination = telemetryDestination($workspace);
    $url = $workspace->url('/monitors/telemetry');

    telemetrySave($workspace, telemetryForm(), null, $viewer)->assertForbidden();
    telemetrySave($workspace, telemetryForm(), $destination, $viewer)->assertForbidden();
    $this->actingAs($viewer)->delete($url.'/'.$destination->id)->assertForbidden();
    $this->actingAs($viewer)->post($url.'/'.$destination->id.'/test')->assertForbidden();
    $this->actingAs($viewer)->post($url.'/machines', ['machines' => [1], 'tracer' => true])->assertForbidden();

    $other = Workspace::factory()->create();
    $this->actingAs($other->owner)->delete($other->url('/monitors/telemetry/'.$destination->id))->assertNotFound();
    $this->actingAs($other->owner)->get($url)->assertForbidden();
    expect(OtelDestination::query()->count())->toBe(1);
});

test('a destination takes some machines by tag or by name, and a machine from elsewhere is refused', function () {
    Http::fake(['*' => Http::response([])]);
    $workspace = Workspace::factory()->create();
    [$one, $two, $three] = [telemetryMachine($workspace, ['name' => 'a']), telemetryMachine($workspace, ['name' => 'b']), telemetryMachine($workspace, ['name' => 'c'])];
    $tag = $workspace->tags()->create(['name' => 'live', 'key' => 'live', 'color' => 'gray']);
    $one->tags()->attach($tag);

    telemetrySave($workspace, telemetryForm(['rules' => [['field' => 'machine', 'value' => (string) telemetryMachine()->id]]]))->assertSessionHasErrors('rules');
    telemetrySave($workspace, telemetryForm(['rules' => [['field' => 'tag', 'value' => (string) $tag->id], ['field' => 'machine', 'value' => (string) $two->id]]]))->assertSessionHasNoErrors();

    $destination = OtelDestination::query()->sole();
    expect($destination->covers($one->fresh()))->toBeTrue()->and($destination->covers($two->fresh()))->toBeTrue()->and($destination->covers($three->fresh()))->toBeFalse();
    $this->get($workspace->url('/monitors/telemetry'))->assertInertia(fn (Assert $page) => $page->where('destinations.0.machineCount', 2)->where('destinations.0.rules.0.label', 'b')->where('destinations.0.rules.1.label', 'live'));
});

test('each minute sends new log lines once, with the trace they were written in', function () {
    Http::fake(['*' => Http::response([])]);
    $workspace = Workspace::factory()->create();
    $machine = telemetryMachine($workspace);
    $destination = telemetryDestination($workspace, ['traces' => false, 'metrics' => false]);
    $line = fn (string $message, string $level = 'info') => LogEntry::query()->forceCreate([
        'machine_id' => $machine->id, 'service_key' => 'docker:serveros-shop-abcdef012345', 'service' => '/serveros-shop-abcdef012345', 'logged_at' => (int) now()->valueOf(), 'level' => $level, 'stream' => 'stdout', 'message' => $message,
    ]);
    $run = fn () => app(Sender::class)->run($destination->fresh());

    $line('from before it was connected');
    $run();
    expect(telemetrySent('logs'))->toBe([]);

    $line('card declined trace_id=4bf92f3577b34da6a3ce929d0e0e4736 span_id=00f067aa0ba902b7', 'error');
    $run();
    $run();
    $run();

    $sent = telemetrySent('logs');
    expect($sent)->toHaveCount(1)
        ->and(collect($sent[0]['resourceLogs'][0]['resource']['attributes'])->pluck('value.stringValue', 'key')->all())->toMatchArray(['service.name' => 'shop', 'host.name' => 'web-1'])
        ->and($sent[0]['resourceLogs'][0]['scopeLogs'][0]['logRecords'])->toHaveCount(1)
        ->and($sent[0]['resourceLogs'][0]['scopeLogs'][0]['logRecords'][0])->toMatchArray(['severityText' => 'ERROR', 'traceId' => '4bf92f3577b34da6a3ce929d0e0e4736', 'spanId' => '00f067aa0ba902b7'])
        ->and($destination->fresh()->signal('logs'))->toMatchArray(['count' => 1, 'error' => null]);
});

test('log lines wait out an outage at the other end, and a turned down key isn’t tried every minute', function () {
    $up = false;
    Http::fake(['*' => function () use (&$up) {
        return $up ? Http::response([]) : Http::response(['message' => 'expired'], 401);
    }]);
    $workspace = Workspace::factory()->create();
    $machine = telemetryMachine($workspace);
    $destination = telemetryDestination($workspace, ['traces' => false, 'metrics' => false]);
    $run = fn () => app(Sender::class)->run($destination->fresh());
    $run();
    LogEntry::query()->forceCreate(['machine_id' => $machine->id, 'service_key' => 'systemd:nginx', 'service' => 'nginx', 'logged_at' => (int) now()->valueOf(), 'level' => 'info', 'stream' => 'stdout', 'message' => 'hello']);
    $run();
    $run();
    expect($destination->fresh()->signal('logs')['error'])->toContain('401');
    Http::assertSentCount(1);

    $this->travel(2)->minutes();
    $run();
    Http::assertSentCount(1);

    $up = true;
    $this->travel(10)->minutes();
    $run();
    expect(collect(telemetrySent('logs'))->last()['resourceLogs'][0]['scopeLogs'][0]['logRecords'][0]['body'])->toBe(['stringValue' => 'hello'])
        ->and($destination->fresh()->signal('logs')['error'])->toBeNull();
});

test('a finished deploy is a trace with a span for each step, without the repository’s sign-in', function () {
    Http::fake(['*' => Http::response([])]);
    $workspace = Workspace::factory()->create();
    $machine = telemetryMachine($workspace);
    $destination = telemetryDestination($workspace, ['metrics' => false, 'logs' => false]);
    app(Sender::class)->run($destination);

    $job = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'kind' => 'deploy', 'service' => 'shop', 'state' => 'queued', 'log' => ['PASSWORD=hunter2'],
        'command' => ['job' => ['type' => 'deploy', 'service' => 'shop', 'repo' => 'https://x-token:ghp_abc@github.com/acme/shop', 'commit' => str_repeat('a', 40), 'env' => ['DB_PASSWORD' => 'hunter2']]],
    ]);
    foreach (['clone', 'build', 'health'] as $phase) {
        $this->travel(5)->seconds();
        $job->update(['state' => 'running', 'phase' => $phase]);
    }
    $this->travel(5)->seconds();
    $job->update(['state' => 'failed', 'error' => ['phase' => 'health', 'message' => 'secret in here'], 'finished_at' => now()]);
    $this->travel(2)->minutes();
    app(Sender::class)->run($destination->fresh());
    app(Sender::class)->run($destination->fresh());

    $sent = telemetrySent('traces');
    $spans = $sent[0]['resourceSpans'][0]['scopeSpans'][0]['spans'];
    expect($sent)->toHaveCount(1)
        ->and(array_column($spans, 'name'))->toBe(['deploy shop', 'clone', 'build', 'health'])
        ->and($spans[0]['traceId'])->toBe(str_replace('-', '', $job->id))
        ->and($spans[1]['parentSpanId'])->toBe($spans[0]['spanId'])
        ->and($spans[0]['status'])->toBe(['code' => 2, 'message' => 'Failed at health'])
        ->and(json_encode($sent))->toContain('https:\/\/github.com\/acme\/shop')->not->toContain('ghp_abc')->not->toContain('hunter2')->not->toContain('secret in here');
});

test('what a service said is kept with the destination, without the key it was sent', function () {
    Http::fake(['*' => Http::response(['message' => 'bad token secret-key-1'], 400)]);
    $workspace = Workspace::factory()->create();
    telemetryMachine($workspace);
    $destination = telemetryDestination($workspace, ['traces' => false, 'logs' => false]);

    app(Sender::class)->run($destination);

    expect($destination->fresh()->signal('metrics')['error'])->toBe('otlp.example.com answered 400: bad token …');
});

test('metrics cover the machines the destination takes', function () {
    Http::fake(['*' => Http::response([])]);
    $workspace = Workspace::factory()->create();
    $one = telemetryMachine($workspace, ['name' => 'in']);
    telemetryMachine($workspace, ['name' => 'out']);

    app(Sender::class)->run(telemetryDestination($workspace, ['traces' => false, 'logs' => false, 'applies_to' => [['field' => 'machine', 'value' => (string) $one->id]]]));

    $sent = json_encode(telemetrySent('metrics'));
    expect($sent)->toContain('"in"')->not->toContain('"out"');
});

test('a test can be sent again, and is recorded', function () {
    Http::fakeSequence()->push([])->push(['message' => 'expired'], 401);
    $workspace = Workspace::factory()->create();
    $destination = telemetryDestination($workspace, ['metrics' => false, 'logs' => false]);
    $url = $workspace->url('/monitors/telemetry/'.$destination->id.'/test');

    $this->actingAs($workspace->owner)->post($url)->assertRedirect();
    $this->post($url)->assertRedirect();

    Http::assertSentCount(2);
    expect(Activity::query()->where('action', 'telemetry.test')->count())->toBe(1);
});

test('a paused destination, or one in a workspace that isn’t active, is sent nothing', function () {
    Http::fake();
    $workspace = Workspace::factory()->create();
    telemetryMachine($workspace);
    $destination = telemetryDestination($workspace, ['paused' => true]);
    $this->artisan('telemetry:send')->assertSuccessful();
    Http::assertNothingSent();

    Http::fake(['*' => Http::response([])]);
    $this->actingAs($workspace->owner)->patch($workspace->url('/monitors/telemetry/'.$destination->id.'/pause'), ['paused' => false])->assertRedirect();
    $this->artisan('telemetry:send')->assertSuccessful();
    Http::assertSent(fn (Sent $r) => str_ends_with($r->url(), '/v1/metrics'));
});

test('turning app traces on sends the collector out, and its keys go only in its settings', function () {
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    $workspace = Workspace::factory()->create();
    $machine = telemetryMachine($workspace);
    $all = 'otlp_http/d'.telemetryDestination($workspace)->id;
    $logs = 'otlp_http/d'.telemetryDestination($workspace, ['name' => 'Logs only', 'endpoint' => 'https://logs.example.com', 'traces' => false, 'metrics' => false])->id;
    telemetryDestination($workspace, ['name' => 'Paused', 'endpoint' => 'https://paused.example.com', 'paused' => true]);

    $this->actingAs($workspace->owner)->post($workspace->url('/monitors/telemetry/machines'), ['machines' => [$machine->id], 'tracer' => true])->assertRedirect()->assertSessionHasNoErrors();

    $collector = OtelCollector::query()->sole();
    $job = DaemonJob::query()->sole();
    $files = (array) $job->command['job']['files'];
    $config = Yaml::parse($files['collector.yaml']);
    $compose = Yaml::parse($files['compose.yaml']);
    expect($job->service)->toBe(Collectors::SERVICE)->and($job->trigger)->toBe('telemetry')
        ->and($collector->tracer)->toBeTrue()->and($collector->getRawOriginal('token'))->not->toContain('sotel_')
        ->and(implode($files))->not->toContain('secret-key-1')->not->toContain($collector->token)
        ->and(array_values((array) $job->command['job']['env']))->toContain('secret-key-1', $collector->token)
        ->and(array_keys($config['exporters']))->toBe(['nop', 'otlp_http/panel', $all, $logs])
        ->and($config['service']['pipelines']['traces']['exporters'])->toContain($all)->not->toContain($logs)
        ->and($config['service']['pipelines']['logs']['exporters'])->toBe([$all, $logs])
        ->and(array_keys($compose['services']))->toBe(['collector', 'tracer'])
        ->and(collect($compose['services']['collector']['ports'])->every(fn (string $port) => str_starts_with($port, '127.0.0.1:') || str_starts_with($port, '${DOCKER_BRIDGE}:')))->toBeTrue()
        ->and(Activity::query()->where('action', 'telemetry.collector_on')->count())->toBe(1);

    // Saving the same again does nothing.
    $this->post($workspace->url('/monitors/telemetry/machines'), ['machines' => [$machine->id], 'tracer' => true]);
    expect(DaemonJob::query()->count())->toBe(1);
});

test('the tracer looks at every app on the machine, whoever deployed it, and not at the collector', function () {
    $workspace = Workspace::factory()->create();
    $collector = (new OtelCollector)->forceFill(['tracer' => true, 'token' => 'x']);
    $collector->setRelation('workspace', $workspace);
    $files = (array) CollectorConfig::job($collector, telemetryMachine($workspace), OtelDestination::query()->get())['files'];
    $tracer = Yaml::parse($files['tracer.yaml']);

    expect($tracer['discovery']['instrument'])->toContain(['container_name' => '*'], ['exe_path' => '*/php-fpm*'])
        ->and($tracer['discovery']['exclude_instrument'])->toContain(['container_name' => 'serveros-serveros-telemetry*'])
        ->and($tracer['ebpf']['buffer_sizes']['tcp'])->toBe(8192)
        ->and(implode(Yaml::parse($files['collector.yaml'])['processors']['filter/exports']['traces']['span']))->toContain('== 9229');
});

test('nothing is watched from outside unless that was turned on', function () {
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    $workspace = Workspace::factory()->create();
    [$picked, $left] = [telemetryMachine($workspace), telemetryMachine($workspace, ['name' => 'left-alone'])];

    $this->actingAs($workspace->owner)->post($workspace->url('/monitors/telemetry/machines'), ['machines' => [$picked->id], 'tracer' => false])->assertSessionHasNoErrors();
    $this->artisan('telemetry:send', ['--collectors' => true])->assertSuccessful();

    $files = (array) DaemonJob::query()->sole()->command['job']['files'];
    expect(OtelCollector::query()->sole()->machine_id)->toBe($picked->id)
        ->and($files)->not->toHaveKey('tracer.yaml')
        ->and(array_keys(Yaml::parse($files['compose.yaml'])['services']))->toBe(['collector'])
        ->and($left->fresh()->otelCollector)->toBeNull();
});

test('a machine without Docker, or too old for the tracer, says so', function () {
    Http::fake();
    $workspace = Workspace::factory()->create();
    $none = telemetryMachine($workspace, ['name' => 'bare', 'inventory' => ['services' => [['key' => 'systemd:nginx.service', 'name' => 'nginx']]]]);
    $old = telemetryMachine($workspace, ['name' => 'old', 'facts' => ['docker_version' => null, 'kernel' => '4.19.0']]);
    $unscanned = telemetryMachine($workspace, ['name' => 'new', 'inventory' => null]);
    $url = $workspace->url('/monitors/telemetry/machines');

    $this->actingAs($workspace->owner)->post($url, ['machines' => [$none->id, $old->id], 'tracer' => true])->assertRedirect();

    expect(OtelCollector::query()->count())->toBe(0)
        ->and(Collectors::refusal($none, false))->toContain('no Docker')
        ->and(Collectors::refusal($old, true))->toContain('5.8')
        ->and(Collectors::refusal($old, false))->toBeNull()
        ->and(Collectors::refusal($unscanned, true))->toBeNull();
    $this->get($workspace->url('/monitors/telemetry'))->assertInertia(fn (Assert $page) => $page
        ->where('machines.0.docker', false)->where('machines.1.docker', true)->where('machines.2.docker', true));
    Http::assertNothingSent();
});

test('a collector goes out again when what it sends to changes, and not otherwise', function () {
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202), '*' => Http::response([])]);
    $workspace = Workspace::factory()->create();
    $machine = telemetryMachine($workspace);
    app(Collectors::class)->turnOn($machine, $workspace->owner, false);
    $done = fn () => DaemonJob::query()->update(['state' => 'succeeded', 'finished_at' => now()]);
    $done();

    $this->artisan('telemetry:send', ['--collectors' => true])->assertSuccessful();
    expect(DaemonJob::query()->count())->toBe(1);

    telemetrySave($workspace, telemetryForm())->assertSessionHasNoErrors();
    expect(DaemonJob::query()->count())->toBe(2);
    $done();

    // A change only in a mounted file: Compose replaces the container for its label.
    $label = fn () => Yaml::parse(DaemonJob::query()->findOrFail(OtelCollector::query()->sole()->job_id)->command['job']['files']['compose.yaml'])['services']['collector']['labels']['serveros.settings'];
    $was = $label();
    telemetrySave($workspace, telemetryForm(['logs' => false]), OtelDestination::query()->sole())->assertSessionHasNoErrors();
    expect(DaemonJob::query()->count())->toBe(3)->and($label())->not->toBe($was);
    $done();

    // Another name for the same place changes nothing on the machine.
    telemetrySave($workspace, telemetryForm(['name' => 'Renamed', 'logs' => false]), OtelDestination::query()->sole())->assertSessionHasNoErrors();
    expect(DaemonJob::query()->count())->toBe(3);

    $this->actingAs($workspace->owner)->delete($workspace->url('/monitors/telemetry/'.OtelDestination::query()->sole()->id))->assertRedirect();
    expect(DaemonJob::query()->count())->toBe(4);
});

test('a deploy on a machine with a collector is told where to send, unless the app has its own', function () {
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    $workspace = Workspace::factory()->create();
    $machine = telemetryMachine($workspace);
    $deploy = fn (string $app, string $env = '') => test()->actingAs($workspace->owner)->postJson($workspace->url("/machines/{$machine->id}/deploy"), [
        'template' => 'auto-build', 'service' => $app, 'repo' => 'https://github.com/acme/'.$app, 'commit' => str_repeat('a', 40), 'extra_env' => $env, 'free_address' => false,
    ])->assertAccepted();
    $env = fn (string $app): array => (array) collect(Http::recorded())->map(fn (array $pair) => $pair[0]->data()['command']['job'] ?? [])->last(fn (array $job) => ($job['service'] ?? null) === $app)['env'];

    $deploy('before');
    expect(array_filter(array_keys($env('before')), fn ($name) => str_starts_with((string) $name, 'OTEL_')))->toBe([]);

    // As soon as the collector is up: with no app told about it yet, it may have had nothing to send.
    app(Collectors::class)->turnOn($machine, $workspace->owner, false);
    $deploy('early');
    expect($env('early'))->not->toHaveKey('OTEL_SERVICE_NAME');
    DaemonJob::query()->where('service', Collectors::SERVICE)->update(['state' => 'succeeded', 'finished_at' => now()]);
    expect($machine->otelCollector()->sole()->seen_at)->toBeNull();
    $deploy('shop', 'A=1');
    expect($env('shop'))->toMatchArray(['A' => '1', 'OTEL_SERVICE_NAME' => 'shop', 'OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://172.17.0.1:14318', 'OTEL_EXPORTER_OTLP_PROTOCOL' => 'http/protobuf'])
        ->and(DaemonJob::query()->where('service', 'shop')->sole()->command['job']['env'])->not->toHaveKey('OTEL_SERVICE_NAME');

    $deploy('own', 'OTEL_EXPORTER_OTLP_ENDPOINT=https://mine.example.com');
    expect($env('own'))->toHaveKey('OTEL_EXPORTER_OTLP_ENDPOINT', 'https://mine.example.com')->not->toHaveKey('OTEL_SERVICE_NAME');
    $deploy('off', 'OTEL_SDK_DISABLED=true');
    expect($env('off'))->toHaveKey('OTEL_SDK_DISABLED', 'true')->not->toHaveKey('OTEL_EXPORTER_OTLP_ENDPOINT');
});

test('a collector that failed to start says why, and removing it on the machine turns it off here', function () {
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    $workspace = Workspace::factory()->create();
    $machine = telemetryMachine($workspace);
    $collector = app(Collectors::class)->turnOn($machine, $workspace->owner, false);
    $report = fn (string $id, array $payload) => test()->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', ['envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => ['job_id' => $id, ...$payload]]]], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();

    $report((string) $collector->job_id, ['state' => 'failed', 'error' => ['phase' => 'start', 'message' => 'port 14318 is taken']]);
    expect($collector->fresh()->error)->toBe('port 14318 is taken');
    $this->actingAs($workspace->owner)->get($workspace->url('/monitors/telemetry'))->assertInertia(fn (Assert $page) => $page->where('machines.0.collector.state', 'failed')->where('machines.0.collector.error', 'port 14318 is taken'));

    $machine->forceFill(['inventory' => ['services' => [['key' => 'docker:serveros-serveros-telemetry-collector-1', 'name' => 'serveros-serveros-telemetry-collector-1', 'details' => ['compose_project' => 'serveros-serveros-telemetry']]]]])->save();
    $this->travel(1)->minutes();
    $machine->forceFill(['last_seen_at' => now()])->save();
    $this->delete($workspace->url('/monitors/telemetry/machines'), ['machines' => [$machine->id]])->assertRedirect();
    expect(OtelCollector::query()->count())->toBe(0)->and(DaemonJob::query()->where('kind', 'service_remove')->count())->toBe(1);
});

test('self-hosted, an address on the network says which setting allows it, and only whoever runs the panel sends its own', function () {
    config(['serveros.edition' => 'self-hosted']);
    Http::fake(['*' => Http::response([])]);
    $workspace = Workspace::factory()->create();
    $form = telemetryForm(['endpoint' => 'http://10.0.0.5:4318']);
    telemetrySave($workspace, $form)->assertSessionHasErrors('endpoint');
    expect(session('errors')->first('endpoint'))->toContain('MONITORS_ALLOW_PRIVATE=true');
    Http::assertNothingSent();

    config(['monitors.allow_private' => true]);
    telemetrySave($workspace, [...$form, 'panel' => true])->assertSessionHasNoErrors();
    expect(OtelDestination::query()->sole()->panel)->toBeTrue();

    $manager = User::factory()->create();
    $second = Workspace::factory()->create();
    $second->members()->attach($manager, ['role' => 'admin']);
    telemetrySave($second, [...$form, 'panel' => true], null, $manager)->assertSessionHasErrors('panel');
    telemetrySave($second, $form, null, $manager)->assertSessionHasNoErrors();
});
