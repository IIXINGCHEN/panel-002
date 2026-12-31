<?php

use App\Models\DaemonJob;
use App\Models\LogEntry;
use App\Models\Machine;
use App\Models\MachineSample;
use App\Models\OtelRequest;
use App\Models\OtelTrace;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Explore\Stretch;
use App\Support\Explore\Why;
use App\Support\Explore\WhyText;
use App\Support\Explore\Window;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->travelTo(now()->startOfHour()->addMinutes(30));
    $this->workspace = Workspace::factory()->create();
    $this->web = Machine::factory()->for($this->workspace)->create(['name' => 'web-1']);
    $this->db = Machine::factory()->for($this->workspace)->create(['name' => 'db-1']);
});

/**
 * Requests every five minutes over a stretch of time.
 *
 * @param  int  $from  minutes ago
 * @param  int  $to  minutes ago
 */
function whyRequests(Machine $machine, string $app, string $route, int $from, int $to, int $count, int $status = 200, int $bucket = 4): void
{
    $rows = [];
    for ($ago = $from; $ago > $to; $ago -= 5) {
        $at = now()->getTimestamp() - $ago * 60;
        $rows[] = [
            'workspace_id' => $machine->workspace_id, 'machine_id' => $machine->id, 'service' => $app, 'route' => $route, 'status' => $status, 'at' => $at - $at % OtelRequest::SECONDS,
            'requests' => $count, 'errors' => $status >= 500 ? $count : 0, 'total_ms' => $count * 40, 'b'.$bucket => $count,
        ];
    }
    foreach (array_chunk($rows, 200) as $some) {
        DB::table('otel_requests')->insert($some);
    }
}

/** An ordinary two days, and an hour in which paying fails after a deploy. */
function whyIncident(Machine $machine): void
{
    whyRequests($machine, 'shop', 'GET /', 2 * 1440, 0, 20);
    whyRequests($machine, 'checkout', 'POST /pay', 2 * 1440, 0, 20);
    whyRequests($machine, 'checkout', 'GET /cart', 2 * 1440, 0, 20);
    whyRequests($machine, 'checkout', 'POST /pay', 60, 0, 15, 504, 11);
    DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'kind' => 'deploy', 'service' => 'checkout', 'state' => 'succeeded',
        'command' => ['job' => ['commit' => 'c81f2ab9d0']], 'created_at' => now()->subMinutes(70), 'finished_at' => now()->subMinutes(68)]);
}

/** @return array<string, mixed> */
function whyAsk(Workspace $workspace, string $text, array $more = []): array
{
    return Why::answer($workspace, ['text' => $text, 'range' => '6h', ...$more]);
}

test('a figure that moved comes with when, how much, who’s behind it and the deploy just before', function () {
    whyIncident($this->web);
    foreach (range(1, 12) as $i) {
        LogEntry::query()->create(['machine_id' => $this->web->id, 'service' => 'serveros-checkout-c81f2ab9d0e1', 'service_key' => 'docker:c', 'level' => 'error', 'stream' => 'stderr', 'logged_at' => now()->subMinutes(4 * $i)->getTimestampMs(), 'message' => "PaymentTimedOut: no answer after {$i}000 ms"]);
    }
    $trace = str_repeat('ab', 16);
    OtelTrace::query()->create(['workspace_id' => $this->workspace->id, 'machine_id' => $this->web->id, 'trace_id' => $trace, 'service' => 'checkout', 'name' => 'POST /pay', 'started_at' => now()->subMinutes(20)->getTimestampMs(), 'duration_us' => 9_000_000, 'error' => true, 'failure' => 'PaymentTimedOut', 'entry' => true, 'span_count' => 1, 'spans' => []]);

    $why = whyAsk($this->workspace, 'requests | show errors()');

    expect($why['verdict'])->toBe('moved')->and($why['up'])->toBeTrue()->and($why['against'])->toBe('day')->and($why['usual'])->toEqual(0.0)
        ->and($why['value'])->toBeGreaterThan(150.0)
        ->and(now()->subHour()->getTimestamp() - $why['stretch']['from'])->toBeLessThan(600)->and($why['stretch']['going'])->toBeTrue()
        ->and(array_column($why['causes'], 'name'))->toContain('checkout', 'POST /pay')
        ->and($why['narrowed'])->toContain('app == "checkout"')
        ->and($why['events'][0])->toMatchArray(['app' => 'checkout', 'same' => true, 'deploy' => true])
        ->and($why['messages'][0])->toMatchArray(['app' => 'checkout', 'count' => 12])->and($why['messages'][0]['text'])->toContain('PaymentTimedOut')
        ->and(array_column($why['traces'], 'id'))->toBe([$trace]);

    $said = implode(' ', WhyText::lines($why));
    expect($said)->toContain('went up to')->toContain('at the same time the day before')->toContain('checkout')->toContain('before it started')->toContain('PaymentTimedOut');
});

test('an ordinary day is said to be ordinary, and no readings aren’t made into anything', function () {
    whyRequests($this->web, 'shop', 'GET /', 2 * 1440, 0, 20);

    $why = whyAsk($this->workspace, 'requests | show count()');
    expect($why['verdict'])->toBe('steady')->and($why['causes'])->toBe([])->and($why['stretch'])->toBeNull()
        ->and(WhyText::lines($why)[0])->toContain('nothing out of the ordinary');

    $none = whyAsk($this->workspace, 'requests | where app == "nothing" | show p95(duration)');
    expect($none['verdict'])->toBe('empty')->and(WhyText::lines($none))->toBe(['There are no readings in this time.']);
});

test('a rise everything shares isn’t pinned on one of them', function () {
    foreach (['a', 'b', 'c', 'd', 'e'] as $app) {
        whyRequests($this->web, $app, 'GET /', 2 * 1440, 60, 10);
        whyRequests($this->web, $app, 'GET /', 60, 0, 30);
    }

    $why = whyAsk($this->workspace, 'requests | show count()');
    expect($why['verdict'])->toBe('moved')->and(array_column($why['causes'], 'field'))->not->toContain('app')->and($why['even'])->toContain('App');
});

test('a disk on its way to full says when it gets there', function () {
    foreach (range(0, 7 * 24 - 1) as $hour) {
        foreach ([[$this->web, 30.0], [$this->db, 60.0 + $hour * .15]] as [$machine, $disk]) {
            $at = now()->subDays(7)->getTimestamp() + $hour * 3600;
            MachineSample::query()->create(['machine_id' => $machine->id, 'ts' => $at - $at % 60, 'samples' => 1, 'cpu' => 5, 'cpu_max' => 5, 'mem_used' => 1, 'disk_percent' => $disk]);
        }
    }

    $why = whyAsk($this->workspace, 'machines | show max(disk)', ['range' => '7d']);
    expect($why['verdict'])->toBe('climbing')->and($why['focus'][0]['name'])->toBe('db-1')
        ->and($why['climb']['perDay'])->toBeGreaterThan(3.0)->toBeLessThan(4.2)
        ->and(($why['climb']['fullAt'] - now()->getTimestamp()) / 86400)->toBeGreaterThan(2)->toBeLessThan(6)
        ->and(implode(' ', WhyText::lines($why)))->toContain('db-1')->toContain('full in about');
});

test('a part someone picked is held against what’s around it', function () {
    whyRequests($this->web, 'shop', 'GET /', 1440, 0, 20);
    whyRequests($this->web, 'shop', 'GET /wp-login.php', 180, 150, 400, 404);
    $at = fn (int $ago) => now()->subMinutes($ago)->getTimestamp();

    $why = whyAsk($this->workspace, 'requests | show count()', ['stretch' => ['from' => $at(180), 'to' => $at(150)]]);
    expect($why['verdict'])->toBe('moved')->and(array_column($why['causes'], 'name'))->toContain('shop', 'GET /wp-login.php')->and($why['stretch']['going'])->toBeFalse();
});

test('the odd part of a line is found, and a wobble isn’t', function () {
    $flat = array_map(fn (int $i) => 100.0 + ($i % 3), range(0, 59));
    expect(Stretch::find($flat, null, false))->toBeNull();

    $jump = $flat;
    foreach (range(40, 50) as $i) {
        $jump[$i] = 240.0;
    }
    expect(Stretch::find($jump, $flat, false))->toMatchArray(['from' => 40, 'to' => 50]);
    expect(Stretch::matters(110.0, 100.0, 'ms', 'p95(duration)'))->toBeFalse()->and(Stretch::matters(400.0, 100.0, 'ms', 'p95(duration)'))->toBeTrue();
});

test('a window shorter than one step still has a point', function () {
    expect(count(Window::between(now()->getTimestamp() - 60, now()->getTimestamp(), 300)->points()))->toBe(1);
    whyRequests($this->web, 'shop', 'GET /', 60, 0, 20);

    $this->actingAs($this->workspace->owner)->postJson($this->workspace->url('/monitors/explore'), ['text' => 'requests | show count()', 'from' => now()->subMinutes(4)->getTimestamp(), 'to' => now()->subMinutes(2)->getTimestamp()])->assertOk();
});

test('the page can ask why, anyone in the workspace can, and nobody else', function () {
    whyIncident($this->web);
    $url = $this->workspace->url('/monitors/explore/why');
    $viewer = User::factory()->create();
    $this->workspace->members()->attach($viewer, ['role' => 'viewer']);

    $this->actingAs($viewer)->postJson($url, ['text' => 'requests | show errors()', 'range' => '6h'])->assertOk()
        ->assertJsonPath('why.verdict', 'moved')->assertJsonPath('why.causes.0.name', 'checkout')->assertJsonPath('why.figure.key', 'errors()');
    $this->postJson($url, ['text' => 'requests | show nothing()'])->assertStatus(422)->assertJsonStructure(['message', 'at']);
    $this->postJson($url, ['text' => 'requests', 'stretch' => ['from' => 200, 'to' => 100]])->assertStatus(422);

    $other = Workspace::factory()->create();
    $this->postJson($other->url('/monitors/explore/why'), ['text' => 'requests'])->assertForbidden();
    $this->actingAs($other->owner)->postJson($other->url('/monitors/explore/why'), ['text' => 'requests | show errors()'])->assertOk()->assertJsonPath('why.verdict', 'empty');
});
