<?php

use App\Models\DaemonJob;
use App\Models\LogEntry;
use App\Models\Machine;
use App\Models\OtelCall;
use App\Models\OtelCollector;
use App\Models\OtelDestination;
use App\Models\OtelRequest;
use App\Models\OtelSeries;
use App\Models\OtelTrace;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Explore\Ask;
use App\Support\Otel\CollectorConfig;
use App\Support\Otel\Metrics;
use App\Support\Otel\OldReadings;
use App\Support\Otel\Otlp;
use App\Support\Otel\PanelEvents;
use App\Support\Otel\PanelRecorder;
use App\Support\Otel\Sender;
use App\Support\Otel\TraceCharts;
use App\Support\Otel\TraceIngest;
use App\Support\Otel\TraceReport;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Yaml\Yaml;

const TRACE = '4bf92f3577b34da6a3ce929d0e0e4736';

function tracesCollector(?Workspace $workspace = null, string $name = 'web-1'): OtelCollector
{
    $workspace ??= Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => $name]);
    $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now()])->save();

    return tap((new OtelCollector)->forceFill(['workspace_id' => $workspace->id, 'machine_id' => $machine->id]))->save();
}

/** @param  array<string, mixed>  $more */
function tracesSpan(string $id, ?string $parent, string $name, int $kind, int $from, int $ms, array $more = []): array
{
    return Otlp::span(['trace' => TRACE, 'id' => str_pad($id, 16, '0', STR_PAD_LEFT), 'parent' => $parent === null ? null : str_pad($parent, 16, '0', STR_PAD_LEFT), 'name' => $name, 'kind' => $kind,
        'start' => (int) now()->valueOf() + $from, 'end' => (int) now()->valueOf() + $from + $ms, ...$more]);
}

/** @param  list<array<string, mixed>>  $spans */
function tracesPost(OtelCollector $collector, string $app, array $spans, ?string $token = null): TestResponse
{
    return test()->withToken($token ?? $collector->token)->postJson('/api/otel/v1/traces', ['resourceSpans' => [[
        'resource' => ['attributes' => Otlp::attributes(['service.name' => $app])], 'scopeSpans' => [['spans' => $spans]],
    ]]]);
}

/** Three calls an app made, one of them failed. */
function tracesCalled(OtelCollector $collector, string $app, string $name, array $to): void
{
    foreach ([['STATUS_CODE_UNSET', 2], ['STATUS_CODE_ERROR', 1]] as [$status, $n]) {
        test()->withToken($collector->token)->postJson('/api/otel/v1/metrics', ['resourceMetrics' => [['scopeMetrics' => [['metrics' => [['name' => 'serveros.calls.duration', 'histogram' => ['dataPoints' => [[
            'attributes' => Otlp::attributes(['service.name' => $app, 'span.name' => $name, 'status.code' => $status, ...$to]),
            'timeUnixNano' => Otlp::nanos((int) now()->valueOf()), 'count' => (string) $n, 'sum' => 30 * $n, 'bucketCounts' => array_map(strval(...), [0, 0, 0, $n, 0, 0, 0, 0, 0, 0, 0, 0]),
        ]]]]]]]]]])->assertOk();
    }
}

/** @param  list<int>  $buckets */
function tracesCount(OtelCollector $collector, string $app, string $route, array $buckets, bool $failed = false): TestResponse
{
    return test()->withToken($collector->token)->postJson('/api/otel/v1/metrics', ['resourceMetrics' => [[
        'resource' => ['attributes' => []],
        'scopeMetrics' => [['metrics' => [['name' => 'serveros.requests.duration', 'histogram' => ['dataPoints' => [[
            'attributes' => Otlp::attributes(['service.name' => $app, 'span.name' => $route, 'http.response.status_code' => $failed ? '502' : '200', 'status.code' => $failed ? 'STATUS_CODE_ERROR' : 'STATUS_CODE_UNSET']),
            'timeUnixNano' => Otlp::nanos((int) now()->valueOf()), 'count' => (string) array_sum($buckets), 'sum' => 10 * array_sum($buckets), 'bucketCounts' => array_map(strval(...), $buckets),
        ]]]]]]],
    ]]]);
}

test('a collector signs in with its own token, and nothing else gets in', function () {
    $collector = tracesCollector();

    tracesPost($collector, 'shop', [], 'sotel_wrong')->assertUnauthorized();
    $this->flushHeaders()->postJson('/api/otel/v1/traces', [])->assertUnauthorized();
    $signedIn = ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$collector->token];
    $this->call('POST', '/api/otel/v1/traces', server: $signedIn, content: 'not json')->assertStatus(400);
    $this->withToken($collector->token)->postJson('/api/otel/v1/logs', [])->assertNotFound();
    // A small body that unpacks to far more than one may be.
    $this->call('POST', '/api/otel/v1/traces', server: [...$signedIn, 'HTTP_CONTENT_ENCODING' => 'gzip'], content: (string) gzencode(str_repeat(' ', 9_000_000)))->assertStatus(400);
    expect($collector->fresh()->seen_at)->toBeNull();

    tracesPost($collector, 'shop', [tracesSpan('1', null, 'GET /', 2, 0, 5)])->assertOk();
    expect($collector->fresh()->seen_at)->not->toBeNull()->and($collector->fresh()->trace_at)->not->toBeNull();

    $token = $collector->token;
    $collector->delete();
    tracesPost($collector, 'shop', [], $token)->assertUnauthorized();
});

test('a trace is kept without what names a person or signs one in', function () {
    $collector = tracesCollector();

    tracesPost($collector, 'shop', [tracesSpan('1', null, 'GET /cart?email=a@b.co', 2, 0, 20, ['attributes' => [
        'http.request.method' => 'GET', 'url.full' => 'https://amy:pw@shop.example.com/cart?token=t0k3n#x', 'url.query' => 'token=t0k3n', 'http.request.header.cookie' => 'sid=1',
        'user.email' => 'amy@example.com', 'client.address' => '203.0.113.9', 'app.api_key' => 'k3y', 'db.query.parameter.0' => 'amy',
    ]])])->assertOk();

    $trace = OtelTrace::query()->sole();
    expect($trace->name)->toBe('GET /cart')
        ->and($trace->spans[0]['attributes'])->toBe(['http.request.method' => 'GET', 'url.full' => 'https://shop.example.com/cart']);
});

test('a query is kept without its values, however the app wrote it', function (string $sql, string $kept) {
    $collector = tracesCollector();
    tracesPost($collector, 'shop', [tracesSpan('1', null, 'SELECT users', 3, 0, 5, ['attributes' => ['db.query.text' => $sql]])]);

    expect(OtelTrace::query()->sole()->spans[0]['attributes']['db.query.text'])->toBe($kept);
})->with([
    ["select * from users where email = 'amy@b.co' and id = 42 limit 1", 'select * from users where email = ? and id = ? limit ?'],
    ['select "t1"."id" from "t1" where id = $1 and price > 9.99', 'select "t1"."id" from "t1" where id = $1 and price > ?'],
    ["insert into notes values ('it''s', 'a\\'b', 'cut of", 'insert into notes values (?, ?, ?'],
    ['select * from utf8mb4_table where a = ?', 'select * from utf8mb4_table where a = ?'],
]);

test('spans that come in later join their trace, and the request names it', function () {
    $this->freezeTime();
    $collector = tracesCollector();
    // The tracer wraps a request in the time it waited; those say nothing.
    tracesPost($collector, 'shop', [tracesSpan('3', '9', 'SELECT products', 3, 5, 10)]);
    tracesPost($collector, 'shop', [tracesSpan('1', null, 'GET /products', 2, 0, 40), tracesSpan('9', '1', 'processing', 1, 1, 38)]);
    tracesPost($collector, 'shop', [tracesSpan('4', '1', 'GET api', 3, 20, 15, ['error' => 'timed out'])]);

    $trace = OtelTrace::query()->sole();
    expect($trace->name)->toBe('GET /products')->and($trace->error)->toBeTrue()->and($trace->entry)->toBeTrue()
        ->and($trace->duration_us)->toBe(40000);
});

test('what went wrong is kept in one line that’s the same each time', function (array $spans, ?string $said) {
    $collector = tracesCollector();
    tracesPost($collector, 'shop', $spans);
    expect(OtelTrace::query()->sole()->failure)->toBe($said);
})->with([
    'nothing' => [fn () => [tracesSpan('1', null, 'GET /', 2, 0, 5)], null],
    'the deepest exception' => [fn () => [
        tracesSpan('1', null, 'GET /cart', 2, 0, 50, ['error' => 'Internal Server Error', 'attributes' => ['http.response.status_code' => 500]]),
        tracesSpan('2', '1', 'GET stock', 3, 5, 30, ['error' => 'x', 'events' => [['name' => 'exception', 'at' => (int) now()->valueOf(), 'attributes' => ['exception.type' => 'App\\Errors\\OutOfStock', 'exception.message' => "Item 48213 of order 3f2504e0-4f89-11d3-9a0c-0305e82c3301 is gone\nat line 2"]]]]),
    ], 'OutOfStock: Item … of order … is gone'],
    'only a message, with an address in it' => [fn () => [tracesSpan('1', null, 'GET /', 2, 0, 5, ['error' => 'POST https://api.example.com/pay?key=s3cret timed out after 30s'])], 'POST https://api.example.com/pay timed out after 30s'],
    'only a status' => [fn () => [tracesSpan('1', null, 'GET /', 2, 0, 5, ['error' => '', 'attributes' => ['http.response.status_code' => 502]])], 'Answered with 502'],
]);

test('a workspace keeps so many new traces a day, and a kept one still grows', function () {
    config(['otel.traces_per_day' => 1]);
    $collector = tracesCollector();
    $other = array_map(fn (array $span) => [...$span, 'traceId' => str_repeat('b', 32)], [tracesSpan('1', null, 'GET /b', 2, 0, 5)]);

    tracesPost($collector, 'shop', [tracesSpan('1', null, 'GET /a', 2, 0, 5)]);
    tracesPost($collector, 'shop', $other);
    tracesPost($collector, 'shop', [tracesSpan('2', '1', 'SELECT', 3, 1, 2)]);

    expect(OtelTrace::query()->sole()->name)->toBe('GET /a')->and(OtelTrace::query()->sole()->span_count)->toBe(2);
    $this->travel(1)->days();
    tracesPost($collector, 'shop', $other);
    expect(OtelTrace::query()->count())->toBe(2);
});

test('a send with many traces in it asks the database as little as one with a single trace', function () {
    $collector = tracesCollector();
    $other = tracesCollector($collector->workspace, 'web-2');
    $many = fn (string $id, ?string $parent, string $name) => array_map(fn (int $i) => [...tracesSpan($id, $parent, $name.$i, 2, $i, 5), 'traceId' => str_pad((string) $i, 32, 'a', STR_PAD_LEFT)], range(1, 60));
    $asked = function (array $spans) use ($collector): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        tracesPost($collector, 'shop', $spans)->assertOk();
        DB::disableQueryLog();

        return count(array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'otel_traces')));
    };
    // The same trace on another machine is its own row, and stays as it was.
    tracesPost($other, 'api', $many('7', null, 'GET /api/'))->assertOk();

    expect($asked([tracesSpan('1', null, 'GET /', 2, 0, 5)]))->toBe(2)
        ->and($asked($many('1', null, 'GET /')))->toBe(2)
        // Half of these are here already, half are new.
        ->and($asked([...array_slice($many('2', '1', 'SELECT '), 0, 30), ...array_map(fn (array $span) => [...$span, 'traceId' => strrev($span['traceId'])], array_slice($many('3', null, 'POST /'), 0, 30))]))->toBe(4);

    $rows = OtelTrace::query()->where('machine_id', $collector->machine_id);
    expect($rows->clone()->count())->toBe(91)
        ->and($rows->clone()->where('span_count', 2)->pluck('name')->sort(SORT_NATURAL)->values()->all())->toBe(array_map(fn (int $i) => 'GET /'.$i, range(1, 30)))
        ->and(OtelTrace::query()->where('machine_id', $other->machine_id)->where('span_count', 1)->where('service', 'api')->count())->toBe(60);
});

test('two sends with parts of the same trace at the same moment both count', function () {
    $collector = tracesCollector();
    $sent = false;
    // The other send saves its part just after this one has looked and found nothing.
    DB::listen(function ($query) use ($collector, &$sent): void {
        if (! $sent && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'otel_traces')) {
            $sent = true;
            TraceIngest::traces($collector, ['resourceSpans' => [['scopeSpans' => [['spans' => [tracesSpan('1', null, 'GET /cart', 2, 0, 40)]]]]]]);
        }
    });

    tracesPost($collector, 'shop', [tracesSpan('2', '1', 'SELECT carts', 3, 5, 10), [...tracesSpan('5', null, 'GET /b', 2, 0, 5), 'traceId' => str_repeat('b', 32)]])->assertOk();

    expect(OtelTrace::query()->where('trace_id', TRACE)->sole())->name->toBe('GET /cart')->span_count->toBe(2)
        ->and(OtelTrace::query()->where('trace_id', str_repeat('b', 32))->sole()->name)->toBe('GET /b');
});

test('a trace whose spans only point at each other doesn’t lose the others in its send', function () {
    $collector = tracesCollector();
    tracesPost($collector, 'shop', [tracesSpan('1', '2', 'GET /a', 2, 0, 5), tracesSpan('2', '1', 'GET /b', 2, 1, 5), [...tracesSpan('5', null, 'GET /c', 2, 0, 5), 'traceId' => str_repeat('b', 32)]])->assertOk();

    expect(OtelTrace::query()->pluck('name')->sort()->values()->all())->toBe(['GET /a', 'GET /c']);
});

test('the page adds every request up by app and by route, across machines', function () {
    $workspace = Workspace::factory()->create();
    [$one, $two] = [tracesCollector($workspace), tracesCollector($workspace, 'web-2')];
    tracesCount($one, 'shop', 'GET /', [0, 110, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0])->assertOk();
    tracesCount($one, 'shop', 'GET /', [0, 0, 0, 0, 0, 0, 0, 10, 0, 0, 0, 0], true);
    tracesCount($two, 'shop', 'POST /pay', [0, 0, 0, 0, 100, 0, 0, 0, 0, 0, 0, 0]);
    tracesCount($two, 'mail', 'job SendReceipt', [5, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0]);
    tracesCount(tracesCollector(), 'theirs', 'GET /', [9, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0]);
    // Kept by the status it was answered with too.
    expect(OtelRequest::query()->where('machine_id', $one->machine_id)->orderBy('status')->get()->map->only(['status', 'requests', 'errors', 'b2', 'b8'])->all())->toBe([
        ['status' => 200, 'requests' => 110, 'errors' => 0, 'b2' => 110, 'b8' => 0], ['status' => 502, 'requests' => 10, 'errors' => 10, 'b2' => 0, 'b8' => 10],
    ]);

    $url = $workspace->url('/monitors/traces');
    $this->actingAs($workspace->owner)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->component('workspace/Traces')
        ->where('totals.requests', 225)->where('totals.errors', 10)->where('collectors', 2)
        ->has('services', 2)->where('services.0.service', 'shop')->where('services.0.requests', 220)->where('services.0.machines', ['web-1', 'web-2'])
        ->has('chart', 96)->where('chart.95.requests', 225)
        ->where('when', ['range' => '24h'])->where('view', 'overview')->where('traces', [])->where('map', null)->has('charts', 7)->has('sources', 3));
    $this->get($url.'?app=shop&range=1h')->assertInertia(fn (Assert $page) => $page->where('totals.requests', 220)
        ->has('routes', 2)->where('routes.0.name', 'GET /')->where('routes.0.p50', fn ($ms) => $ms > 5 && $ms <= 10)->where('routes.0.p95', fn ($ms) => $ms > 500 && $ms <= 1000));

    // The next five minutes are their own row; an hour later they're out of the last hour.
    $this->travel(2)->hours();
    $this->get($url.'?range=1h')->assertInertia(fn (Assert $page) => $page->where('totals.requests', 0)->where('totals.p95', null));
});

test('a page with nothing on it says why, when the machine has nothing to trace', function () {
    $collector = tracesCollector();
    $url = $collector->workspace->url('/monitors/traces');
    $says = function (?string $why, array $services, bool $tracer = true) use ($collector, $url) {
        $collector->forceFill(['tracer' => $tracer])->save();
        $collector->machine->forceFill(['inventory' => ['services' => $services]])->save();
        $this->actingAs($collector->workspace->owner)->get($url)->assertInertia(fn (Assert $page) => $page->where('collectors', 1)->where('waiting', $why));
    };
    $own = ['key' => 'docker:serveros-serveros-telemetry-collector-1', 'name' => 'serveros-serveros-telemetry-collector-1'];
    $caddy = ['key' => 'systemd:caddy.service', 'name' => 'caddy'];

    $says('apps', [$own, $caddy]);
    $says(null, [$own, ['key' => 'docker:shop-web-1', 'name' => 'shop-web-1']]);
    $says(null, [$own, $caddy, ['key' => 'systemd:php8.4-fpm.service', 'name' => 'php']]);
    $says('opentelemetry', [['key' => 'docker:shop-web-1', 'name' => 'shop-web-1']], tracer: false);
});

test('every part of the page has charts that can be drawn, for one app and for all of them', function (string $view, bool $one) {
    $collector = tracesCollector();
    tracesCount($collector, 'shop', 'GET /', [0, 5, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0]);
    $url = $collector->workspace->url('/monitors/traces?view='.$view.($one ? '&app=shop' : ''));
    $charts = [];
    $this->actingAs($collector->workspace->owner)->get($url)->assertOk()->assertInertia(function (Assert $page) use ($view, &$charts) {
        $page->where('view', $view)->has('charts');
        $charts = $page->toArray()['props']['charts'];
    });

    expect($charts === [])->toBe(in_array($view, ['traces', 'map'], true));
    foreach ($charts as $tile) {
        $this->postJson($collector->workspace->url('/monitors/explore'), ['query' => $tile['query'], 'filters' => $one ? [['field' => 'app', 'op' => '==', 'value' => 'shop']] : []])->assertOk()->assertJsonPath('left', []);
    }
})->with(TraceCharts::VIEWS)->with([true, false]);

test('the page can be looked at between two times, and a link that makes no sense shows the last day', function () {
    $collector = tracesCollector();
    tracesCount($collector, 'shop', 'GET /', [0, 5, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0]);
    $this->travel(3)->hours();
    $url = $collector->workspace->url('/monitors/traces');
    $at = now()->getTimestamp();

    $this->actingAs($collector->workspace->owner)->get($url.'?from='.($at - 4 * 3600).'&to='.($at - 2 * 3600))
        ->assertInertia(fn (Assert $page) => $page->where('totals.requests', 5)->where('when', ['from' => $at - 4 * 3600, 'to' => $at - 2 * 3600]));
    $this->get($url.'?from='.($at - 3600).'&to='.$at)->assertInertia(fn (Assert $page) => $page->where('totals.requests', 0));
    $this->get($url.'?range=9y')->assertOk()->assertInertia(fn (Assert $page) => $page->where('when', ['range' => '24h'])->where('totals.requests', 5));
    $this->get($url.'?from='.$at.'&to='.($at - 60))->assertOk()->assertInertia(fn (Assert $page) => $page->where('when', ['range' => '24h']));
});

test('what an app calls is counted by what it was, and drawn as a map', function () {
    $collector = tracesCollector();
    tracesCount($collector, 'shop', 'GET /', [0, 5, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0]);
    tracesCount($collector, 'stock', 'GET /stock', [0, 7, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0]);
    tracesCalled($collector, 'shop', 'SELECT items', ['db.system.name' => 'postgresql', 'server.address' => '10.0.0.4']);
    // One app calls another by its container's name, and itself.
    tracesCalled($collector, 'shop', 'GET', ['server.address' => 'serveros-stock-abcdef012345']);
    tracesCalled($collector, 'shop', 'GET', ['http.host' => 'shop:3000']);
    tracesCalled($collector, 'worker', 'publish', ['messaging.system' => 'rabbitmq']);
    tracesCalled($collector, 'worker', 'POST', ['server.address' => 'api.stripe.com']);
    $map = function (string $query = '') use ($collector): array {
        $found = [];
        test()->actingAs($collector->workspace->owner)->get($collector->workspace->url('/monitors/traces?view=map'.$query))->assertInertia(function (Assert $page) use (&$found) {
            $found = $page->toArray()['props']['map'];
        });

        return $found;
    };

    $all = $map();
    $nodes = array_column($all['nodes'], null, 'id');
    expect(array_keys($nodes))->toEqualCanonicalizing(['app:shop', 'app:stock', 'app:worker', 'database:postgresql', 'queue:rabbitmq', 'http:api.stripe.com'])
        ->and($nodes['app:shop'])->toMatchArray(['kind' => 'app', 'calls' => 5, 'errors' => 0])->and($nodes['database:postgresql'])->toMatchArray(['name' => 'postgresql', 'kind' => 'database', 'calls' => 3, 'errors' => 1])
        ->and(array_map(fn (array $link) => $link['from'].' '.$link['to'], $all['links']))->toEqualCanonicalizing(['app:shop database:postgresql', 'app:shop app:stock', 'app:worker queue:rabbitmq', 'app:worker http:api.stripe.com'])
        ->and($all['links'][0]['p95'])->toBeGreaterThan(25)->toBeLessThanOrEqual(50)->and($all['more'])->toBe(0);
    expect(array_column($map('&app=stock')['links'], 'from'))->toBe(['app:shop']);
});

test('what the collector stops keeping apart still counts', function () {
    $collector = tracesCollector();
    foreach (['requests', 'calls'] as $kind) {
        $this->withToken($collector->token)->postJson('/api/otel/v1/metrics', ['resourceMetrics' => [['resource' => ['attributes' => Otlp::attributes(['service.name' => 'shop'])], 'scopeMetrics' => [['metrics' => [['name' => "serveros.{$kind}.duration", 'histogram' => ['dataPoints' => [[
            'attributes' => [['key' => 'otel.metric.overflow', 'value' => ['boolValue' => true]]], 'timeUnixNano' => Otlp::nanos((int) now()->valueOf()), 'count' => '7', 'sum' => 70, 'bucketCounts' => ['0', '7', ...array_fill(0, 10, '0')],
        ]]]]]]]]]])->assertOk();
    }

    expect(OtelRequest::query()->sole())->service->toBe('shop')->route->toBe('everything else')->requests->toBe(7)
        ->and(OtelCall::query()->sole())->service->toBe('shop')->kind->toBe('other')->target->toBe('everything else')->calls->toBe(7);
});

test('a share of requests is read off the steps they were counted in', function () {
    expect(TraceReport::percentile(array_fill(0, 12, 0), .95))->toBeNull()
        ->and(TraceReport::percentile([100, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0], .5))->toBe(2.5)
        ->and(TraceReport::percentile([0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 3], .95))->toBe(10000.0);
});

test('traces are found by failing, by being slow, by name and by id', function () {
    $collector = tracesCollector();
    $workspace = $collector->workspace;
    $add = fn (string $id, string $name, int $ms, bool $error = false) => (new OtelTrace)->forceFill([
        'workspace_id' => $workspace->id, 'machine_id' => $collector->machine_id, 'trace_id' => str_repeat($id, 32), 'service' => 'shop', 'name' => $name, 'started_at' => (int) now()->valueOf(),
        'duration_us' => $ms * 1000, 'error' => $error, 'entry' => true, 'span_count' => 1, 'spans' => [['id' => str_repeat($id, 16), 'parent' => null, 'service' => 'shop', 'name' => $name, 'kind' => 'server', 'at' => (int) now()->valueOf() * 1000, 'us' => $ms * 1000, 'error' => $error]],
    ])->save();
    $add('a', 'GET /user_list', 20);
    $add('b', 'GET /userXlist', 1500);
    $add('c', 'POST /Pay', 30, true);
    $names = function (string $query) use ($workspace): array {
        $found = [];
        test()->actingAs($workspace->owner)->get($workspace->url('/monitors/traces?'.$query))->assertInertia(function (Assert $page) use (&$found) {
            $found = array_column($page->toArray()['props']['traces'], 'name');
        });
        sort($found);

        return $found;
    };

    OtelTrace::query()->where('error', true)->update(['failure' => 'CardDeclined: not enough money']);
    expect($names('q=carddeclined'))->toBe(['POST /Pay'])->and($names('view=errors'))->toBe(['POST /Pay']);
    expect($names('show=errors'))->toBe(['POST /Pay'])->and($names('show=slow'))->toBe(['GET /userXlist'])
        ->and($names('q=user_'))->toBe(['GET /user_list'])->and($names('q=pay'))->toBe(['POST /Pay'])
        ->and($names('q='.str_repeat('b', 32)))->toBe(['GET /userXlist'])->and($names('app=other'))->toBe([]);
});

test('one trace shows both machines it crossed, the repeated query, its log lines and the deploy it ran', function () {
    $this->freezeTime();
    $workspace = Workspace::factory()->create();
    [$web, $api] = [tracesCollector($workspace), tracesCollector($workspace, 'api-1')];
    tracesPost($web, 'shop', [tracesSpan('1', null, 'GET /cart', 2, 0, 100), tracesSpan('2', '1', 'GET stock', 3, 5, 80),
        ...array_map(fn (int $i) => tracesSpan('a'.$i, '1', 'SELECT items', 3, 86 + $i, 1, ['attributes' => ['db.query.text' => 'select * from items where id = ?']]), range(1, 6))]);
    tracesPost($api, 'stock', [tracesSpan('3', '2', 'GET /stock', 2, 10, 70, ['error' => 'no stock', 'events' => [['name' => 'exception', 'at' => (int) now()->valueOf(), 'attributes' => ['exception.type' => 'OutOfStock', 'exception.message' => 'none left', 'exception.stacktrace' => 'at line 3']]]])]);
    $log = fn (OtelCollector $on, string $container, string $message) => LogEntry::query()->forceCreate([
        'machine_id' => $on->machine_id, 'service_key' => 'docker:'.$container, 'service' => '/'.$container, 'logged_at' => (int) now()->valueOf() + 20, 'level' => 'error', 'stream' => 'stdout', 'message' => $message,
    ]);
    $log($api, 'serveros-stock-abcdef012345', 'none left trace_id='.TRACE);
    $log($web, 'serveros-shop-abcdef012345', 'cart opened');
    $log($web, 'serveros-other-abcdef012345', 'nothing to do with it');
    $deploy = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $api->machine_id, 'kind' => 'deploy', 'service' => 'stock', 'state' => 'succeeded', 'command' => ['job' => ['type' => 'deploy', 'service' => 'stock', 'commit' => 'abcdef0123456789']]]);
    $deploy->forceFill(['created_at' => now()->subMinutes(11), 'finished_at' => now()->subMinutes(10)])->saveQuietly();

    $this->actingAs($workspace->owner)->get($workspace->url('/monitors/traces/'.TRACE))->assertOk()->assertInertia(fn (Assert $page) => $page->component('workspace/TraceShow')
        ->where('trace.name', 'GET /cart')->where('trace.service', 'shop')->where('trace.error', true)->has('trace.machines', 2)->where('trace.services', ['shop', 'stock'])
        ->has('trace.spans', 9)->where('trace.spans.0.depth', 0)->where('trace.spans.1.name', 'GET stock')->where('trace.spans.2.name', 'GET /stock')->where('trace.spans.2.depth', 2)
        ->where('trace.spans.2.machine', 'api-1')->where('trace.spans.2.exceptions.0.type', 'OutOfStock')
        ->has('trace.repeats', 1)->where('trace.repeats.0.count', 6)
        ->has('trace.logs', 2)->where('trace.logs.0.exact', true)->where('trace.logs.1.message', 'cart opened')
        ->has('trace.deploys', 1)->where('trace.deploys.0.commit', 'abcdef0'));

    $other = Workspace::factory()->create();
    $this->actingAs($other->owner)->get($other->url('/monitors/traces/'.TRACE))->assertNotFound();
    $this->actingAs(User::factory()->create())->get($workspace->url('/monitors/traces/'.TRACE))->assertForbidden();
});

test('traces and counts past their days are deleted', function () {
    $collector = tracesCollector();
    tracesPost($collector, 'shop', [tracesSpan('1', null, 'GET /', 2, 0, 5)]);
    tracesCount($collector, 'shop', 'GET /', [1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0]);

    $this->artisan('telemetry:send', ['--prune' => true])->assertSuccessful();
    expect(OtelTrace::query()->count())->toBe(1);
    // The traces themselves go first; what was counted from them stays for the charts.
    $this->travel(8)->days();
    $this->artisan('telemetry:send', ['--prune' => true])->assertSuccessful();
    expect(OtelTrace::query()->count())->toBe(0)->and(OtelRequest::query()->count())->toBe(1);
    $this->travel(23)->days();
    $this->artisan('telemetry:send', ['--prune' => true])->assertSuccessful();
    expect(OtelRequest::query()->count())->toBe(0);
});

test('an app’s own metrics are kept by the minute, with counters as what’s new', function () {
    $collector = tracesCollector();
    $at = Otlp::nanos((int) now()->valueOf());
    $send = fn (array $metrics) => $this->withToken($collector->token)->postJson('/api/otel/v1/metrics', ['resourceMetrics' => [['resource' => ['attributes' => Otlp::attributes(['service.name' => 'shop'])], 'scopeMetrics' => [['metrics' => $metrics]]]]])->assertOk();
    $counter = fn (int $value, int $kind, array $labels = ['plan' => 'pro', 'user.email' => 'amy@example.com']) => ['name' => 'orders.placed', 'unit' => '{order}', 'sum' => ['isMonotonic' => true, 'aggregationTemporality' => $kind, 'dataPoints' => [['attributes' => Otlp::attributes($labels), 'timeUnixNano' => $at, 'asInt' => (string) $value]]]];

    $send([$counter(3, 1), ['name' => 'queue.size', 'gauge' => ['dataPoints' => [['timeUnixNano' => $at, 'asDouble' => 4.5]]]],
        ['name' => 'job.time', 'unit' => 'ms', 'histogram' => ['aggregationTemporality' => 'AGGREGATION_TEMPORALITY_DELTA', 'dataPoints' => [['timeUnixNano' => $at, 'count' => '4', 'sum' => 200, 'min' => 10, 'max' => 90]]]]]);
    // A count of all there's been can't be added up, and the collector's own counts aren't the app's.
    $send([$counter(2, 1), $counter(900, 2, ['plan' => 'free']), [...$counter(40, 1), 'name' => 'serveros.requests.calls']]);

    $series = OtelSeries::query()->orderBy('name')->get();
    expect($series->pluck('name')->all())->toBe(['job.time', 'orders.placed', 'queue.size'])->and($series[1]->labels)->toBe(['plan' => 'pro'])->and($series[1]->service)->toBe('shop');
    $point = fn (int $i) => (array) DB::table('otel_points')->where('series_id', $series[$i]->id)->sole(['n', 'total', 'lowest', 'highest']);
    expect($point(0))->toEqual(['n' => 4, 'total' => 200, 'lowest' => 10, 'highest' => 90])->and($point(1))->toEqual(['n' => 2, 'total' => 5, 'lowest' => 2, 'highest' => 3])->and($point(2))->toEqual(['n' => 1, 'total' => 4.5, 'lowest' => 4.5, 'highest' => 4.5]);

    // So many sets of labels and no more, but the ones there already still count.
    config(['otel.metric_series' => 3]);
    $send([$counter(1, 1, ['plan' => 'new']), $counter(1, 1)]);
    expect(OtelSeries::query()->count())->toBe(3)->and($point(1)['total'])->toEqual(6);

    $this->travel(15)->days();
    $this->artisan('telemetry:send', ['--prune' => true])->assertSuccessful();
    expect(OtelSeries::query()->count())->toBe(0)->and(DB::table('otel_points')->count())->toBe(0);
});

test('old readings are joined into longer steps and still say the same', function () {
    $this->travelTo(now()->startOfHour()->addMinutes(40));
    $collector = tracesCollector();
    $workspace = $collector->workspace;
    foreach (range(1, 10) as $i) {
        tracesCount($collector, 'shop', 'GET /', [0, 3, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0]);
        tracesCount($collector, 'shop', 'GET /', [0, 0, 0, 0, 0, 0, 0, 1, 0, 0, 0, 0], true);
        tracesCalled($collector, 'shop', 'SELECT items', ['db.system.name' => 'postgresql']);
        Metrics::keep($workspace->id, null, [['service' => 'api', 'name' => 'queue', 'kind' => 'gauge', 'unit' => '', 'description' => '', 'labels' => ['q' => 'a'], 'at' => now()->getTimestamp(), 'n' => 1, 'total' => $i, 'lowest' => $i, 'highest' => $i],
            ['service' => 'api', 'name' => 'queue', 'kind' => 'gauge', 'unit' => '', 'description' => '', 'labels' => ['q' => 'b'], 'at' => now()->getTimestamp(), 'n' => 1, 'total' => 10, 'lowest' => 10, 'highest' => 10]]);
        $this->travel(1)->minutes();
    }
    $said = function (string $range) use ($workspace): array {
        $ask = fn (string $text) => (new Ask($workspace))->answer(['text' => $text, 'range' => $range])['answer'];

        return [
            $ask('requests | show count(), errors(), p95(duration), avg(duration) by request')['groups'][0]['values'], $ask('calls | show count(), errors(), sum(duration) by call')['groups'][0]['values'],
            $ask('metrics | where metric == "queue" | show avg(value), max(value), min(value), sum(value)')['totals'], $ask('metrics | where metric == "queue" | show all(value)')['totals'],
        ];
    };
    $before = $said('14d');
    expect($before[0][0])->toBe(40.0)->and($before[3])->toBe([15.5])->and(OtelRequest::query()->count())->toBe(4)->and(DB::table('otel_points')->count())->toBe(20);

    $this->travel(3)->days();
    $this->artisan('telemetry:send', ['--prune' => true])->assertSuccessful();
    expect(OtelRequest::query()->count())->toBe(4)->and(DB::table('otel_points')->count())->toBe(4)->and($said('14d'))->toEqual($before);

    $this->travel(5)->days();
    $this->artisan('telemetry:send', ['--prune' => true])->assertSuccessful();
    expect(OtelRequest::query()->orderBy('status')->pluck('requests', 'status')->all())->toBe([200 => 30, 502 => 10])->and(OtelCall::query()->sole()->calls)->toBe(30)->and($said('14d'))->toEqual($before);
    // Run again, there's nothing left to join.
    expect(OldReadings::join())->toBe(0);
    // A close look at then is by the hour.
    $this->actingAs($workspace->owner)->get($workspace->url('/monitors/traces?from='.($at = now()->subDays(8)->getTimestamp()).'&to='.($at + 7200)))->assertInertia(fn (Assert $page) => $page->where('totals.requests', 40));
});

test('a collector with nothing to send still reports in', function () {
    $collector = tracesCollector();
    $filter = Yaml::parse(((array) CollectorConfig::job($collector, $collector->machine, OtelDestination::query()->get())['files'])['collector.yaml'])['processors']['filter/self']['metrics']['metric'];
    expect($filter)->toHaveCount(1)->and($filter[0])->toStartWith('not IsMatch(metric.name, "');
    $kept = fn (string $name): bool => preg_match('/'.Str::between($filter[0], '"', '"').'/', $name) === 1;
    expect(array_map($kept, ['otelcol_process_uptime', 'otelcol_exporter_sent_spans', 'otelcol_exporter_send_failed_log_records', 'otelcol_receiver_accepted_spans']))->toBe([true, true, true, false]);

    $this->withToken($collector->token)->postJson('/api/otel/v1/metrics', ['resourceMetrics' => [['scopeMetrics' => [['metrics' => [
        ['name' => 'otelcol_process_uptime', 'sum' => ['dataPoints' => [['asDouble' => 60.2]]]],
    ]]]]]])->assertOk();

    expect($collector->fresh())->seen_at->not->toBeNull()->trace_at->toBeNull();
    $this->actingAs($collector->workspace->owner)->get($collector->workspace->url('/monitors/telemetry'))
        ->assertInertia(fn (Assert $page) => $page->where('machines.0.collector.state', 'on')->where('machines.0.collector.failing', []));
});

test('the collector says which destinations it can’t reach', function () {
    $collector = tracesCollector();
    $destination = tap((new OtelDestination)->forceFill(['workspace_id' => $collector->workspace_id, 'name' => 'Mine', 'endpoint' => 'https://otlp.example.com', 'traces' => true, 'metrics' => false, 'logs' => false]))->save();
    $report = fn (int $sent, int $failed) => $this->withToken($collector->token)->postJson('/api/otel/v1/metrics', ['resourceMetrics' => [['scopeMetrics' => [['metrics' => array_map(fn (string $name, int $count) => [
        'name' => $name, 'sum' => ['dataPoints' => [['attributes' => Otlp::attributes(['exporter' => 'otlp_http/d'.$destination->id]), 'asInt' => (string) $count]]],
    ], ['otelcol_exporter_sent_spans', 'otelcol_exporter_send_failed_spans'], [$sent, $failed])]]]]])->assertOk();
    $failing = function () use ($collector): array {
        $found = [];
        test()->actingAs($collector->workspace->owner)->get($collector->workspace->url('/monitors/telemetry'))->assertInertia(function (Assert $page) use (&$found) {
            $found = $page->toArray()['props']['machines'][0]['collector']['failing'];
        });

        return $found;
    };

    $report(5, 0);
    expect($failing())->toBe([]);
    $this->travel(1)->minutes();
    $report(5, 3);
    expect($failing())->toBe(['Mine']);
    $this->travel(1)->minutes();
    $report(9, 3);
    expect($failing())->toBe([]);
});

test('a self-hosted panel sends its own requests, queries and errors, with no values in them', function () {
    config(['serveros.edition' => 'self-hosted', 'monitors.allow_private' => true]);
    Http::fake(['*' => Http::response([])]);
    $workspace = Workspace::factory()->create();
    $destination = tap((new OtelDestination)->forceFill(['workspace_id' => $workspace->id, 'name' => 'Mine', 'endpoint' => 'http://10.0.0.5:4318', 'traces' => true, 'metrics' => false, 'logs' => true, 'panel' => true]))->save();
    PanelEvents::changed();
    app(Sender::class)->run($destination);
    (new PanelRecorder)->listen();
    Route::get('/panel-test/{id}', function () {
        DB::table('users')->where('email', 'amy@example.com')->first();
        Log::error('It broke', ['exception' => new RuntimeException('No such thing')]);

        return response('no', 500);
    });

    $this->get('/panel-test/77?key=s3cret')->assertStatus(500);
    $this->travel(1)->minutes();
    app(Sender::class)->run($destination->fresh());

    $sent = Http::recorded()->map(fn (array $pair) => $pair[0])->mapWithKeys(fn (Sent $r) => [Str::afterLast($r->url(), '/') => $r->hasHeader('Content-Encoding') ? (string) gzdecode($r->body()) : $r->body()]);
    $spans = collect(json_decode($sent['traces'], true)['resourceSpans'][0]['scopeSpans'][0]['spans']);
    $root = $spans->firstWhere('name', 'GET /panel-test/{id}');
    $query = $spans->first(fn (array $span) => str_contains((string) json_encode($span), 'email'));
    expect($root)->not->toBeNull()->and($root['status']['code'])->toBe(2)->and($root['events'][0]['name'])->toBe('exception')
        ->and($query['name'])->toBe('SELECT users')->and($query['parentSpanId'])->toBe($root['spanId'])
        ->and($sent['logs'])->toContain('It broke')->toContain($root['traceId'])->toContain('serveros-panel')
        ->and($sent->implode(''))->not->toContain('amy@example.com')->not->toContain('s3cret')->not->toContain('panel-test/77');
});

test('the hosted panel never records its own', function () {
    expect(PanelEvents::allowed())->toBeFalse();
    (new PanelRecorder)->listen();
    $this->get('/login');
    expect(DB::table('otel_panel_events')->count())->toBe(0);
});
