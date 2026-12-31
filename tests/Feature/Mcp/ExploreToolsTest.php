<?php

use App\Mcp\Scopes;
use App\Mcp\Tools\ExploreTools;
use App\Models\Activity;
use App\Models\ChartAlert;
use App\Models\Machine;
use App\Models\McpToken;
use App\Models\OtelRequest;
use App\Models\OtelSeries;
use App\Models\OtelTrace;
use App\Models\Workspace;
use App\Support\Explore\DashboardTemplates;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config()->set('mcp.groups', [ExploreTools::class]);
    $this->travelTo(now()->startOfHour()->addMinutes(30));
    $this->workspace = Workspace::factory()->create();
    $this->key = mcpKey($this->workspace);
    $machine = Machine::factory()->for($this->workspace)->create(['name' => 'web-1']);
    $at = now()->getTimestamp() - 600;
    foreach ([['shop', 80], ['mail', 20]] as [$app, $count]) {
        OtelRequest::query()->create(['workspace_id' => $this->workspace->id, 'machine_id' => $machine->id, 'service' => $app, 'route' => 'GET /', 'status' => 200, 'at' => $at - $at % 300, 'requests' => $count, 'errors' => 0, 'total_ms' => 10, 'b2' => $count]);
    }
});

test('an AI app can read what there is to ask about and ask it', function () {
    $reference = mcpCall($this->workspace, $this->key, 'get_query_reference')['data'];
    expect(array_column($reference['sources'], 'name'))->toContain('requests', 'metrics')->and($reference['sources'][0]['figures'])->toContain('count(): Requests (count)');

    $answer = mcpCall($this->workspace, $this->key, 'query_data', ['query' => 'requests | show count() by app', 'range' => '6h', 'points' => true])['data'];
    expect($answer['totals'])->toEqual(['count()' => 100])->and($answer['groups'][0]['app'])->toBe('shop')->and($answer['groups'][0]['values'])->toEqual(['count()' => 80])
        ->and(array_sum($answer['groups'][0]['points']['count()']))->toEqual(80)->and($answer['url'])->toContain('/monitors/explore?q=requests');

    $wrong = mcpCall($this->workspace, $this->key, 'query_data', ['query' => 'requests | show cuont()']);
    expect($wrong['error'])->toBeTrue()->and($wrong['text'])->toContain('Did you mean count()?')->toContain('get_query_reference');
});

test('it can make a dashboard from charts or a template, and an alert', function () {
    $made = mcpCall($this->workspace, $this->key, 'create_dashboard', ['name' => 'Launch', 'charts' => [['title' => 'Requests', 'query' => 'requests | show rate() by app', 'chart' => 'area', 'width' => 12]]])['data'];
    $dashboard = $this->workspace->chartDashboards()->sole();
    expect($made['charts'])->toHaveCount(1)->and($made['charts'][0])->toMatchArray(['title' => 'Requests', 'query' => 'requests | show rate() by app'])->and($made['charts'][0]['groups'][0])->toStartWith('shop: ')->and($dashboard->tiles[0])->toMatchArray(['title' => 'Requests', 'chart' => 'area', 'w' => 12])->and($dashboard->user_id)->toBe($this->workspace->owner_id);
    mcpCall($this->workspace, $this->key, 'create_dashboard', ['template' => 'machines']);
    $listed = mcpCall($this->workspace, $this->key, 'list_dashboards')['data'];
    expect($listed['dashboards'])->toHaveCount(2)->and($listed['dashboards'][0]['charts'][0]['query'])->toBe("requests\n| show rate() by app")->and($listed['templates'])->toHaveCount(count(DashboardTemplates::keys()));

    $alert = mcpCall($this->workspace, $this->key, 'create_chart_alert', ['name' => 'Quiet', 'query' => 'requests | show count() | last 30m', 'side' => 'below', 'limit' => 5])['data'];
    expect(ChartAlert::query()->sole())->id->toBe($alert['id'])->looks_back->toBe('30m')->limit_side->toBe('below')
        ->and(Activity::query()->whereIn('action', ['chart_dashboard.add', 'chart_alert.add'])->count())->toBe(3);
    expect(mcpCall($this->workspace, $this->key, 'create_chart_alert', ['name' => 'x', 'query' => 'requests | last 7d', 'side' => 'above', 'limit' => 5])['text'])->toContain('between 5 minutes and 24 hours');
    expect(mcpCall($this->workspace, mcpKey($this->workspace, scopes: [Scopes::READ]), 'create_dashboard', ['template' => 'apps'])['error'])->toBeTrue();
});

test('anything can send figures of its own over the API and chart them', function () {
    [, $key] = McpToken::issueKey($this->workspace, $this->workspace->owner, 'Shop', Scopes::ALL, McpToken::API);
    $post = fn (array $metrics) => $this->withToken($key)->postJson('/api/v1/metrics', ['metrics' => $metrics]);

    $post([['name' => 'orders.placed', 'value' => 3, 'labels' => ['plan' => 'pro', 'bad label!' => 'x', 'live' => true]], ['name' => 'orders.placed', 'value' => 2, 'labels' => ['plan' => 'pro', 'live' => true]],
        ['name' => 'backup.size', 'value' => 2048, 'app' => 'nightly', 'unit' => 'By', 'at' => now()->subMinutes(10)->getTimestamp()]])->assertSuccessful()->assertJsonPath('data.kept', 3);
    expect(OtelSeries::query()->orderBy('name')->get()->map->only(['service', 'name', 'labels', 'machine_id'])->all())->toEqual([
        ['service' => 'nightly', 'name' => 'backup.size', 'labels' => null, 'machine_id' => null], ['service' => 'api', 'name' => 'orders.placed', 'labels' => ['plan' => 'pro', 'live' => 'true'], 'machine_id' => null],
    ])->and(DB::table('otel_points')->count())->toBe(2);

    $answer = mcpCall($this->workspace, $this->key, 'query_data', ['query' => 'metrics | where metric == "orders.placed" | show sum(value) by label.plan'])['data'];
    expect($answer['groups'][0]['values'])->toEqual(['sum(value)' => 5]);
    expect(mcpCall($this->workspace, $this->key, 'get_query_reference')['data']['ownMetrics'])->toHaveCount(2);

    $post([['name' => 'no spaces', 'value' => 1]])->assertStatus(422);
    $post([['name' => 'x', 'value' => 'lots']])->assertStatus(422);
    config(['otel.metric_series' => 2]);
    $post([['name' => 'one.more', 'value' => 1]])->assertSuccessful()->assertJsonPath('data.left', 1);
});

test('a dashboard can be read with what it shows, and changed a chart at a time', function () {
    $made = mcpCall($this->workspace, $this->key, 'create_dashboard', ['name' => 'Launch', 'looks_back' => '6h', 'charts' => [
        ['title' => 'How it went', 'note' => 'Requests first, then errors.'],
        ['title' => 'Requests', 'query' => 'requests | show count()', 'chart' => 'number'],
        ['title' => 'By app', 'query' => 'requests | show count() by app', 'chart' => 'list', 'about' => 'Busiest first.'],
    ]])['data'];
    $dashboard = $this->workspace->chartDashboards()->sole();
    expect(array_map(fn (array $tile) => [$tile['kind'], $tile['w'], $tile['h']], $dashboard->tiles))->toBe([['note', 12, 2], ['chart', 3, 5], ['chart', 9, 5]])->and($dashboard->looks_back)->toBe('6h');

    $read = mcpCall($this->workspace, $this->key, 'get_dashboard', ['dashboard' => 'launch'])['data'];
    expect($read['charts'][1]['shows'])->toStartWith('Requests 100')->and($read['charts'][2]['groups'])->toBe(['shop: 80', 'mail: 20'])->and($read['charts'][2]['about'])->toBe('Busiest first.');

    [$note, $count, $byApp] = array_column($dashboard->tiles, 'id');
    $changed = mcpCall($this->workspace, $this->key, 'update_dashboard', ['dashboard' => (string) $dashboard->id, 'name' => 'Launch day', 'remove' => [$note], 'order' => [$byApp],
        'change' => [['id' => $byApp, 'query' => 'requests | show rate() by app', 'chart' => 'area', 'width' => 12]], 'add' => [['title' => 'Slowest', 'query' => 'requests | show p95(duration) by request', 'chart' => 'list']]])['data'];
    $dashboard->refresh();
    expect(array_column($dashboard->tiles, 'title'))->toBe(['By app', 'Requests', 'Slowest'])->and($dashboard->name)->toBe('Launch day')->and($dashboard->version)->toBe(2)
        ->and($dashboard->tiles[0])->toMatchArray(['id' => $byApp, 'chart' => 'area', 'w' => 12, 'h' => 5, 'about' => 'Busiest first.'])->and($dashboard->tiles[0]['query']['show'])->toBe(['rate()'])
        ->and(array_column($changed['changed'], 'title'))->toBe(['By app', 'Slowest'])->and(Activity::query()->where('action', 'chart_dashboard.update')->count())->toBe(1);

    $call = fn (array $arguments) => mcpCall($this->workspace, $this->key, 'update_dashboard', ['dashboard' => 'Launch day', ...$arguments])['text'];
    expect($call([]))->toContain('Say what to change')->and($call(['remove' => ['nope']]))->toContain('no chart nope')
        ->and($call(['add' => [['title' => 'A', 'query' => 'requests | show 1 - error_rate()'], ['title' => 'B', 'query' => 'nothing | show count()'], ['title' => 'C', 'query' => 'requests | show count()']]]))->toContain('“A”')->toContain('“B”')->not->toContain('“C”')
        ->and(mcpCall($this->workspace, $this->key, 'get_dashboard', ['dashboard' => 'Gone'])['text'])->toContain('There’s no dashboard “Gone”')
        ->and(mcpCall($this->workspace, mcpKey($this->workspace, scopes: [Scopes::READ]), 'update_dashboard', ['dashboard' => 'Launch day', 'name' => 'x'])['error'])->toBeTrue()
        ->and($dashboard->refresh()->name)->toBe('Launch day');
    $other = Workspace::factory()->create();
    expect(mcpCall($other, mcpKey($other), 'get_dashboard', ['dashboard' => (string) $dashboard->id])['error'])->toBeTrue();
});

test('why a figure changed is worked out, and says so when it didn’t', function () {
    $machine = Machine::query()->where('workspace_id', $this->workspace->id)->sole();
    $now = now()->getTimestamp();
    for ($ago = 2 * 86400; $ago > 3600; $ago -= 300) {
        OtelRequest::query()->create(['workspace_id' => $this->workspace->id, 'machine_id' => $machine->id, 'service' => 'shop', 'route' => 'GET /all', 'status' => 200, 'at' => $now - $ago - ($now - $ago) % 300, 'requests' => 10, 'errors' => 0, 'total_ms' => 10, 'b2' => 10]);
    }
    for ($ago = 3600; $ago > 0; $ago -= 300) {
        OtelRequest::query()->create(['workspace_id' => $this->workspace->id, 'machine_id' => $machine->id, 'service' => 'pay', 'route' => 'POST /pay', 'status' => 502, 'at' => $now - $ago - ($now - $ago) % 300, 'requests' => 10, 'errors' => 10, 'total_ms' => 10, 'b2' => 10]);
    }

    $why = mcpCall($this->workspace, $this->key, 'explain_change', ['query' => 'requests | show errors()', 'range' => '6h'])['data'];
    expect($why['verdict'])->toBe('moved')->and($why['summary'])->toContain('went up to')->and($why['when']['to'])->toBe('still going')->and($why['behindIt'][0]['app'])->toBe('pay')
        ->and($why['narrowedQuery'])->toContain('app == "pay"')->and($why['url'])->toContain('/monitors/explore?q=requests');
    expect(mcpCall($this->workspace, $this->key, 'explain_change', ['query' => 'requests | where app == "shop" | show errors()'])['data'])->toMatchArray(['verdict' => 'empty']);
    expect(mcpCall($this->workspace, $this->key, 'explain_change', ['query' => 'requests | show count()', 'from' => 'lately', 'to' => 'now'])['text'])->toContain('isn’t a time');
});

test('alerts on charts can be listed, changed and paused', function () {
    mcpCall($this->workspace, $this->key, 'create_chart_alert', ['name' => 'Busy', 'query' => 'requests | show count() by app | last 30m', 'side' => 'above', 'limit' => 50]);
    $alert = ChartAlert::query()->sole();
    $alert->forceFill(['state' => 'over', 'value' => 80, 'detail' => 'shop'])->save();
    $alert->events()->create(['value' => 80, 'detail' => 'shop', 'why' => 'All of it is GET /.', 'started_at' => now()->subMinutes(5)]);

    $listed = mcpCall($this->workspace, $this->key, 'list_chart_alerts')['data']['alerts'][0];
    expect($listed)->toMatchArray(['name' => 'Busy', 'state' => 'past its limit', 'limit' => 50, 'nowFor' => 'shop'])->and($listed['lastTimes'][0])->toMatchArray(['to' => 'still going', 'stoodOut' => 'All of it is GET /.']);

    $changed = mcpCall($this->workspace, $this->key, 'update_chart_alert', ['alert' => 'Busy', 'limit' => 200])['data'];
    expect($changed)->toMatchArray(['limit' => 200, 'looksBack' => '30m'])->and($alert->refresh())->limit_value->toBe(200.0)->state->toBe('new')->and($alert->events()->whereNull('ended_at')->count())->toBe(0);
    mcpCall($this->workspace, $this->key, 'update_chart_alert', ['alert' => (string) $alert->id, 'paused' => true]);
    expect($alert->refresh()->paused)->toBeTrue()->and(Activity::query()->whereIn('action', ['chart_alert.update', 'chart_alert.pause'])->count())->toBe(2)
        ->and(mcpCall($this->workspace, $this->key, 'update_chart_alert', ['alert' => 'Busy', 'paused' => true])['text'])->toContain('paused already')
        ->and(mcpCall($this->workspace, $this->key, 'update_chart_alert', ['alert' => 'Busy'])['text'])->toContain('Say what to change')
        ->and(mcpCall($this->workspace, $this->key, 'update_chart_alert', ['alert' => 'Busy', 'looks_back' => '9d'])['text'])->toContain('between 5 minutes and 24 hours');
});

test('traces can be found and read step by step', function () {
    $machine = Machine::query()->where('workspace_id', $this->workspace->id)->sole();
    $id = str_repeat('c1', 16);
    $at = now()->subMinutes(10)->getTimestampMs();
    $span = fn (string $span, ?string $parent, string $name, int $from, int $ms, array $more = []) => ['id' => $span, 'parent' => $parent, 'name' => $name, 'service' => 'pay', 'kind' => $parent === null ? 'server' : 'client', 'at' => ($at + $from) * 1000, 'us' => $ms * 1000, 'error' => false, ...$more];
    OtelTrace::query()->create(['workspace_id' => $this->workspace->id, 'machine_id' => $machine->id, 'trace_id' => $id, 'service' => 'pay', 'name' => 'POST /pay', 'started_at' => $at, 'duration_us' => 900_000, 'error' => true, 'failure' => 'Card declined', 'entry' => true, 'span_count' => 3, 'spans' => [
        $span('a', null, 'POST /pay', 0, 900, ['error' => true, 'message' => 'Card declined']), $span('b', 'a', 'SELECT orders', 10, 50, ['attributes' => ['db.query.text' => 'select * from orders']]), $span('c', 'a', 'POST stripe', 60, 800),
    ]]);

    expect(mcpCall($this->workspace, $this->key, 'list_traces', ['app' => 'pay', 'show' => 'errors'])['data']['traces'])->toHaveCount(1)
        ->and(mcpCall($this->workspace, $this->key, 'list_traces', ['app' => 'shop'])['data']['traces'])->toBe([]);
    $trace = mcpCall($this->workspace, $this->key, 'get_trace', ['trace' => $id])['data'];
    expect($trace['summary'])->toBe('POST /pay took 900 ms and failed')->and(array_column($trace['steps'], 'step'))->toBe(['POST /pay', '· SELECT orders', '· POST stripe'])
        ->and(array_column($trace['steps'], 'ownMs'))->toEqual([50, 50, 800])->and($trace['steps'][1]['query'])->toBe('select * from orders')->and($trace['steps'][0]['error'])->toBe('Card declined');
    expect(mcpCall($this->workspace, $this->key, 'get_trace', ['trace' => str_repeat('d', 32)])['error'])->toBeTrue();
    $other = Workspace::factory()->create();
    expect(mcpCall($other, mcpKey($other), 'get_trace', ['trace' => $id])['error'])->toBeTrue();
});
