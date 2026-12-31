<?php

use App\Models\Activity;
use App\Models\ChartDashboard;
use App\Models\Machine;
use App\Models\OtelRequest;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function () {
    config()->set('services.groq.key', 'test-key');
    config()->set('services.groq.model', 'openai/gpt-oss-120b');
    $this->travelTo(now()->startOfHour()->addMinutes(30));
    $this->workspace = Workspace::factory()->create();
    $this->web = Machine::factory()->for($this->workspace)->create(['name' => 'web-1']);
    $at = now()->getTimestamp() - 600;
    foreach ([['shop', 'GET /', 200, 80], ['checkout', 'POST /pay', 504, 20]] as [$app, $route, $status, $count]) {
        OtelRequest::query()->create(['workspace_id' => $this->workspace->id, 'machine_id' => $this->web->id, 'service' => $app, 'route' => $route, 'status' => $status, 'at' => $at - $at % 300, 'requests' => $count, 'errors' => $status >= 500 ? $count : 0, 'total_ms' => 10, 'b2' => $count]);
    }
    $this->actingAs($this->workspace->owner);
});

/**
 * What the model says each time it's asked, in order.
 *
 * @param  list<string|array<string, array<string, mixed>>>  $turns  words, or tools to call by name
 */
function chartsModel(array $turns): void
{
    $sequence = Http::sequence();
    foreach ($turns as $n => $turn) {
        $calls = is_array($turn) ? array_map(fn (string $name, array $arguments) => ['id' => "call_{$name}{$n}", 'type' => 'function', 'function' => ['name' => $name, 'arguments' => json_encode((object) $arguments)]], array_keys($turn), $turn) : null;
        $sequence->push(['model' => 'openai/gpt-oss-120b', 'choices' => [['message' => array_filter(['role' => 'assistant', 'content' => is_string($turn) ? $turn : '', 'tool_calls' => $calls])]]]);
    }
    Http::fake(['api.groq.com/*' => $sequence]);
}

/** @return list<array<string, mixed>> */
function chartsSaid(string $body): array
{
    return array_values(array_map(fn (string $line) => json_decode($line, true), array_filter(explode("\n", $body))));
}

/** @return list<array<string, mixed>> what was sent to the model the nth time */
function chartsSent(int $n): array
{
    return Http::recorded()[$n][0]['messages'];
}

test('a dashboard is asked for with its layout, and opens once it’s approved', function () {
    $first = [
        ['title' => 'Failure rate', 'query' => 'requests | where app == "checkout" | show error_rate()', 'chart' => 'number', 'about' => 'How many of 100 requests failed. Anything over 1 is worth a look.'],
        ['title' => 'Requests', 'query' => 'requests | where app == "checkout" | show rate() by request', 'chart' => 'area'],
    ];
    $rest = [
        ['title' => 'Slowest', 'query' => 'requests | where app == "checkout" | show p95(duration) by request', 'chart' => 'list'],
        ['title' => 'Requests in all', 'query' => 'requests | where app == "checkout" | show count()', 'chart' => 'number'],
        ['title' => 'Every request', 'query' => 'requests | where app == "checkout" | show count(), error_rate() by request, status', 'chart' => 'table', 'width' => 8],
    ];
    chartsModel([
        ['load_tools' => ['names' => ['create_dashboard', 'query_data']]],
        ['create_dashboard' => ['name' => 'Checkout', 'charts' => $first]],
        ['create_dashboard' => ['name' => 'Checkout', 'charts' => [...$first, ...$rest]]],
        'It’s open now. The failure rate is at the top.',
    ]);

    $events = chartsSaid($this->post($this->workspace->url('/assistant'), ['message' => 'Make me a dashboard for checkout', 'path' => '/machines'])->assertOk()->streamedContent());
    $approval = collect($events)->firstWhere('type', 'approval');
    expect($approval)->toMatchArray(['tool' => 'create_dashboard', 'title' => 'Make the dashboard “Checkout”', 'fields' => []])
        ->and($approval['preview']['name'])->toBe('Checkout')->and($approval['preview'])->not->toHaveKey('check')
        ->and($approval['preview']['charts'][0])->toMatchArray(['title' => 'Failure rate', 'chart' => 'number', 'w' => 3, 'h' => 2])
        ->and($approval['preview']['charts'][0]['shows'])->toContain('100%')
        ->and(array_map(fn (array $one) => [$one['w'], $one['h']], $approval['preview']['charts']))->toBe([[3, 2], [6, 4], [4, 5], [3, 2], [8, 5]])
        ->and(collect(chartsSent(2))->last()['content'])->toContain('thin for a whole page')
        // With the charts to add, about the same app, and none it has already.
        ->toContain('number “Requests”: requests | where app == "checkout" | show count();')
        ->toContain('list “Slowest requests”: requests | where app == "checkout" | show p95(duration) by request')
        ->toContain('| show count(), p95(duration), error_rate() by request | top 25')->not->toContain('“Failure rate”')
        ->and(ChartDashboard::query()->count())->toBe(0);
    // It learns how a query is written once it has a tool that takes one, and not before.
    expect(chartsSent(0)[0]['content'])->not->toContain('A query is steps with |')
        ->and(chartsSent(1)[0]['content'])->toContain('A query is steps with |')->toContain('Apps with requests: shop, checkout')->toContain('Charts, dashboards and why things change');

    $events = chartsSaid($this->post($this->workspace->url('/assistant/decide'), ['chat' => $events[0]['id'], 'call' => $approval['id'], 'approve' => true])->assertOk()->streamedContent());
    $made = $this->workspace->chartDashboards()->sole();
    expect(collect($events)->firstWhere('type', 'navigate')['url'])->toBe($this->workspace->url('/monitors/dashboards/'.$made->id))
        ->and($made->tiles[0]['about'])->toContain('worth a look')->and($made->user_id)->toBe($this->workspace->owner_id)
        ->and(Activity::query()->where('action', 'chart_dashboard.add')->sole()->subject)->toBe('Checkout');
});

test('a query that doesn’t work, or finds nothing, goes back to the model before anyone is asked', function () {
    $charts = fn (string $query) => ['create_dashboard' => ['name' => 'Shop', 'charts' => [['title' => 'Requests', 'query' => $query]]]];
    chartsModel([$charts('requests | show cuont()'), $charts('requests | where app == "shpo" | show count()'), $charts('requests | where app == "shop" | show count()')]);

    $events = chartsSaid($this->post($this->workspace->url('/assistant'), ['message' => 'A dashboard for the shop', 'path' => '/monitors/dashboards'])->assertOk()->streamedContent());

    expect(array_column($events, 'type'))->toBe(['chat', 'approval', 'done'])
        ->and(collect(chartsSent(1))->last()['content'])->toContain('Did you mean count()?')->toContain('hasn’t been asked yet')
        ->and(collect(chartsSent(2))->last()['content'])->toContain('nothing to show')->toContain('“Requests”');
});

test('charts without sizes fill the page: numbers, then over time, then where', function () {
    $about = fn (string $title, string $chart, string $show) => ['title' => $title, 'query' => "requests | show {$show}", 'chart' => $chart];
    chartsModel([['create_dashboard' => ['name' => 'Apps', 'charts' => [
        $about('Slowest', 'pie', 'p95(duration) by request'),
        $about('Over time', 'timeseries', 'p95(duration) by time'),
        $about('Averages', 'bars', 'avg(duration) by app'),
        $about('Requests', 'stat', 'count()'),
        $about('How long', 'line', 'spread(duration)'),
        $about('Failed', 'number', 'error_rate()'),
        $about('Busy', 'area', 'rate() by app'),
        $about('Every one', 'table', 'count(), error_rate() by request'),
    ]]]]);

    $events = chartsSaid($this->post($this->workspace->url('/assistant'), ['message' => 'A dashboard for my apps', 'path' => '/monitors/dashboards'])->streamedContent());
    expect(array_map(fn (array $one) => [$one['title'], $one['chart'], $one['w']], collect($events)->firstWhere('type', 'approval')['preview']['charts']))->toBe([
        ['Requests', 'number', 6], ['Failed', 'number', 6],
        ['Over time', 'line', 6], ['How long', 'heat', 6], ['Busy', 'area', 12],
        ['Slowest', 'list', 4], ['Averages', 'list', 4], ['Every one', 'table', 4],
    ]);
});

test('a second thought that’s never finished still gets the person what was drafted', function (string $said) {
    $chart = fn (string $title, string $chart, string $show) => ['title' => $title, 'query' => "requests | where app == \"checkout\" | show {$show}", 'chart' => $chart];
    chartsModel([['create_dashboard' => ['name' => 'Checkout', 'charts' => [$chart('Requests', 'area', 'rate()'), $chart('Failed', 'number', 'error_rate()'), $chart('Failing', 'list', 'errors() by request')]]], $said, $said, 'It’s open.']);

    $events = chartsSaid($this->post($this->workspace->url('/assistant'), ['message' => 'A dashboard for checkout', 'path' => '/monitors/dashboards'])->streamedContent());
    $approval = collect($events)->firstWhere('type', 'approval');
    // The charts it wrote, and what it was told was missing.
    expect(array_column($events, 'type'))->toBe(['chat', 'approval', 'done'])->and($approval['preview'])->not->toHaveKeys(['check', 'instead'])
        ->and(array_column($approval['preview']['charts'], 'title'))->toBe(['Failed', 'Requests', 'Half are faster than', '95% are faster than', 'Requests', 'How long requests take', 'Failing', 'Slowest requests'])
        ->and(collect(chartsSent(2))->last()['content'])->toContain('hasn’t been asked yet')->toContain('Call create_dashboard again');

    $this->post($this->workspace->url('/assistant/decide'), ['chat' => $events[0]['id'], 'call' => $approval['id'], 'approve' => true])->assertOk()->streamedContent();
    expect($this->workspace->chartDashboards()->sole()->name)->toBe('Checkout')
        // Every tool call the model is shown again has its answer.
        ->and(collect(chartsSent(3))->where('role', 'tool')->pluck('tool_call_id')->sort()->values()->all())
        ->toBe(collect(chartsSent(3))->pluck('tool_calls')->filter()->flatten(1)->pluck('id')->sort()->values()->all());
})->with(['nothing' => '', 'that it’s done, which it isn’t' => 'Created the dashboard “Checkout”.']);

test('a failure rate of only the failures goes back to be put right', function () {
    $rate = fn (string $where) => ['create_dashboard' => ['name' => 'Failures', 'charts' => [['title' => 'Failure rate', 'query' => "requests {$where}| show error_rate()", 'chart' => 'number']]]];
    chartsModel([$rate('| where status >= 500 '), $rate('')]);
    $events = chartsSaid($this->post($this->workspace->url('/assistant'), ['message' => 'A dashboard with my failure rate', 'path' => '/monitors/dashboards'])->streamedContent());
    expect(collect(chartsSent(1))->last()['content'])->toContain('filtering by status first makes it wrong: “Failure rate”')
        ->and($events[1]['preview']['charts'][0]['shows'])->toContain('20%');
});

test('one chart is all they get when that’s all they asked for', function () {
    chartsModel([['create_dashboard' => ['name' => 'Requests', 'charts' => [['title' => 'Requests', 'query' => 'requests | show rate()', 'chart' => 'area']]]], 'Made it.', 'Made it.']);
    $events = chartsSaid($this->post($this->workspace->url('/assistant'), ['message' => 'A dashboard with one chart: requests', 'path' => '/monitors/dashboards'])->streamedContent());
    expect(array_column($events, 'type'))->toBe(['chat', 'approval', 'done'])->and($events[1]['preview']['charts'])->toHaveCount(1);
});

test('a question back to the person is put to them', function () {
    chartsModel([['create_dashboard' => ['name' => 'Requests', 'charts' => [['title' => 'Requests', 'query' => 'requests | show rate()', 'chart' => 'area']]]], 'Which app is it about?']);
    $events = chartsSaid($this->post($this->workspace->url('/assistant'), ['message' => 'A dashboard for the app', 'path' => '/monitors/dashboards'])->streamedContent());
    expect(array_column($events, 'text'))->toBe(['Which app is it about?'])->and(array_column($events, 'type'))->not->toContain('approval');
});

test('an empty answer is asked for once more, and never left at nothing', function () {
    chartsModel(['', 'Two requests in ten fail.']);
    expect(array_column(chartsSaid($this->post($this->workspace->url('/assistant'), ['message' => 'How are my apps?', 'path' => '/monitors/explore'])->streamedContent()), 'text'))->toBe(['Two requests in ten fail.']);
});

test('the thin spaces some models write come out as ordinary ones', function () {
    $ask = fn () => chartsSaid($this->post($this->workspace->url('/assistant'), ['message' => 'How slow is checkout?', 'path' => '/monitors/dashboards'])->streamedContent());
    chartsModel(["It’s 1.72\u{202F}s now:\n\n*\u{202F}checkout\n*\u{00A0}shop"]);
    expect(array_column($ask(), 'text'))->toBe(["It’s 1.72 s now:\n\n* checkout\n* shop"]);
});

test('and so do the names and queries it writes', function () {
    $draft = ['create_dashboard' => ['name' => "Checkout\u{202F}speed", 'charts' => [['title' => "95th\u{2011}percentile\u{00A0}time", 'query' => "requests\u{202F}| show p95(duration)", 'chart' => 'line']]]];
    chartsModel([$draft, $draft]);
    $approval = collect(chartsSaid($this->post($this->workspace->url('/assistant'), ['message' => 'A dashboard of how fast checkout is', 'path' => '/monitors/dashboards'])->streamedContent()))->firstWhere('type', 'approval');
    expect($approval['title'])->toBe('Make the dashboard “Checkout speed”')->and($approval['preview']['name'])->toBe('Checkout speed')
        ->and($approval['preview']['charts'][0]['title'])->toBe('95th-percentile time');
});

test('nothing at all, twice, says so', function () {
    chartsModel(['', '']);
    expect(array_column(chartsSaid($this->post($this->workspace->url('/assistant'), ['message' => 'How are my apps?', 'path' => '/monitors/explore'])->streamedContent()), 'text')[0])->toContain('I got stuck on that one');
});

test('a chart that’s meant to be empty is asked about the second time', function () {
    $empty = ['create_dashboard' => ['name' => 'Soon', 'charts' => [['title' => 'Orders', 'query' => 'requests | where app == "orders" | show count()']]]];
    chartsModel([$empty, $empty]);

    $events = chartsSaid($this->post($this->workspace->url('/assistant'), ['message' => 'A dashboard for orders, which starts tomorrow', 'path' => '/monitors/dashboards'])->streamedContent());
    expect(array_column($events, 'type'))->toBe(['chat', 'approval', 'done']);
});

test('pressing Explain sends the chart and what it shows, and the answer can draw one', function () {
    chartsModel([
        ['explain_change' => ['query' => 'requests | show error_rate()', 'range' => '6h']],
        ['show_chart' => ['title' => 'Failures by app', 'query' => 'requests | show errors() by app', 'chart' => 'bars', 'range' => '6h']],
        'One in five requests failed, all of them checkout.',
    ]);

    $events = chartsSaid($this->post($this->workspace->url('/assistant'), [
        'message' => 'Explain this chart', 'path' => '/acme/monitors/explore', 'search' => '?q='.rawurlencode('requests | show count()').'&range=24h', 'timezone' => 'Europe/London',
        'chart' => ['title' => 'Failure rate', 'query' => 'requests | show error_rate()', 'range' => '6h'],
    ])->assertOk()->streamedContent());

    expect(array_column($events, 'type'))->toBe(['chat', 'step', 'result', 'chart', 'text', 'done'])
        ->and($events[3]['chart'])->toMatchArray(['title' => 'Failures by app', 'chart' => 'bars', 'range' => '6h'])->and($events[3]['chart']['query']['by'])->toBe(['app']);
    $sent = chartsSent(0);
    expect($sent[1]['content'])->toStartWith('Explain this chart')->toContain('“Failure rate”')->toContain('requests | show error_rate()')->toContain('20%')
        ->and($sent[0]['content'])->toContain('That’s Explore')->toContain('where they are (Europe/London)')
        ->and(array_column(array_column(Http::recorded()[0][0]['tools'], 'function'), 'name'))->toContain('explain_change', 'query_data', 'create_dashboard', 'show_chart')
        ->and(collect(chartsSent(2))->last()['content'])->toContain('The chart is in the chat now')->toContain('checkout: 20');
});

test('it knows which dashboard, alert or trace someone is looking at', function () {
    $dashboard = $this->workspace->chartDashboards()->create(['name' => 'Shop', 'looks_back' => '6h', 'tiles' => [['id' => 'a1', 'kind' => 'chart', 'title' => 'Busy', 'w' => 6, 'h' => 4, 'chart' => 'line', 'query' => ['source' => 'requests', 'show' => ['rate()']], 'range' => null]]]);
    $alert = $this->workspace->chartAlerts()->create(['name' => 'Failing', 'query' => ['source' => 'requests', 'show' => ['error_rate()']], 'looks_back' => '15m', 'limit_side' => 'above', 'limit_value' => 5, 'every' => 60, 'state' => 'over', 'value' => 20]);
    foreach ([["/monitors/dashboards/{$dashboard->id}", 'the dashboard “Shop” (id '.$dashboard->id.')', '“Busy” requests | show rate()'], ["/monitors/alerts/{$alert->id}", '"name":"Failing"', 'past its limit'], ['/monitors/alerts', 'Past their limit now: Failing', 'the alerts on charts']] as [$path, $first, $second]) {
        Http::swap(new Factory);
        chartsModel(['Fine.']);
        $this->post($this->workspace->url('/assistant'), ['message' => 'What’s this?', 'path' => $path])->streamedContent();
        expect(chartsSent(0)[0]['content'])->toContain($first)->toContain($second);
    }

    // Someone else's is nobody's business.
    $other = Workspace::factory()->create()->chartDashboards()->create(['name' => 'Secret plans', 'looks_back' => '6h', 'tiles' => []]);
    Http::swap(new Factory);
    chartsModel(['Fine.']);
    $this->post($this->workspace->url('/assistant'), ['message' => 'What’s this?', 'path' => "/monitors/dashboards/{$other->id}"])->streamedContent();
    expect(chartsSent(0)[0]['content'])->not->toContain('Secret plans');
});

test('someone who can only look gets charts and reasons, and no way to change a dashboard', function () {
    $viewer = User::factory()->create();
    $this->workspace->members()->attach($viewer, ['role' => 'viewer']);
    chartsModel([['create_dashboard' => ['name' => 'Mine', 'template' => 'apps']], 'Your role can’t make dashboards.']);

    $events = chartsSaid($this->actingAs($viewer)->post($this->workspace->url('/assistant'), ['message' => 'Make a dashboard', 'path' => '/monitors/dashboards'])->streamedContent());
    expect(collect($events)->firstWhere('type', 'result')['ok'])->toBeFalse()->and(ChartDashboard::query()->count())->toBe(0)
        ->and(array_column(array_column(Http::recorded()[0][0]['tools'], 'function'), 'name'))->toContain('query_data', 'show_chart')->not->toContain('create_dashboard');
});

test('plain words become a query that works', function () {
    chartsModel([
        ['show_query' => ['query' => 'requests | show failures() by app', 'chart' => 'bars', 'note' => 'x']],
        ['show_query' => ['query' => 'requests | show errors() by app', 'chart' => 'bars', 'range' => '7d', 'note' => 'Failed requests for each app over the week.']],
    ]);

    $this->postJson($this->workspace->url('/monitors/explore/words'), ['words' => 'which app fails most this week', 'text' => 'requests | show count()', 'range' => '24h'])->assertOk()
        ->assertExactJson(['text' => "requests\n| show errors() by app", 'chart' => 'bars', 'range' => '7d', 'note' => 'Failed requests for each app over the week.']);
    expect(chartsSent(0)[1]['content'])->toContain('requests | show count()')->toContain('which app fails most this week')
        ->and(collect(chartsSent(1))->last())->toMatchArray(['role' => 'tool'])->and(collect(chartsSent(1))->last()['content'])->toContain('Error: ');
});

test('plain words that can’t be answered say why, and use up a message', function () {
    chartsModel([['cannot_show' => ['why' => 'There’s nothing here about the weather.']]]);
    $url = $this->workspace->url('/monitors/explore/words');
    $this->postJson($url, ['words' => 'is it raining'])->assertStatus(422)->assertJsonPath('message', 'There’s nothing here about the weather.');
    expect(RateLimiter::attempts("assistant:hour:{$this->workspace->id}"))->toBe(1);
    $this->postJson($url, ['words' => ''])->assertStatus(422);

    RateLimiter::increment("assistant:hour:{$this->workspace->id}", 3600, 30);
    $this->postJson($url, ['words' => 'busy apps'])->assertStatus(429)->assertJsonPath('message', fn (string $said) => str_contains($said, 'messages to Ask AI'));
});

test('without a model the pages leave out what needs one', function (string $key, bool $ai) {
    config()->set('services.groq.key', $key);
    $this->get($this->workspace->url('/monitors/explore'))->assertInertia(fn ($page) => $page->where('ai', $ai));
    $this->get($this->workspace->url('/monitors/dashboards'))->assertInertia(fn ($page) => $page->where('ai', $ai));
    $ai || $this->postJson($this->workspace->url('/monitors/explore/words'), ['words' => 'busy apps'])->assertStatus(503)->assertJsonPath('message', fn (string $said) => str_contains($said, 'no model key'));
})->with([['', false], ['test-key', true]]);

test('the time zone a browser gives is understood, old names and all', function (string $zone) {
    chartsModel(['Hello.']);

    $this->post($this->workspace->url('/assistant'), ['message' => 'Hi', 'path' => '/monitors/explore', 'timezone' => $zone])->assertOk()->assertSessionHasNoErrors()->streamedContent();
    expect(Http::recorded())->toHaveCount(1);
})->with(['Europe/London', 'an old name' => 'Asia/Calcutta', 'one that isn’t' => 'Mars/Base']);
