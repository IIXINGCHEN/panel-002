<?php

use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\LogEntry;
use App\Models\Machine;
use App\Models\MachineSample;
use App\Models\MonitorCheck;
use App\Models\OtelCall;
use App\Models\OtelRequest;
use App\Models\OtelTrace;
use App\Models\ServiceSample;
use App\Models\TrafficRollup;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Explore\Ask;
use App\Support\Explore\Explore;
use App\Support\Explore\ExploreError;
use App\Support\Explore\Query;
use App\Support\Explore\QueryText;
use App\Support\Explore\Scope;
use App\Support\Explore\Sources;
use App\Support\Explore\Window;
use App\Support\Otel\Metrics;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->travelTo(now()->startOfHour()->addMinutes(30));
    $this->workspace = Workspace::factory()->create();
    $this->web = Machine::factory()->for($this->workspace)->create(['name' => 'web-1', 'facts' => ['memory_bytes' => 1000]]);
    $this->db = Machine::factory()->for($this->workspace)->create(['name' => 'db-1', 'facts' => ['memory_bytes' => 4000]]);
});

/** @param  array<string, mixed>  $more */
function exploreRequests(Machine $machine, string $app, string $route, int $status, int $count, int $bucket = 3, int $ago = 600, array $more = []): void
{
    $at = now()->getTimestamp() - $ago;
    OtelRequest::query()->create([
        'workspace_id' => $machine->workspace_id, 'machine_id' => $machine->id, 'service' => $app, 'route' => $route, 'status' => $status, 'at' => $at - $at % 300,
        'requests' => $count, 'errors' => $status >= 500 ? $count : 0, 'total_ms' => $count * 20, 'b'.$bucket => $count, ...$more,
    ]);
}

/** @return array<string, mixed> */
function exploreAsk(Workspace $workspace, string $text, array $more = []): array
{
    return (new Ask($workspace))->answer(['text' => $text, ...$more])['answer'];
}

/** @return array<string, list<float|null>> each group's figures by its names */
function exploreGroups(Workspace $workspace, string $text, array $more = []): array
{
    return collect(exploreAsk($workspace, $text, $more)['groups'])->mapWithKeys(fn (array $group) => [implode(' / ', array_map(fn (?string $name) => $name ?? '-', $group['names'])) => $group['values']])->all();
}

test('a query says the same as text and as the builder has it', function (string $text, array $query, ?string $range) {
    $read = QueryText::read($text);
    $scope = new Scope($this->workspace);
    $made = Query::from($read['query'], $scope);

    expect($made->toArray())->toEqual([...['where' => [], 'by' => [], 'order' => 'desc', 'limit' => 10], ...$query])->and($read['range'])->toBe($range)
        // Written back out and read again, it's the same query.
        ->and(Query::from(QueryText::read(QueryText::write($made))['query'], $scope)->toArray())->toEqual($made->toArray());
})->with([
    'one word' => ['requests', ['source' => 'requests', 'show' => ['count()']], null],
    'every step' => ["requests // web only\n| where app == \"check \\\"out\\\"\" and status >= 500\n| show P95(duration), count() by request, app\n| bottom 25\n| last 7d",
        ['source' => 'requests', 'show' => ['p95(duration)', 'count()'], 'where' => [['field' => 'app', 'op' => '==', 'value' => 'check "out"'], ['field' => 'status', 'op' => '>=', 'value' => 500]], 'by' => ['request', 'app'], 'order' => 'asc', 'limit' => 25], '7d'],
    'a list of values' => ['logs | where level in ("error", "warn") and app !contains "cron" | show count() by app',
        ['source' => 'logs', 'show' => ['count()'], 'where' => [['field' => 'level', 'op' => '==', 'value' => ['error', 'warn']], ['field' => 'app', 'op' => '!contains', 'value' => 'cron']], 'by' => ['app']], null],
    'none of them' => ['calls | where kind !in ("http", "rpc")', ['source' => 'calls', 'show' => ['count()'], 'where' => [['field' => 'kind', 'op' => '!=', 'value' => ['http', 'rpc']]]], null],
    'a label' => ['metrics | where metric == orders.placed | show sum(value) by label.plan', ['source' => 'metrics', 'show' => ['sum(value)'], 'where' => [['field' => 'metric', 'op' => '==', 'value' => 'orders.placed']], 'by' => ['label.plan']], null],
]);

test('what’s wrong with a query is said, and where', function (string $text, string $said, ?int $at = null) {
    try {
        exploreAsk($this->workspace, $text);
        $this->fail('It was let through.');
    } catch (ExploreError $e) {
        expect($e->getMessage())->toContain($said);
        $at !== null && expect($e->at)->toBe($at);
    }
})->with([
    ['', 'Say what to look at first'],
    ['| show count()', 'Start with what to look at', 0],
    ['request', 'Did you mean requests?'],
    ['requests | show p95(durations)', 'Did you mean p95(duration)?'],
    ['requests | where aap == "x"', 'Did you mean app?'],
    ['requests | wher app == "x"', 'Did you mean where?', 11],
    ['requests | where app "x"', 'Say how to compare app', 21],
    ['requests | where app == "x" or app == "y"', 'joined with and'],
    ['requests | where status == "ok"', 'status needs a number'],
    ['requests | where app > "x"', 'app can be ==, !=, contains, !contains'],
    ['requests | show count() by app | top ten', 'Say how many: top 10'],
    ['requests | last 3y', 'isn’t a length of time'],
    ['requests; drop table users', 'doesn’t belong here', 8],
    ['requests | show count(), errors(), rate(), error_rate(), p50(duration)', 'up to 4 figures'],
    ['requests | show spread(duration), count()', 'on its own'],
    ['requests | show count() by app, request, status, machine', 'up to 3 fields'],
    ['logs | show count() by message', 'not split by it'],
    ['logs | where message contains "x" | last 7d', '24 hours at most'],
    ['metrics | show avg(value)', 'Pick which metric'],
]);

test('requests are added up, split, filtered and compared with the time before', function () {
    exploreRequests($this->web, 'shop', 'GET /', 200, 90, 2);
    exploreRequests($this->web, 'shop', 'POST /pay', 500, 10, 8);
    exploreRequests($this->db, 'shop', 'GET /', 200, 100, 2);
    exploreRequests($this->db, 'mail', 'job Send', 0, 40, 5);
    exploreRequests($this->web, 'shop', 'GET /', 200, 50, 2, ago: 86400 + 600);
    $theirs = Machine::factory()->for(Workspace::factory())->create();
    exploreRequests($theirs, 'shop', 'GET /', 200, 999);

    $all = exploreAsk($this->workspace, 'requests | show count(), error_rate(), rate(), p50(duration)', ['compare' => true]);
    expect($all['totals'][0])->toBe(240.0)->and($all['totals'][1])->toBe(round(10 / 240 * 100, 4))->and($all['totals'][2])->toBe(round(240 * 60 / ($all['to'] - $all['from']), 4))
        ->and($all['totals'][3])->toBeGreaterThan(5)->toBeLessThanOrEqual(10)
        ->and($all['before'][0])->toBe(50.0)
        ->and(array_sum($all['points'][0]))->toBe(240.0)->and($all['groups'])->toBe([]);

    expect(exploreGroups($this->workspace, 'requests | show count(), errors() by app'))->toBe(['shop' => [200.0, 10.0], 'mail' => [40.0, 0.0]])
        ->and(exploreGroups($this->workspace, 'requests | show count() by app, machine'))->toBe(['shop / db-1' => [100.0], 'shop / web-1' => [100.0], 'mail / db-1' => [40.0]])
        ->and(exploreGroups($this->workspace, 'requests | show count() by app | bottom 1'))->toBe(['mail' => [40.0]])
        ->and(exploreGroups($this->workspace, 'requests | where status >= 500 | show count() by request'))->toBe(['POST /pay' => [10.0]])
        ->and(exploreGroups($this->workspace, 'requests | where request contains "PAY" | show count() by request'))->toBe(['POST /pay' => [10.0]])
        ->and(exploreGroups($this->workspace, 'requests | where machine == "WEB-1" | show count() by request'))->toBe(['GET /' => [90.0], 'POST /pay' => [10.0]])
        ->and(exploreAsk($this->workspace, 'requests | where app == "nobody"')['totals'])->toBe([0.0])
        ->and(exploreAsk($this->workspace, 'requests | show count() by app | top 1')['more'])->toBe(1);

    $spread = exploreAsk($this->workspace, 'requests | show spread(duration)');
    expect($spread['groups'])->toHaveCount(12)->and($spread['groups'][1]['values'])->toBe([190.0])->and($spread['groups'][7]['values'])->toBe([10.0]);
});

test('a machine with several tags counts under each of them, and once in the total', function () {
    foreach (['eu', 'live'] as $name) {
        $this->web->tags()->attach($this->workspace->tags()->create(['name' => $name, 'key' => $name, 'color' => 'gray']));
    }
    exploreRequests($this->web, 'shop', 'GET /', 200, 7);
    exploreRequests($this->db, 'shop', 'GET /', 200, 3);

    expect(exploreGroups($this->workspace, 'requests | show count() by tag'))->toEqual(['eu' => [7.0], 'live' => [7.0], '-' => [3.0]])
        ->and(exploreAsk($this->workspace, 'requests | show count() by tag')['totals'])->toBe([10.0])
        ->and(exploreAsk($this->workspace, 'requests | where tag == "eu"')['totals'])->toBe([7.0]);
});

test('every source answers from what the panel has', function () {
    $now = now()->getTimestamp();
    $minute = $now - 300;
    exploreRequests($this->web, 'shop', 'GET /', 200, 5);
    OtelCall::query()->create(['workspace_id' => $this->workspace->id, 'machine_id' => $this->web->id, 'service' => 'shop', 'kind' => 'database', 'target' => 'postgresql', 'name' => 'SELECT items', 'hash' => 'a', 'at' => $minute - $minute % 300, 'calls' => 6, 'errors' => 1, 'total_ms' => 120, 'b3' => 6]);
    (new OtelTrace)->forceFill(['workspace_id' => $this->workspace->id, 'machine_id' => $this->web->id, 'trace_id' => str_repeat('a', 32), 'service' => 'shop', 'name' => 'GET /', 'started_at' => $minute * 1000, 'duration_us' => 1_500_000, 'error' => true, 'failure' => 'OutOfStock: none left', 'entry' => true, 'span_count' => 4, 'spans' => []])->save();
    foreach ([[$this->web, 20, 500], [$this->db, 60, 1000]] as [$machine, $cpu, $memory]) {
        MachineSample::query()->create(['machine_id' => $machine->id, 'ts' => $minute - $minute % 60, 'samples' => 1, 'cpu' => $cpu, 'cpu_max' => $cpu + 5, 'mem_used' => $memory, 'mem_max' => $memory, 'disk_percent' => 40, 'load_1' => 1, 'processes' => 9, 'net_rx' => 600, 'net_tx' => 60]);
    }
    // One reading isn't on the minute, and two containers of one app are added together.
    ServiceSample::query()->insert([
        ['machine_id' => $this->web->id, 'service' => 'docker:shop-a', 'ts' => $minute + 7, 'cpu' => 10, 'mem_used' => 100, 'pids' => 2],
        ['machine_id' => $this->web->id, 'service' => 'docker:shop-b', 'ts' => $minute + 9, 'cpu' => 30, 'mem_used' => 200, 'pids' => 3],
    ]);
    $this->web->forceFill(['inventory' => ['services' => [['key' => 'docker:shop-a', 'name' => 'serveros-shop-abcdef012345'], ['key' => 'docker:shop-b', 'name' => 'serveros-shop-abcdef012345-c2']]]])->save();
    DB::table('log_counts')->insert([['machine_id' => $this->web->id, 'minute' => ($minute - $minute % 60) * 1000, 'service' => '/serveros-shop-abcdef012345', 'level' => 'error', 'n' => 4], ['machine_id' => $this->web->id, 'minute' => ($minute - $minute % 60) * 1000, 'service' => 'nginx.service', 'level' => 'info', 'n' => 12]]);
    LogEntry::query()->forceCreate(['machine_id' => $this->web->id, 'service_key' => 'docker:shop-a', 'service' => '/shop', 'logged_at' => $minute * 1000, 'level' => 'error', 'stream' => 'stdout', 'message' => 'Card DECLINED 100%']);
    TrafficRollup::query()->create(['machine_id' => $this->web->id, 'site' => 'shop.example.com', 'bucket' => $minute - $minute % 60, 'seconds' => TrafficRollup::MINUTE, 'requests' => 50, 'status_2xx' => 45, 'status_5xx' => 5, 'bytes' => 900, 'p95_ms' => 80, 'visitors' => 12]);
    $monitor = $this->workspace->monitors()->create(['name' => 'Shop', 'type' => 'http', 'url' => 'https://shop.example.com', 'interval_seconds' => 60, 'timeout_seconds' => 10, 'status' => 'up', 'alerts' => true]);
    foreach ([true, true, true, false] as $i => $ok) {
        MonitorCheck::query()->forceCreate(['monitor_id' => $monitor->id, 'checked_at' => now()->subMinutes($i + 1), 'ok' => $ok, 'response_ms' => $ok ? 100 : null, 'status_code' => $ok ? 200 : 503]);
    }
    foreach (['succeeded', 'failed'] as $state) {
        DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $this->web->id, 'kind' => 'deploy', 'service' => 'shop', 'state' => $state, 'command' => ['job' => ['type' => 'deploy']]])
            ->forceFill(['created_at' => now()->subSeconds(90), 'finished_at' => now()->subSeconds(30)])->saveQuietly();
    }
    Activity::query()->where('workspace_id', $this->workspace->id)->delete();
    Activity::record($this->workspace, 'service.restart', 'shop', $this->web, $this->workspace->owner);
    Metrics::keep($this->workspace->id, $this->web->id, [
        ['service' => 'shop', 'name' => 'checkout.time', 'kind' => 'histogram', 'unit' => 's', 'description' => '', 'labels' => ['plan' => 'pro'], 'at' => $minute, 'n' => 4, 'total' => 2, 'lowest' => .1, 'highest' => 1.1],
        ['service' => 'shop', 'name' => 'checkout.time', 'kind' => 'histogram', 'unit' => 's', 'description' => '', 'labels' => ['plan' => 'free'], 'at' => $minute, 'n' => 1, 'total' => 3, 'lowest' => 3, 'highest' => 3],
    ]);
    $w = $this->workspace;
    // The day before is longer than the minutes the logs and sites are read by; an hour covers all of this.
    $hour = ['range' => '1h'];

    expect(exploreGroups($w, 'calls | show count(), errors(), sum(duration) by target, call', $hour))->toBe(['postgresql / SELECT items' => [6.0, 1.0, 120.0]])
        ->and(exploreGroups($w, 'traces | where failed == true and duration > 1000 and steps >= 4 | show count() by error', $hour))->toBe(['OutOfStock: none left' => [1.0]])
        ->and(exploreAsk($w, 'traces | where failed == false', $hour)['totals'])->toBe([0.0])
        ->and(exploreGroups($w, 'machines | show avg(cpu), avg(memory), sum(received) by machine', $hour))->toBe(['db-1' => [60.0, 25.0, 600.0], 'web-1' => [20.0, 50.0, 600.0]])
        ->and(exploreGroups($w, 'apps | show all(memory), max(cpu) by app', $hour))->toBe(['shop' => [300.0, 30.0]])
        ->and(exploreGroups($w, 'logs | show count(), errors() by app', $hour))->toBe(['nginx' => [12.0, 0.0], 'shop' => [4.0, 4.0]])
        ->and(exploreAsk($w, 'logs | where message contains "declined 100%"', $hour)['totals'])->toBe([1.0])
        ->and(exploreAsk($w, 'logs | where message contains "declined 1__%"', $hour)['totals'])->toBe([0.0])
        ->and(exploreGroups($w, 'sites | show count(), error_rate(), p95(duration), visitors() by app', $hour))->toBe(['shop.example.com' => [50.0, 10.0, 80.0, 12.0]])
        ->and(exploreGroups($w, 'checks | show uptime(), errors(), avg(duration) by monitor', $hour))->toBe(['Shop' => [75.0, 1.0, 100.0]])
        ->and(exploreGroups($w, 'jobs | where kind == "deploy" | show count(), errors(), avg(duration) by app', $hour))->toBe(['shop' => [2.0, 1.0, 60000.0]])
        ->and(exploreGroups($w, 'activity | show count() by action, person', $hour))->toBe(['service.restart / '.$w->owner->name => [1.0]])
        // Seconds come out as ms, like every other duration.
        ->and(exploreGroups($w, 'metrics | where metric == "checkout.time" | show avg(value), max(value) by label.plan', $hour))->toBe(['free' => [3000.0, 3000.0], 'pro' => [500.0, 1100.0]])
        ->and(exploreAsk($w, 'metrics | where metric == "checkout.time" | show avg(value)', $hour)['figures'][0]['unit'])->toBe('ms');
});

test('every figure of every source can be asked for, with every field it can be split and filtered by', function () {
    $scope = new Scope($this->workspace);
    Metrics::keep($this->workspace->id, null, [['service' => 'api', 'name' => 'orders', 'kind' => 'gauge', 'unit' => '', 'description' => '', 'labels' => ['plan' => 'pro'], 'at' => now()->getTimestamp(), 'n' => 1, 'total' => 1, 'lowest' => 1, 'highest' => 1]]);
    $explore = new Explore($this->workspace);
    $values = ['text' => 'x', 'number' => 1, 'flag' => true];
    foreach (Sources::catalogue($scope) as $source) {
        $where = $source['key'] === 'metrics' ? [['field' => 'metric', 'op' => '==', 'value' => 'orders']] : [];
        $window = fn (string $range) => Window::last($range, Sources::make($source['key'], $scope)::EVERY);
        foreach ($source['figures'] as $figure) {
            $answer = $explore->run(Query::from(['source' => $source['key'], 'show' => [$figure['key']], 'where' => $where], $scope), $window('24h'), compare: true);
            expect($answer['figures'][0]['key'])->toBe($figure['key']);
        }
        foreach ($source['fields'] as $field) {
            $asked = Query::from(['source' => $source['key'], 'where' => [...$where, ...array_map(fn (string $op) => ['field' => $field['key'], 'op' => $op, 'value' => $values[$field['kind']]], Query::OPS[$field['kind']])],
                'by' => $field['filterOnly'] ? [] : [$field['key']], 'show' => $source['key'] === 'metrics' ? ['sum(value)'] : []], $scope);
            expect($explore->run($asked, $window('6h'))['groups'])->toBe([]);
        }
        // A long way back reads other tables for some of them.
        expect($explore->run(Query::from(['source' => $source['key'], 'where' => $where], $scope), $window('30d'))['from'])->toBeInt();
    }
});

test('the page has everything to build a query with, and answers one', function () {
    exploreRequests($this->web, 'shop', 'GET /', 200, 5);
    $owner = $this->workspace->owner;
    $url = $this->workspace->url('/monitors/explore');

    $this->actingAs($owner)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->component('workspace/Explore')->has('sources', count(Sources::ALL))->where('sources.0.key', 'requests')->where('canManage', true));
    $this->postJson($url, ['text' => 'requests | show count() by app | last 6h', 'range' => '7d'])->assertOk()
        ->assertJsonPath('answer.totals.0', 5)->assertJsonPath('answer.groups.0.names.0', 'shop')->assertJsonPath('range', '6h')->assertJsonPath('query.by', ['app']);
    $this->postJson($url, ['query' => ['source' => 'requests'], 'from' => now()->subHours(2)->getTimestamp(), 'to' => now()->subHour()->getTimestamp()])->assertOk()->assertJsonPath('answer.totals.0', 0)->assertJsonPath('range', null);
    $this->postJson($url, ['text' => 'requests | shw count()'])->assertStatus(422)->assertJsonPath('at', 11)->assertJsonPath('message', fn (string $said) => str_contains($said, 'Did you mean show?'));

    // A dashboard's filter goes on the charts that have the field, and the others say they haven't.
    $filter = [['field' => 'request', 'op' => '==', 'value' => 'GET /'], ['field' => 'level', 'op' => '==', 'value' => 'error']];
    $this->postJson($url, ['text' => 'requests', 'filters' => $filter])->assertOk()->assertJsonPath('left', ['level'])->assertJsonPath('answer.totals.0', 5);

    $this->postJson($url.'/values', ['source' => 'requests', 'field' => 'request', 'search' => 'get'])->assertOk()->assertExactJson(['values' => ['GET /']]);
    $this->postJson($url.'/values', ['source' => 'requests', 'field' => 'machine'])->assertExactJson(['values' => ['db-1', 'web-1']]);
    $this->postJson($url.'/values', ['source' => 'nope', 'field' => 'machine'])->assertStatus(422);

    $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
    $this->postJson($url, ['text' => 'requests'])->assertForbidden();
});

test('a page’s charts are answered in one request, each on its own', function () {
    exploreRequests($this->web, 'shop', 'GET /', 200, 30);
    exploreRequests($this->web, 'shop', 'GET /', 500, 10);
    $this->actingAs($this->workspace->owner);
    $url = $this->workspace->url('/monitors/explore/charts');

    $lines = array_map(fn (string $line) => json_decode($line, true), array_filter(explode("\n", $this->postJson($url, ['charts' => [
        ['text' => 'requests', 'range' => '1h'],
        ['text' => 'nonsense', 'range' => '1h'],
        ['query' => ['source' => 'requests', 'show' => ['error_rate()']], 'range' => '1h', 'filters' => [['field' => 'status', 'op' => '==', 'value' => 200], ['field' => 'level', 'op' => '==', 'value' => 'error']]],
    ]])->assertOk()->streamedContent())));

    expect(array_column($lines, 'i'))->toBe([0, 1, 2])
        ->and($lines[0]['said']['answer']['totals'])->toEqual([40])
        ->and($lines[1])->not->toHaveKey('said')->and($lines[1]['message'])->toContain('nonsense')
        ->and($lines[2]['said']['answer']['totals'])->toEqual([0])
        // What it’s filtered by is in the text it opens in Explore with, and what it hasn’t got is said.
        ->and($lines[2]['said']['text'])->not->toContain('status')->and($lines[2]['said']['full'])->toContain('status == 200')->and($lines[2]['said']['left'])->toBe(['level']);

    $this->postJson($url, ['charts' => []])->assertJsonValidationErrors('charts');
    $this->postJson($url, ['charts' => array_fill(0, 41, ['text' => 'requests'])])->assertJsonValidationErrors('charts');
    $this->postJson($url, ['charts' => [['text' => ['no']]]])->assertJsonValidationErrors('charts.0.text');
    $this->actingAs(User::factory()->create())->postJson($url, ['charts' => [['text' => 'requests']]])->assertForbidden();
});

test('the same question a moment later isn’t worked out again, and is a minute later', function () {
    $ask = fn (string $range = '24h') => (new Ask($this->workspace))->answer(['text' => 'requests', 'range' => $range])['answer']['totals'][0];
    exploreRequests($this->web, 'shop', 'GET /', 200, 5);
    expect($ask())->toEqual(5)->and((new Ask($this->workspace))->last(['text' => 'requests', 'range' => '7d']))->toBeNull();

    exploreRequests($this->web, 'blog', 'GET /', 200, 7);
    $this->travel(20)->seconds();
    expect($ask())->toEqual(5)->and($ask('1h'))->toEqual(12);

    // A page shows what it was last time while the new one is worked out.
    $this->travel(1)->minutes();
    expect((new Ask($this->workspace))->last(['text' => 'requests', 'range' => '24h'])['answer']['totals'])->toEqual([5])
        ->and($ask())->toEqual(12)
        ->and((new Ask(Workspace::factory()->create()))->last(['text' => 'requests', 'range' => '24h']))->toBeNull();
});
