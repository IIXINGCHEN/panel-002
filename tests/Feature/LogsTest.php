<?php

use App\Enums\Plan;
use App\Models\Activity;
use App\Models\LogEntry;
use App\Models\Machine;
use App\Models\OtelTrace;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Logs\LogCounts;
use App\Support\Logs\LogGroups;
use App\Support\Logs\LogLevel;
use App\Support\Logs\LogQuota;
use App\Support\Logs\LogVolume;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
});

/**
 * @return array{0: Workspace, 1: Machine}
 */
function logsMachine(Plan $plan = Plan::Pro): array
{
    $workspace = Workspace::factory()->onPlan($plan)->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'Web One']);
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'inventory' => ['scanned_at' => now()->getTimestamp(), 'complete' => true, 'listeners' => [], 'services' => [
            ['key' => 'docker:aaa', 'name' => 'umami-umami-1', 'kind' => 'app', 'manager' => 'docker', 'status' => 'running', 'ports' => []],
            ['key' => 'systemd:nginx.service', 'name' => 'nginx.service', 'kind' => 'web', 'manager' => 'systemd', 'status' => 'running', 'ports' => []],
        ]],
    ])->save();

    return [$workspace, $machine];
}

/** @param  list<array<string, mixed>>  $lines */
function shipLogs(Machine $machine, array $lines, array $extra = []): void
{
    test()->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', [
        'envelopes' => [
            ['v' => 1, 'kind' => 'logs', 'payload' => ['lines' => $lines, 'dropped' => 0]],
            ...$extra,
        ],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
}

function logLine(string $line, array $overrides = []): array
{
    return ['service' => 'docker:aaa', 'name' => 'umami-umami-1', 'ts' => now()->getTimestampMs(), 'stream' => 'stdout', 'line' => $line, ...$overrides];
}

function logsUrl(Workspace $workspace, string $path = '/logs'): string
{
    return $workspace->url().$path;
}

test('shipped lines are stored with a level and a stable service name', function () {
    [, $machine] = logsMachine();

    shipLogs($machine, [
        logLine('GET / 200'),
        logLine('[ERROR] connect ECONNREFUSED 127.0.0.1:5432', ['stream' => 'stderr']),
        ['service' => 'systemd:nginx.service', 'ts' => now()->getTimestampMs(), 'stream' => 'journal', 'priority' => 4, 'line' => 'upstream slow'],
        ['service' => 'docker:aaa', 'line' => ['not a string']],
        logLine('   '),
    ]);

    $lines = LogEntry::query()->orderBy('id')->get();

    expect($lines)->toHaveCount(3)
        ->and($lines[0]->only(['service', 'service_key', 'level', 'stream']))->toBe(['service' => 'umami-umami-1', 'service_key' => 'docker:aaa', 'level' => 'info', 'stream' => 'stdout'])
        ->and($lines[1]->level)->toBe('error')
        ->and($lines[2]->only(['service', 'level']))->toBe(['service' => 'nginx.service', 'level' => 'warn']);
});

test('an unknown envelope kind is skipped, not the whole batch', function () {
    [, $machine] = logsMachine();

    shipLogs($machine, [logLine('hello')], [['v' => 1, 'kind' => 'something_new', 'payload' => ['x' => 1]]]);

    expect(LogEntry::query()->count())->toBe(1);
});

test('levels are read the way people read them', function (string $line, ?int $priority, string $level) {
    expect(LogLevel::detect($line, $priority))->toBe($level);
})->with([
    ['plain line', null, 'info'],
    ['2026-10-05 12:00:00 ERROR boom', null, 'error'],
    ['level=warn msg="slow query"', null, 'warn'],
    ['{"level":50,"msg":"fail"}', null, 'error'],
    ['{"level":"debug","msg":"x"}', null, 'debug'],
    ['request finished with no error', null, 'info'],
    ['[warn] disk at 91%', null, 'warn'],
    ['error: could not bind :80', null, 'error'],
    ['GET /errors 200', null, 'info'],
    ['Traceback (most recent call last):', null, 'error'],
    ['anything', 2, 'error'],
    ['anything', 6, 'info'],
    ['time="2026-10-11T00:45:22Z" level=error msg="collecting stats for container"', 6, 'error'],
    ['level=info msg="ok"', 3, 'error'],
    ['debug: noisy', 5, 'debug'],
]);

test('the logs page filters by service, level and text', function () {
    [$workspace, $machine] = logsMachine();
    shipLogs($machine, [
        logLine('GET /health 200'),
        logLine('ERROR payment failed for order 42'),
        logLine('WARN retrying payment'),
        ['service' => 'systemd:nginx.service', 'name' => 'nginx.service', 'ts' => now()->getTimestampMs(), 'stream' => 'journal', 'priority' => 3, 'line' => 'payment upstream down'],
    ]);

    $this->actingAs($workspace->owner)->get(logsUrl($workspace))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/Logs')
            ->has('lines', 4)
            ->where('lines.0.message', 'GET /health 200')
            ->where('retentionDays', 14)
            ->where('services', fn ($services) => collect($services)->pluck('label')->all() === ['Nginx', 'Umami']));

    $this->actingAs($workspace->owner)->get(logsUrl($workspace, '/logs?service=umami-umami-1&q=PAYMENT'))
        ->assertInertia(fn (Assert $page) => $page->has('lines', 2));

    $this->actingAs($workspace->owner)->get(logsUrl($workspace, '/logs?level=error'))
        ->assertInertia(fn (Assert $page) => $page->has('lines', 2));

    $this->actingAs($workspace->owner)->get(logsUrl($workspace, '/logs?level=warn&service=umami-umami-1'))
        ->assertInertia(fn (Assert $page) => $page->has('lines', 2));

    $this->actingAs($workspace->owner)->get(logsUrl($workspace, '/logs?q=%25'))
        ->assertInertia(fn (Assert $page) => $page->has('lines', 0));
});

test('the feed follows new lines, pages back, and shows a line in context', function () {
    [$workspace, $machine] = logsMachine();
    shipLogs($machine, array_map(fn ($i) => logLine("line {$i}"), range(1, 5)));
    $ids = LogEntry::query()->orderBy('id')->pluck('id');

    $this->actingAs($workspace->owner)->getJson(logsUrl($workspace, '/logs/feed?after='.$ids[2]))
        ->assertOk()
        ->assertJsonPath('lines.0.message', 'line 4')
        ->assertJsonCount(2, 'lines');

    $this->actingAs($workspace->owner)->getJson(logsUrl($workspace, '/logs/feed?before='.$ids[2]))
        ->assertJsonCount(2, 'lines')
        ->assertJsonPath('hasOlder', false);

    $this->actingAs($workspace->owner)->getJson(logsUrl($workspace, '/logs/feed?around='.$ids[2].'&q=nothing-matches'))
        ->assertJsonCount(5, 'lines');
});

test('logs stay inside their workspace', function () {
    [$workspace, $machine] = logsMachine();
    [$other] = logsMachine();
    shipLogs($machine, [logLine('secret-ish')]);
    $id = LogEntry::query()->value('id');

    $this->actingAs($other->owner)->get(logsUrl($other))
        ->assertInertia(fn (Assert $page) => $page->has('lines', 0));
    $this->actingAs($other->owner)->getJson(logsUrl($other, '/logs/feed?around='.$id))->assertNotFound();
    $this->actingAs($other->owner)->get(logsUrl($other, '/logs?machine='.$machine->id))->assertSessionHasErrors('machine');

    $stranger = User::factory()->create();
    $this->actingAs($stranger)->get(logsUrl($workspace))->assertForbidden();
});

test('old lines are pruned by the plan\'s retention', function () {
    [, $machine] = logsMachine(Plan::Essential);
    shipLogs($machine, [logLine('fresh')]);
    LogEntry::query()->insert([
        'machine_id' => $machine->id, 'service_key' => 'docker:aaa', 'service' => 'umami-umami-1',
        'logged_at' => now()->subDays(4)->getTimestampMs(), 'level' => 'info', 'stream' => 'stdout', 'message' => 'stale',
    ]);

    $this->artisan('logs:prune')->assertSuccessful();

    expect(LogEntry::query()->pluck('message')->all())->toBe(['fresh']);
});

test('with several machines the newest lines come back in order, across machines', function () {
    [$workspace, $web] = logsMachine();
    $db = Machine::factory()->for($workspace)->create(['name' => 'DB', 'uid' => (string) Str::uuid(), 'last_seen_at' => now()]);
    foreach (range(1, 6) as $i) {
        shipLogs($i % 2 ? $web : $db, [logLine("line {$i}")]);
    }
    $ids = LogEntry::query()->orderBy('id')->pluck('id');

    $this->actingAs($workspace->owner)->get(logsUrl($workspace))
        ->assertInertia(fn ($page) => $page
            ->where('lines.0.message', 'line 1')
            ->where('lines.5.message', 'line 6'));

    $this->actingAs($workspace->owner)->getJson(logsUrl($workspace, '/logs/feed?before='.$ids[4]))
        ->assertJsonPath('lines.0.message', 'line 1')
        ->assertJsonPath('lines.3.message', 'line 4')
        ->assertJsonCount(4, 'lines');
});

test('the service filter offers every service a machine has logged under', function () {
    [$workspace, $machine] = logsMachine();
    shipLogs($machine, [
        logLine('a', ['service' => 'docker:old', 'name' => 'old-worker-1']),
        logLine('b'),
        logLine('c', ['service' => 'systemd:cron.service', 'name' => 'cron.service']),
        logLine('d'),
    ]);

    $this->actingAs($workspace->owner)->get(logsUrl($workspace))
        ->assertInertia(fn ($page) => $page->where('services', fn ($services) => collect($services)->pluck('name')->contains('old-worker-1')
            && collect($services)->pluck('name')->contains('cron.service')));
});

test('the chart counts lines per minute as they arrive, by level', function () {
    $this->travelTo(now()->startOfMinute()->addSeconds(30));
    [$workspace, $machine] = logsMachine();

    shipLogs($machine, [logLine('GET / 200'), logLine('GET /a 200'), logLine('[ERROR] boom')]);
    shipLogs($machine, [logLine('GET /b 200'), logLine('[WARN] slow')]);

    expect(DB::table('log_counts')->where('machine_id', $machine->id)->pluck('n', 'level')->all())
        ->toEqual(['info' => 3, 'error' => 1, 'warn' => 1]);

    // The chart loads after the page, so the lines show while it counts.
    $this->actingAs($workspace->owner)->get(logsUrl($workspace, '/logs?range=1h'))->assertInertia(fn (Assert $page) => $page
        ->missing('overview')
        ->loadDeferredProps('overview', fn (Assert $reload) => $reload
            ->where('overview.step', 60)
            ->has('overview.at', 60)
            ->where('overview.levels.info.59', 3)
            ->where('overview.levels.warn.59', 1)
            ->where('overview.levels.error.59', 1)
            ->where('overview.levels.debug.59', 0)
            ->where('overview.before', ['lines' => 0, 'warn' => 0, 'error' => 0])));
});

test('the page starts on the last day, or on everything kept when nothing was logged in it', function () {
    [$workspace, $machine] = logsMachine();
    shipLogs($machine, [logLine('two days ago')]);
    LogEntry::query()->decrement('logged_at', 2 * 86_400_000);
    DB::table('log_counts')->decrement('minute', 2 * 86_400_000);
    $everything = fn (Assert $page) => $page->where('filters.range', null)->where('filters.from', null);

    // The chart starts where the lines do, not at the oldest day that could be kept.
    $this->actingAs($workspace->owner)->get(logsUrl($workspace))->assertInertia(fn (Assert $page) => $everything($page)
        ->has('lines', 1)
        ->loadDeferredProps('overview', fn (Assert $reload) => $reload
            ->where('overview.at', fn ($at) => abs($at[0] - now()->subDays(2)->getTimestamp()) < 7200)
            ->where('overview.before', null)));

    shipLogs($machine, [logLine('just now', ['service' => 'systemd:nginx.service', 'name' => 'nginx.service'])]);
    $this->actingAs($workspace->owner)->get(logsUrl($workspace))
        ->assertInertia(fn (Assert $page) => $page->where('filters.range', '24h')->has('lines', 1));

    // A link to a service that's been quiet, to everything, and to a search, all show what there is.
    $this->actingAs($workspace->owner)->get(logsUrl($workspace, '/logs?service=umami-umami-1'))
        ->assertInertia(fn (Assert $page) => $everything($page)->has('lines', 1));
    $this->actingAs($workspace->owner)->get(logsUrl($workspace, '/logs?range=all'))
        ->assertInertia(fn (Assert $page) => $everything($page)->has('lines', 2));
    $this->actingAs($workspace->owner)->get(logsUrl($workspace, '/logs?q=ago'))
        ->assertInertia(fn (Assert $page) => $everything($page)->has('lines', 1));
});

test('a stretch of the chart shows the lines and the counts between those two times', function () {
    [$workspace, $machine] = logsMachine();
    $hour = now()->subHours(5)->startOfHour();
    shipLogs($machine, [
        logLine('before it', ['ts' => $hour->copy()->subMinute()->getTimestampMs()]),
        logLine('in it', ['ts' => $hour->copy()->addMinutes(5)->getTimestampMs()]),
        logLine('[ERROR] in it too', ['ts' => $hour->copy()->addMinutes(20)->getTimestampMs()]),
        logLine('after it', ['ts' => $hour->copy()->addMinutes(30)->getTimestampMs()]),
    ]);
    $query = http_build_query(['from' => $hour->getTimestamp(), 'to' => $hour->copy()->addMinutes(30)->getTimestamp()]);

    $this->actingAs($workspace->owner)->get(logsUrl($workspace, '/logs?'.$query))->assertInertia(fn (Assert $page) => $page
        ->where('filters.from', $hour->getTimestamp())
        ->where('filters.range', null)
        ->has('lines', 2)
        ->where('lines.0.message', 'in it')
        ->loadDeferredProps('overview', fn (Assert $reload) => $reload
            ->where('overview.at.0', $hour->getTimestamp())
            ->where('overview.to', $hour->copy()->addMinutes(30)->getTimestamp())
            ->where('overview.levels', fn ($levels) => collect($levels)->map(fn ($points) => collect($points)->sum())->all() === ['error' => 1, 'warn' => 0, 'info' => 1, 'debug' => 0])));

    $this->actingAs($workspace->owner)->getJson(logsUrl($workspace, '/logs/feed?after=0&'.$query))->assertJsonCount(2, 'lines');
    $this->actingAs($workspace->owner)->getJson(logsUrl($workspace, '/logs/feed?before=99999&q=too&'.$query))->assertJsonCount(1, 'lines');
    $this->actingAs($workspace->owner)->get(logsUrl($workspace, '/logs?from=20&to=10'))->assertSessionHasErrors('to');
    $this->actingAs($workspace->owner)->get(logsUrl($workspace, '/logs?from=20'))->assertSessionHasErrors('to');
});

test('the page counts what each service and machine logged, and keeps the others in the list when one is picked', function () {
    [$workspace, $web] = logsMachine();
    $db = Machine::factory()->for($workspace)->create(['name' => 'DB', 'uid' => (string) Str::uuid(), 'last_seen_at' => now()]);
    $nginx = ['service' => 'systemd:nginx.service', 'name' => 'nginx.service'];
    shipLogs($web, [logLine('a'), logLine('b'), logLine('[ERROR] c'), logLine('d', $nginx)]);
    shipLogs($db, [logLine('[WARN] e', $nginx), logLine('f', $nginx)]);
    $sources = fn (string $query): array => tap(new ArrayObject, fn (ArrayObject $found) => $this->actingAs($workspace->owner)->get(logsUrl($workspace, '/logs?range=1h&'.$query))
        ->assertInertia(fn (Assert $page) => $page->loadDeferredProps('overview', fn (Assert $reload) => $reload->where('overview', function ($overview) use ($found) {
            $found['services'] = collect($overview['services'])->mapWithKeys(fn ($one) => [$one['name'] => [$one['lines'], $one['warn'], $one['error']]])->all();
            $found['machines'] = collect($overview['machines'])->pluck('lines', 'id')->all();
            $found['lines'] = collect($overview['levels'])->flatten()->sum();

            return true;
        }))))->getArrayCopy();

    expect($sources(''))->toBe(['services' => ['nginx.service' => [3, 1, 0], 'umami-umami-1' => [3, 0, 1]], 'machines' => [$web->id => 4, $db->id => 2], 'lines' => 6])
        ->and($sources('service=nginx.service'))->toBe(['services' => ['nginx.service' => [3, 1, 0], 'umami-umami-1' => [3, 0, 1]], 'machines' => [$db->id => 2, $web->id => 1], 'lines' => 3])
        ->and($sources('machine='.$db->id))->toBe(['services' => ['nginx.service' => [2, 1, 0]], 'machines' => [$web->id => 4, $db->id => 2], 'lines' => 2]);
});

test('lines that say the same thing about something else are one group', function () {
    [$workspace, $machine] = logsMachine();
    shipLogs($machine, [
        logLine('GET / 200'),
        logLine('[ERROR] SQLSTATE[40001]: Deadlock found on order 3305'),
        logLine('[ERROR] SQLSTATE[40001]: Deadlock found on order 77'),
        logLine('[ERROR] SQLSTATE[23000]: Duplicate entry on order 77'),
        logLine('{"level":"info","msg":"sent 12 mails in 40ms"}'),
        logLine('{"level":"info","msg":"sent 3 mails in 9ms"}'),
        logLine('{"level":"info","msg":"sent 900 mails in 2ms"}'),
    ]);
    $this->actingAs($workspace->owner)->get(logsUrl($workspace))->assertInertia(fn (Assert $page) => $page->where('view', 'lines')->where('groups', null));

    $this->actingAs($workspace->owner)->get(logsUrl($workspace, '/logs?view=groups'))->assertInertia(fn (Assert $page) => $page
        ->missing('groups')
        ->loadDeferredProps('groups', fn (Assert $reload) => $reload
            ->where('groups.read', 7)
            ->where('groups.more', false)
            ->where('groups.groups', fn ($groups) => collect($groups)->pluck('count')->all() === [3, 2, 1, 1])
            ->where('groups.groups.0.parts', ['sent ', null, ' mails in ', null, 'ms'])
            ->where('groups.groups.0.find', 'mails in')
            ->where('groups.groups.1.parts', ['[ERROR] SQLSTATE[40001]: Deadlock found on order ', null])
            ->where('groups.groups.1.level', 'error')
            ->where('groups.groups.1.service', 'umami-umami-1')
            ->where('groups.groups.1.points', fn ($points) => collect($points)->sum() === 2)));

    $this->actingAs($workspace->owner)->get(logsUrl($workspace, '/logs?view=groups&level=error&q=deadlock'))->assertInertia(fn (Assert $page) => $page
        ->loadDeferredProps('groups', fn (Assert $reload) => $reload->has('groups.groups', 1)));
});

test('what changes from one line to the next is left out of a group, and what tells them apart is kept', function (string $line, string $group) {
    expect(implode('', array_map(fn (?string $part) => $part ?? '*', LogGroups::parts($line))))->toBe($group);
})->with([
    ['203.0.113.9 - - [30/Dec/2026:23:10:44 +0000] "GET /cart HTTP/1.1" 502 8123', '* - - [*] "GET /cart HTTP/1.1" 502 *'],
    ['2026-12-30T23:10:44.120Z job 9f1b2c3d-1111-2222-3333-444455556666 took 1.2s', '* job * took *s'],
    ['cache at 80% on 10.0.0.4:6379', 'cache at *% on *'],
    ['GET /orders/8812 200 in 14ms', 'GET /orders/* 200 in *ms'],
    ['POST /pay 502 31.4 ms - 120', 'POST /pay 502 * ms - *'],
    ['wrote 214 buffers', 'wrote * buffers'],
    ['status=404 path=/orders/8812', 'status=404 path=/orders/*'],
    ['commit 4bf92f3577b34da6 paid order-3305', 'commit * paid order-*'],
    ['ES256 and utf8 on php8.4', 'ES256 and utf8 on php8.4'],
    ['42', '*'],
]);

test('a line says which trace it was written in, when we have it', function () {
    [$workspace, $machine] = logsMachine();
    [$other] = logsMachine();
    $trace = fn (Workspace $workspace, string $id) => OtelTrace::query()->create(['workspace_id' => $workspace->id, 'machine_id' => $workspace->machines()->value('id'), 'trace_id' => $id, 'service' => 'shop', 'name' => 'POST /pay', 'started_at' => now()->getTimestampMs(), 'duration_us' => 9000, 'error' => false, 'entry' => true, 'span_count' => 1, 'spans' => []]);
    $trace($workspace, str_repeat('a1', 16));
    $trace($other, str_repeat('b2', 16));
    shipLogs($machine, [
        logLine('paid trace_id='.str_repeat('a1', 16)),
        logLine('paid trace_id='.str_repeat('b2', 16)),
        logLine('no trace here'),
    ]);

    $this->actingAs($workspace->owner)->get(logsUrl($workspace))
        ->assertInertia(fn (Assert $page) => $page->where('lines', fn ($lines) => collect($lines)->pluck('trace')->all() === [str_repeat('a1', 16), null, null]));
    $this->actingAs($workspace->owner)->getJson(logsUrl($workspace, '/logs/feed?after=0'))->assertJsonPath('lines.0.trace', str_repeat('a1', 16));
});

test('the charts on the page are queries that work, about what’s picked', function () {
    [$workspace, $machine] = logsMachine();
    shipLogs($machine, [logLine('a')]);

    $this->actingAs($workspace->owner)->get(logsUrl($workspace))->assertInertia(fn (Assert $page) => $page->where('charts', []));
    foreach (['' => 'app', '&service=umami-umami-1' => 'machine', '&service=umami-umami-1&machine='.$machine->id => 'app'] as $filters => $by) {
        $this->actingAs($workspace->owner)->get(logsUrl($workspace, '/logs?view=charts'.$filters))->assertInertia(fn (Assert $page) => $page
            ->has('charts', 6)
            ->where('charts.0.query.by', [$by])
            ->where('charts', fn ($charts) => collect($charts)->every(fn ($tile) => ($tile['error'] ?? null) === null))
            ->where('sources.0.key', 'logs')
            ->has('sources', 1));
    }
});

test('with many machines, the newest lines of all of them come from one query, asking only the ones that logged', function () {
    [$workspace, $machine] = logsMachine(Plan::Business);
    $others = Machine::factory()->count(22)->for($workspace)->create();
    foreach ([[$machine, 'first'], [$others[3], 'second'], [$machine, 'third'], [$others[9], 'fourth']] as [$one, $message]) {
        $rows = [[
            'machine_id' => $one->id, 'service_key' => 'docker:aaa', 'service' => "shop-{$one->id}-1",
            'logged_at' => now()->getTimestampMs(), 'level' => 'info', 'stream' => 'stdout', 'message' => $message,
        ]];
        LogEntry::query()->insert($rows);
        LogCounts::add($rows);
    }

    DB::connection()->enableQueryLog();
    $this->actingAs($workspace->owner)->get(logsUrl($workspace))->assertInertia(fn (Assert $page) => $page
        ->where('lines', fn ($lines) => collect($lines)->pluck('message')->all() === ['first', 'second', 'third', 'fourth'])
        ->where('services', fn ($services) => collect($services)->pluck('machineId')->unique()->sort()->values()->all() === [$machine->id, $others[3]->id, $others[9]->id]));

    $asked = collect(DB::connection()->getQueryLog())->map(fn (array $query) => str_replace(['"', '`'], '', $query['query']))->filter(fn (string $query) => str_contains($query, 'from log_entries') && str_contains($query, 'union all'));
    expect($asked)->toHaveCount(1)
        ->and(substr_count($asked->first(), 'from log_entries'))->toBe(3);
});

test('counting the lines stored before the chart replaces counts rather than adding to them', function () {
    [, $machine] = logsMachine();
    $at = now()->subHours(3)->startOfMinute()->getTimestampMs();
    foreach (['one', 'two', '[ERROR] three'] as $message) {
        LogEntry::query()->insert([
            'machine_id' => $machine->id, 'service_key' => 'docker:aaa', 'service' => 'umami-umami-1',
            'logged_at' => $at + 1000, 'level' => LogLevel::detect($message, null), 'stream' => 'stdout', 'message' => $message,
        ]);
    }

    $this->artisan('logs:backfill-counts')->assertSuccessful();
    $this->artisan('logs:backfill-counts')->assertSuccessful();

    expect(DB::table('log_counts')->where('minute', $at)->pluck('n', 'level')->all())->toEqual(['info' => 2, 'error' => 1]);
});

test('pruning old lines prunes their counts too', function () {
    [, $machine] = logsMachine(Plan::Essential);
    shipLogs($machine, [logLine('fresh')]);
    DB::table('log_counts')->insert(['machine_id' => $machine->id, 'minute' => now()->subDays(4)->startOfMinute()->getTimestampMs(), 'service' => 'umami-umami-1', 'level' => 'info', 'n' => 9]);

    $this->artisan('logs:prune')->assertSuccessful();

    expect(DB::table('log_counts')->sum('n'))->toEqual(1);
});

test('lines past the plan\'s daily allowance are dropped and shown on the logs page', function () {
    [$workspace, $machine] = logsMachine(Plan::Essential);
    Cache::put('log-quota:'.$workspace->id.':'.now('UTC')->format('Ymd').':kept', Plan::Essential->logLinesPerDay() - 2, now()->addDay());

    shipLogs($machine, [logLine('one'), logLine('two'), logLine('three'), logLine('four')]);

    expect(LogEntry::query()->pluck('message')->all())->toBe(['one', 'two'])
        ->and(LogQuota::today($workspace))->toMatchArray(['kept' => Plan::Essential->logLinesPerDay(), 'dropped' => 2]);

    $this->actingAs($workspace->owner)->get(logsUrl($workspace))
        ->assertInertia(fn (Assert $page) => $page
            ->where('quota.dropped', 2)
            ->where('quota.limit', Plan::Essential->logLinesPerDay())
            ->whereNot('quota.fullAt', null));

    $this->travel(1)->days();
    shipLogs($machine, [logLine('five')]);
    expect(LogEntry::query()->where('message', 'five')->exists())->toBeTrue()
        ->and(LogQuota::today($workspace)['dropped'])->toBe(0);
});

test('a service whose logs are muted has its lines dropped, and they don\'t count', function () {
    [$workspace, $machine] = logsMachine();
    $url = $workspace->url().'/machines/'.$machine->id.'/services/docker:aaa/logs';

    $this->actingAs($workspace->owner)->put($url, ['muted' => true])->assertRedirect();
    expect($machine->fresh()->log_muted_services)->toBe(['container:umami-umami-1'])
        ->and(Activity::query()->latest('id')->first()->action)->toBe('service.logs_mute');

    shipLogs($machine->fresh(), [logLine('muted'), logLine('kept', ['service' => 'systemd:nginx.service', 'name' => 'nginx.service'])]);
    expect(LogEntry::query()->pluck('message')->all())->toBe(['kept'])
        ->and(LogQuota::today($workspace)['kept'])->toBe(1);

    $this->actingAs($workspace->owner)->put($url, ['muted' => false])->assertRedirect();
    shipLogs($machine->fresh(), [logLine('back')]);
    expect(LogEntry::query()->where('message', 'back')->exists())->toBeTrue()
        ->and($machine->fresh()->log_muted_services)->toBeNull();
});

test('only people who manage machines can mute a service\'s logs', function () {
    [$workspace, $machine] = logsMachine();
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);

    $this->actingAs($viewer)->put($workspace->url().'/machines/'.$machine->id.'/services/docker:aaa/logs', ['muted' => true])
        ->assertForbidden();
    expect($machine->fresh()->log_muted_services)->toBeNull();
});

test('admin stats list the workspaces sending the most log lines', function () {
    [$workspace, $machine] = logsMachine();
    shipLogs($machine, [logLine('a'), logLine('b'), logLine('c', ['service' => 'systemd:nginx.service', 'name' => 'nginx.service'])]);

    expect(LogVolume::summary()['rows'])->toBe([[
        'id' => $workspace->id, 'name' => $workspace->name, 'plan' => 'pro', 'lines' => 3,
        'top' => 'umami-umami-1', 'topLines' => 2, 'limit' => Plan::Pro->logLinesPerDay(), 'kept' => 3, 'dropped' => 0,
    ]]);
});

test('admin stats rank workspaces by their lines, name each one’s busiest service, and use no word MySQL reserves', function () {
    [$quiet, $quietMachine] = logsMachine();
    [$busy, $busyMachine] = logsMachine();
    shipLogs($quietMachine, [logLine('a')]);
    shipLogs($busyMachine, [
        logLine('a', ['service' => 'systemd:nginx.service', 'name' => 'nginx.service']),
        logLine('b', ['service' => 'systemd:nginx.service', 'name' => 'nginx.service']),
        logLine('c', ['service' => 'systemd:nginx.service', 'name' => 'nginx.service']),
        logLine('d'),
    ]);

    DB::connection()->enableQueryLog();
    $rows = LogVolume::summary()['rows'];
    $sql = collect(DB::connection()->getQueryLog())->pluck('query')->implode("\n");

    expect(collect($rows)->map(fn (array $row) => [$row['id'], $row['lines'], $row['top'], $row['topLines']])->all())
        ->toBe([[$busy->id, 4, 'nginx.service', 3], [$quiet->id, 1, 'umami-umami-1', 1]])
        ->and($sql)->toContain('log_counts')
        ->and(preg_match('/\bas\s+[`"]?lines\b/i', $sql))->toBe(0);
});

test('logs:relevel moves journald lines stored as info to the level they show', function () {
    [, $machine] = logsMachine();
    $at = now()->startOfMinute()->getTimestampMs();
    $line = fn (string $message) => ['machine_id' => $machine->id, 'service_key' => 'systemd:docker.service', 'service' => 'docker.service', 'logged_at' => $at, 'level' => 'info', 'stream' => 'journal', 'message' => $message];
    LogEntry::query()->insert([$line('time="x" level=error msg="no metrics"'), $line('started fine')]);
    DB::table('log_counts')->insert(['machine_id' => $machine->id, 'minute' => $at, 'service' => 'docker.service', 'level' => 'info', 'n' => 2]);

    $this->artisan('logs:relevel')->assertSuccessful();

    expect(LogEntry::query()->orderBy('id')->pluck('level')->all())->toBe(['error', 'info'])
        ->and(DB::table('log_counts')->where('minute', $at)->pluck('n', 'level')->all())->toEqual(['info' => 1, 'error' => 1]);
});
