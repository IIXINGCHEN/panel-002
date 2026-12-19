<?php

use App\Enums\Plan;
use App\Models\LogEntry;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Logs\LogStore;
use App\Support\Logs\LogTextSearch;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** @param  list<int>  $ids */
function searchSlices(array $ids, array &$visited): Closure
{
    return function (int $lower, int $upper, int $need) use ($ids, &$visited): Collection {
        $visited[] = [$lower, $upper];

        return collect($ids)->filter(fn (int $id) => $id >= $lower && $id < $upper)->sortDesc()->take($need)
            ->map(fn (int $id) => (new LogEntry)->forceFill(['id' => $id]))->values();
    };
}

function boundLine(Machine $machine, int $id, string $message, int $minutesAgo = 1): void
{
    LogEntry::query()->insert([
        'id' => $id, 'machine_id' => $machine->id, 'service_key' => 'docker:aaa', 'service' => 'umami-umami-1',
        'logged_at' => now()->subMinutes($minutesAgo)->getTimestampMs(), 'level' => 'info', 'stream' => 'stdout', 'message' => $message,
    ]);
}

test('a text search reads the newest lines first, in growing slices, and stops once it has enough', function () {
    $visited = [];
    [$lines, $searchedTo] = LogTextSearch::newest(LogStore::ours(), searchSlices([999_990, 900_000, 10], $visited), 2, before: 1_000_000);

    expect($lines->pluck('id')->all())->toBe([999_990, 900_000])
        ->and($searchedTo)->toBeNull()
        ->and($visited)->toBe([[950_000, 1_000_000], [850_000, 950_000]]);
});

test('a search that runs out of time says where it stopped, and going on from there finds the rest', function () {
    config()->set('serveros.log_search_budget_ms', 0);
    $visited = [];
    [$lines, $searchedTo] = LogTextSearch::newest(LogStore::ours(), searchSlices([10], $visited), 5, before: 1_000_000);

    expect($lines)->toBeEmpty()->and($searchedTo)->toBe(950_000);

    config()->set('serveros.log_search_budget_ms', 60_000);
    [$lines, $searchedTo] = LogTextSearch::newest(LogStore::ours(), searchSlices([10], $visited), 5, before: $searchedTo);

    expect($lines->pluck('id')->all())->toBe([10])->and($searchedTo)->toBeNull();
});

test('the logs page searches the newest lines first and loads older matches from where it stopped', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = Machine::factory()->for($workspace)->create(['uid' => (string) Str::uuid(), 'last_seen_at' => now()]);
    boundLine($machine, 5, 'payment failed for order 7');
    boundLine($machine, 200_000, 'GET / 200');

    config()->set('serveros.log_search_budget_ms', 0);
    $page = $this->actingAs($workspace->owner)->get($workspace->url().'/logs?q=payment')->assertOk()->viewData('page')['props'];

    expect($page['lines'])->toBe([])
        ->and($page['hasOlder'])->toBeTrue()
        ->and($page['searchedTo'])->toBe(150_001);

    config()->set('serveros.log_search_budget_ms', 60_000);
    $this->actingAs($workspace->owner)->getJson($workspace->url().'/logs/feed?q=payment&before='.$page['searchedTo'])
        ->assertOk()
        ->assertJsonPath('lines.0.message', 'payment failed for order 7')
        ->assertJsonPath('hasOlder', false)
        ->assertJsonPath('searchedTo', null);
});

test('a range only reads lines from that range onwards', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = Machine::factory()->for($workspace)->create(['uid' => (string) Str::uuid(), 'last_seen_at' => now()]);
    boundLine($machine, 5, 'payment failed long ago', 3 * 1440);
    boundLine($machine, 200_000, 'payment failed just now');

    $page = $this->actingAs($workspace->owner)->get($workspace->url().'/logs?q=payment&range=1h')->assertOk()->viewData('page')['props'];

    expect(collect($page['lines'])->pluck('message')->all())->toBe(['payment failed just now'])
        ->and($page['searchedTo'])->toBeNull();
});
