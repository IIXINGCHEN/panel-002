<?php

use App\Models\Activity;
use App\Models\ChartAlert;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\MachineSample;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\MonitorAlert;
use App\Support\Explore\ChartAlerts;
use App\Support\Explore\Units;
use App\Support\Health\WorkspaceHealth;
use App\Support\Monitors\HostResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(now()->startOfHour()->addMinutes(30));
    $this->workspace = Workspace::factory()->create();
    $this->url = $this->workspace->url('/monitors/alerts');
    $this->web = Machine::factory()->for($this->workspace)->create(['name' => 'web-1']);
    $this->db = Machine::factory()->for($this->workspace)->create(['name' => 'db-1']);
    $this->actingAs($this->workspace->owner);
});

/** @return array<string, mixed> */
function chartAlertsInput(array $more = []): array
{
    return ['name' => 'CPU is high', 'query' => ['source' => 'machines', 'show' => ['avg(cpu)'], 'by' => ['machine']], 'looks_back' => '5m', 'limit_side' => 'above', 'limit_value' => 80, 'every' => 60, ...$more];
}

function chartAlertsCpu(Machine $machine, float $cpu): void
{
    MachineSample::query()->create(['machine_id' => $machine->id, 'ts' => now()->getTimestamp() - 60 - now()->getTimestamp() % 60, 'samples' => 1, 'cpu' => $cpu, 'cpu_max' => $cpu, 'mem_used' => 1]);
}

test('an alert goes off after two checks in a row, says which machine, and says when it’s over', function () {
    [$quiet, $busy] = [$this->web, $this->db];
    chartAlertsCpu($quiet, 10);
    chartAlertsCpu($busy, 95);

    $this->post($this->url, chartAlertsInput())->assertSessionHasNoErrors()->assertRedirect();
    $alert = $this->workspace->chartAlerts()->sole();
    // Looked at as it's made. Once is not enough.
    expect($alert->state)->toBe('new')->and($alert->misses)->toBe(1)->and($alert->value)->toBe(95.0)->and($alert->detail)->toBe('db-1');
    Notification::assertNothingSent();

    $this->travel(1)->minutes();
    $this->artisan('charts:alerts')->assertSuccessful()->expectsOutputToContain('Checked 1 alerts.');
    expect($alert->refresh()->state)->toBe('over')->and($alert->events()->sole()->value)->toBe(95.0);
    Notification::assertSentTo($this->workspace->owner, MonitorAlert::class, fn (MonitorAlert $sent) => str_contains($sent->subject, 'CPU is high is above its limit') && str_contains(implode(' ', $sent->lines), 'CPU average is 95% for db-1.') && str_contains(implode(' ', $sent->lines), 'The limit is 80%, over the last 5m.'));
    expect(array_column(app(WorkspaceHealth::class)->issues($this->workspace), 'id'))->toContain("alert-{$alert->id}-over");

    // Still over: nobody is told twice, and the worst of it is kept.
    $this->travel(1)->minutes();
    chartAlertsCpu($busy, 99);
    $this->artisan('charts:alerts');
    Notification::assertSentTimes(MonitorAlert::class, 1);
    expect($alert->refresh()->events()->sole()->value)->toBe(97.0);

    $this->travel(20)->minutes();
    chartAlertsCpu($busy, 20);
    $this->artisan('charts:alerts');
    expect($alert->refresh()->state)->toBe('ok')->and($alert->value)->toBe(20.0)->and($alert->events()->sole()->ended_at)->not->toBeNull();
    Notification::assertSentTimes(MonitorAlert::class, 2);
    expect(Activity::query()->where('action', 'like', 'chart_alert.%')->orderBy('id')->pluck('action')->all())->toBe(['chart_alert.add', 'chart_alert.over', 'chart_alert.ok']);

    $this->get($this->url.'/'.$alert->id)->assertOk()->assertInertia(fn (Assert $page) => $page->component('workspace/ChartAlertShow')->where('alert.state', 'ok')->where('alert.figure', 'CPU average')->where('alert.unit', 'percent')->has('events', 1));
    $this->get($this->url)->assertInertia(fn (Assert $page) => $page->component('workspace/ChartAlerts')->has('alerts', 1)->where('alerts.0.value', 20));
});

test('one odd check is forgotten, and nothing to measure is neither side of the limit', function () {
    chartAlertsCpu($this->web, 95);
    $this->post($this->url, chartAlertsInput(['limit_side' => 'above']));
    $alert = $this->workspace->chartAlerts()->sole();
    $this->travel(10)->minutes();
    $this->artisan('charts:alerts');

    expect($alert->refresh()->state)->toBe('ok')->and($alert->misses)->toBe(0)->and($alert->value)->toBeNull();
    Notification::assertNothingSent();
});

test('a count below its limit says when something stopped, as long as it isn’t split', function (array $by, string $state) {
    $this->post($this->url, chartAlertsInput(['query' => ['source' => 'jobs', 'show' => ['count()'], 'by' => $by], 'looks_back' => '1h', 'limit_side' => 'below', 'limit_value' => 1]))->assertSessionHasNoErrors();
    $this->travel(1)->minutes();
    $this->artisan('charts:alerts');

    expect($this->workspace->chartAlerts()->sole()->state)->toBe($state);
})->with([[[], 'over'], [['kind'], 'ok']]);

test('below a limit, the lowest group is the one that counts', function () {
    chartAlertsCpu($this->web, 4);
    chartAlertsCpu($this->db, 60);
    $this->post($this->url, chartAlertsInput(['limit_side' => 'below', 'limit_value' => 5]));

    expect($this->workspace->chartAlerts()->sole())->detail->toBe('web-1')->misses->toBe(1);
});

test('it’s sent wherever the workspace’s other alerts go, unless that kind is off', function () {
    $this->workspace->forceFill(['alert_email' => false, 'alert_webhook_url' => 'https://hooks.example.com/x'])->save();
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        public function resolve(string $host): array
        {
            return ['93.184.215.14'];
        }
    });
    Http::fake(['*' => Http::response('ok')]);
    chartAlertsCpu($this->web, 95);
    $this->post($this->url, chartAlertsInput());
    $this->travel(1)->minutes();
    $this->artisan('charts:alerts');
    Http::assertSent(fn ($request) => str_contains($request->body(), 'chart.over') && str_contains($request->body(), 'CPU is high'));

    $sent = Http::recorded()->count();
    $this->workspace->refresh()->forceFill(['alert_muted' => ['charts']])->save();
    $this->workspace->chartAlerts()->update(['state' => 'ok', 'misses' => 1, 'next_at' => now()]);
    $this->artisan('charts:alerts');
    expect($this->workspace->chartAlerts()->sole()->state)->toBe('over')->and(Http::recorded()->count())->toBe($sent);
    $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('muted', true));
});

test('a paused one isn’t checked, and changing one starts it over', function () {
    chartAlertsCpu($this->web, 95);
    $this->post($this->url, chartAlertsInput());
    $alert = $this->workspace->chartAlerts()->sole();
    $this->travel(1)->minutes();
    $this->artisan('charts:alerts');
    expect($alert->refresh()->state)->toBe('over');

    $this->put($this->url.'/'.$alert->id, chartAlertsInput(['name' => 'Higher', 'limit_value' => 99]))->assertSessionHasNoErrors();
    expect($alert->refresh())->name->toBe('Higher')->state->toBe('ok')->and($alert->events()->whereNull('ended_at')->count())->toBe(0);

    $this->patch($this->url.'/'.$alert->id.'/pause', ['paused' => true]);
    $checked = $alert->refresh()->checked_at;
    $this->travel(5)->minutes();
    $this->artisan('charts:alerts')->expectsOutputToContain('Checked 0 alerts.');
    expect($alert->refresh()->checked_at->equalTo($checked))->toBeTrue()->and($alert->paused)->toBeTrue();
    $this->patch($this->url.'/'.$alert->id.'/pause', ['paused' => false]);
    $this->artisan('charts:alerts')->expectsOutputToContain('Checked 1 alerts.');

    $this->delete($this->url.'/'.$alert->id)->assertRedirect($this->url);
    expect(ChartAlert::query()->count())->toBe(0);
});

test('one that can’t be worked out says so and wakes nobody', function () {
    $alert = $this->workspace->chartAlerts()->create([...ChartAlerts::validate(chartAlertsInput(), $this->workspace), 'state' => 'ok', 'next_at' => now()]);
    $alert->forceFill(['query' => [...$alert->query, 'show' => ['avg(gone)']]])->save();
    $this->artisan('charts:alerts');

    expect($alert->refresh())->state->toBe('ok')->and($alert->error)->toContain('no figure “avg(gone)”')->and($alert->next_at->isFuture())->toBeTrue();
    Notification::assertNothingSent();
    $this->get($this->url)->assertOk();
    $this->get($this->url.'/'.$alert->id)->assertOk();
});

test('what can’t be watched is refused', function (array $more, string $field) {
    $this->post($this->url, chartAlertsInput($more))->assertSessionHasErrors($field);
    expect(ChartAlert::query()->count())->toBe(0);
})->with([
    'too far back' => [['looks_back' => '7d'], 'looks_back'],
    'no limit' => [['limit_value' => ''], 'limit_value'],
    'a limit in words' => [['limit_value' => 'lots'], 'limit_value'],
    'too often' => [['every' => 5], 'every'],
    'a heat map' => [['query' => ['source' => 'requests', 'show' => ['spread(duration)']]], 'query'],
    'no such field' => [['query' => ['source' => 'requests', 'by' => ['colour']]], 'query'],
    'a metric nobody named' => [['query' => ['source' => 'metrics', 'show' => ['avg(value)']]], 'query'],
]);

test('people who can’t change machines can look and not touch, and other workspaces see nothing', function () {
    $alert = $this->workspace->chartAlerts()->create([...ChartAlerts::validate(chartAlertsInput(), $this->workspace)]);
    $viewer = User::factory()->create();
    $this->workspace->members()->attach($viewer, ['role' => 'viewer']);

    $this->workspace->forceFill(['alert_webhook_url' => 'https://hooks.example.com/secret'])->save();
    $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('settings.webhook', 'https://hooks.example.com/secret')->where('settings.muted', []));

    $this->actingAs($viewer)->get($this->url.'/'.$alert->id)->assertOk()->assertInertia(fn (Assert $page) => $page->where('canManage', false));
    $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('settings.webhook', null)->where('settings.webhookSet', true));
    $this->post($this->url, chartAlertsInput())->assertForbidden();
    $this->put($this->url.'/'.$alert->id, chartAlertsInput())->assertForbidden();
    $this->patch($this->url.'/'.$alert->id.'/pause', ['paused' => true])->assertForbidden();
    $this->delete($this->url.'/'.$alert->id)->assertForbidden();

    $other = Workspace::factory()->create();
    $this->actingAs($other->owner)->get($other->url('/monitors/alerts/'.$alert->id))->assertNotFound();
    $this->delete($other->url('/monitors/alerts/'.$alert->id))->assertNotFound();
});

test('figures are said the way people read them', function (?float $value, string $unit, string $said) {
    expect(Units::show($value, $unit))->toBe($said);
})->with([[null, 'ms', 'nothing'], [12.5, 'ms', '12.5 ms'], [1500, 'ms', '1.5 s'], [120000, 'ms', '2 min'], [99.987, 'percent', '100%'], [1536, 'bytes', '1.5 KB'], [3 * 1024 ** 5, 'bytes', '3,072 TB'], [2048, 'bytes_per_second', '2 KB/s'], [.254, 'per_minute', '0.25 a minute'], [12345, 'number', '12,345']]);

test('the message says who’s behind it and what was deployed just before', function () {
    $now = now()->getTimestamp();
    for ($ago = 2 * 86400; $ago > 0; $ago -= 300) {
        $at = $now - $ago - ($now - $ago) % 300;
        $row = fn (string $route, int $status, int $count) => ['workspace_id' => $this->workspace->id, 'machine_id' => $this->web->id, 'service' => 'checkout', 'route' => $route, 'status' => $status, 'at' => $at, 'requests' => $count, 'errors' => $status >= 500 ? $count : 0, 'total_ms' => 10, 'b2' => $count];
        DB::table('otel_requests')->insert([$row('GET /', 200, 50), $row('POST /pay', 200, 50), ...($ago <= 1800 ? [$row('POST /pay', 504, 60)] : [])]);
    }
    DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $this->web->id, 'kind' => 'deploy', 'service' => 'checkout', 'state' => 'succeeded', 'command' => ['job' => ['commit' => 'c81f2ab9d0']], 'created_at' => now()->subMinutes(42), 'finished_at' => now()->subMinutes(40)]);
    $alert = $this->workspace->chartAlerts()->create(['name' => 'Failing', 'query' => ['source' => 'requests', 'show' => ['error_rate()'], 'by' => ['app']], 'looks_back' => '15m', 'limit_side' => 'above', 'limit_value' => 5, 'every' => 60, 'misses' => 1]);

    app(ChartAlerts::class)->check($alert);

    $event = $alert->events()->sole();
    expect($event->why)->toContain('POST /pay')->toContain('before it started: checkout was deployed (c81f2ab)');
    Notification::assertSentTo($this->workspace->owner, MonitorAlert::class, fn (MonitorAlert $sent) => str_contains(implode(' ', $sent->toMail($this->workspace->owner)->introLines ?? []).json_encode($sent), 'POST'));
    $this->get($this->url.'/'.$alert->id)->assertInertia(fn (Assert $page) => $page->where('events.0.why', $event->why));
});

test('an alert goes out without reasons when nothing stands out', function () {
    chartAlertsCpu($this->web, 95);
    $alert = $this->workspace->chartAlerts()->create([...chartAlertsInput(), 'misses' => 1]);
    app(ChartAlerts::class)->check($alert);
    expect($alert->refresh()->state)->toBe('over')->and($alert->events()->sole()->why)->toBeNull();
    Notification::assertSentTo($this->workspace->owner, MonitorAlert::class);
});
