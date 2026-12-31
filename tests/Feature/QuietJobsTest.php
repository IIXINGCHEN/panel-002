<?php

use App\Models\DaemonJob;
use App\Models\Machine;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as GatewayRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->freezeTime();
    config(['daemon.commands_enabled' => true, 'daemon.gateway_internal_url' => 'http://127.0.0.1:8090', 'daemon.gateway_secret' => 'test-gateway-secret']);
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    $this->machine = Machine::factory()->create();
    $this->machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now()])->save();
});

/** @param  array<string, mixed>  $more */
function quietJob(Machine $machine, int $minutes, array $more = []): DaemonJob
{
    $job = DaemonJob::query()->create([
        'id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'kind' => 'release', 'state' => 'running', 'log' => ['$ npm run build'],
        'acknowledged_at' => now(), 'command' => ['job' => ['type' => 'release', 'commit' => str_repeat('a', 40)]], ...$more,
    ]);
    DaemonJob::query()->whereKey($job->id)->toBase()->update(['updated_at' => now()->subMinutes($minutes)->format('Y-m-d H:i:s.u')]);

    return $job;
}

/** @param  array<string, mixed>  $payload */
function quietJobSays(DaemonJob $job, array $payload): TestResponse
{
    return test()->withHeaders(['X-Gateway-Secret' => 'test-gateway-secret'])->postJson('/api/gateway/machines/'.$job->machine->uid.'/ingest', [
        'envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => ['job_id' => $job->id, 'log' => [], ...$payload]]],
    ])->assertOk();
}

/** @return list<string> the jobs asked about */
function quietJobsAsked(): array
{
    return collect(Http::recorded())->map(fn (array $pair) => $pair[0])->filter(fn (GatewayRequest $request) => str_ends_with($request->url(), '/commands'))->map(fn (GatewayRequest $request) => $request['id'])->sort()->values()->all();
}

test('a machine is asked how a job went once it’s been quiet about it, and never told to do it again', function () {
    $quiet = quietJob($this->machine, 4);
    $unheard = quietJob($this->machine, 4, ['state' => 'queued', 'acknowledged_at' => null]);
    quietJob($this->machine, 1);
    quietJob($this->machine, 4, ['state' => 'succeeded']);
    quietJob($this->machine, 4, ['state' => 'queued', 'held' => true]);
    quietJob($this->machine, 2000, ['created_at' => now()->subDays(2)]);
    $away = Machine::factory()->create();
    $away->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now()->subHour()])->save();
    quietJob($away, 4);

    $this->artisan('jobs:ask')->expectsOutput('Asked about 2 jobs.')->assertSuccessful();

    expect(quietJobsAsked())->toBe(collect([$quiet->id, $unheard->id])->sort()->values()->all());
    Http::assertSent(fn (GatewayRequest $request) => $request['id'] === $quiet->id && $request['command']['job'] === ['type' => 'service_logs', 'service' => 'serveros:how-did-it-go', 'lines' => 1]);
    Http::assertNotSent(fn (GatewayRequest $request) => str_ends_with($request->url(), '/control'));

    // Not again a minute later, in case the answer is on its way. After that, yes.
    $this->travel(1)->minutes();
    $this->machine->forceFill(['last_seen_at' => now()])->save();
    $this->artisan('jobs:ask')->expectsOutput('Asked about 0 jobs.');
    $this->travel(3)->minutes();
    $this->machine->forceFill(['last_seen_at' => now()])->save();
    $this->artisan('jobs:ask')->expectsOutput('Asked about 3 jobs.');
});

test('a machine that says it’s still on it isn’t quiet any more', function () {
    $job = quietJob($this->machine, 12);
    expect($job->fresh()->isStale())->toBeTrue();
    $this->artisan('jobs:ask');
    quietJobSays($job, ['state' => 'running']);

    expect($job->fresh())->state->toBe('running')->isStale()->toBeFalse();
});

test('a job the machine has no record of ends, and says whether it was ever there', function (bool $heard, string $said) {
    $job = quietJob($this->machine, 4, $heard ? [] : ['state' => 'queued', 'acknowledged_at' => null]);
    $this->artisan('jobs:ask');
    // It takes what it was asked with as a new job, and that can't work.
    quietJobSays($job, ['state' => 'accepted']);
    quietJobSays($job, ['state' => 'failed', 'error' => ['phase' => 'service', 'message' => 'No service called serveros:how-did-it-go.']]);

    expect($job->fresh())->state->toBe('failed')->error->message->toBe($said)->finished_at->not->toBeNull();
})->with([
    'it had started' => [true, 'The machine has no record of this job any more, so it isn’t known how it went.'],
    'it never got it' => [false, 'The machine never got this job, so nothing was changed. Try it again.'],
]);

test('a job that was only just taken isn’t mistaken for one the machine forgot', function () {
    $job = quietJob($this->machine, 0, ['state' => 'queued', 'acknowledged_at' => null]);
    quietJobSays($job, ['state' => 'accepted']);
    // The gateway sends a report again when the panel was slow to answer.
    quietJobSays($job, ['state' => 'accepted']);

    expect($job->fresh())->state->toBe('queued')->error->toBeNull();
});

test('nothing breaks when the gateway is away, and it asks only once', function () {
    Http::swap(new Factory);
    $tries = 0;
    Http::fake(function () use (&$tries) {
        $tries++;
        throw new ConnectionException('refused');
    });
    quietJob($this->machine, 4);
    quietJob($this->machine, 5);

    $this->artisan('jobs:ask')->expectsOutput('Asked about 0 jobs.')->assertSuccessful();
    expect($tries)->toBe(1);
});
