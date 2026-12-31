<?php

use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Explore\Window;
use App\Support\Logs\LogCounts;
use App\Support\Logs\LogOverview;
use App\Support\Logs\LogStore;
use App\Support\Logs\LogVolume;
use Illuminate\Support\Facades\DB;

/** @return list<array{machine_id: int, service: string, logged_at: int, level: string}> */
function hourLines(Machine $machine, int $hoursAgo, int $count, string $level = 'info', string $service = 'docker:web'): array
{
    $at = now()->subHours($hoursAgo)->getTimestampMs();

    return array_map(fn (int $i) => ['machine_id' => $machine->id, 'service' => $service, 'logged_at' => $at + $i, 'level' => $level], range(1, $count));
}

/** @return array<int, int> lines per bar, keyed by the bar's start */
function weekChart(Machine $machine): array
{
    $chart = (new LogOverview(LogStore::ours(), [$machine->id]))->chart(Window::last('7d'));

    return collect($chart['at'])->mapWithKeys(fn (int $at, int $i) => [$at => array_sum(array_column($chart['levels'], $i))])->filter()->all();
}

beforeEach(function () {
    $this->travelTo(now()->startOfHour()->addMinutes(20));
    $this->machine = Machine::factory()->for(Workspace::factory())->create();
});

test('the chart over days reads finished hours from their sums, and the minutes after them', function () {
    LogCounts::add([...hourLines($this->machine, 30, 4), ...hourLines($this->machine, 10, 3, 'error'), ...hourLines($this->machine, 0, 2)]);
    $fromMinutes = weekChart($this->machine);

    $this->artisan('logs:roll-up-counts')->assertSuccessful();

    expect(DB::table('log_count_hours')->sum('n'))->toEqual(7)
        ->and(weekChart($this->machine))->toBe($fromMinutes);

    // A minute changed behind the counts' back shows that the old hours come from their sums.
    $old = now()->subHours(30)->getTimestampMs();
    DB::table('log_counts')->where('minute', $old - ($old % LogCounts::MINUTE))->update(['n' => 100]);
    expect(weekChart($this->machine))->toBe($fromMinutes);
});

test('lines that come in hours late, or are deleted, are summed again at once', function () {
    LogCounts::add(hourLines($this->machine, 10, 3));
    $this->artisan('logs:roll-up-counts')->assertSuccessful();

    LogCounts::add(hourLines($this->machine, 10, 2, 'warn'));
    expect(DB::table('log_count_hours')->where('machine_id', $this->machine->id)->sum('n'))->toEqual(5);

    LogCounts::subtract(hourLines($this->machine, 10, 3));
    expect(DB::table('log_count_hours')->where('machine_id', $this->machine->id)->pluck('n', 'level')->all())->toEqual(['warn' => 2]);
});

test('each roll-up sums the last few hours again and only finished ones', function () {
    LogCounts::add(hourLines($this->machine, 2, 1));
    $this->artisan('logs:roll-up-counts')->assertSuccessful();

    // Arrived late, but recent enough that the next roll-up picks it up.
    DB::table('log_counts')->where('machine_id', $this->machine->id)->update(['n' => 4]);
    LogCounts::add(hourLines($this->machine, 0, 1));
    $this->artisan('logs:roll-up-counts')->assertSuccessful();

    expect(DB::table('log_count_hours')->where('machine_id', $this->machine->id)->sum('n'))->toEqual(4);
});

test('pruning old lines and clearing a machine’s logs drop their hourly sums', function () {
    LogCounts::add([...hourLines($this->machine, 50, 2), ...hourLines($this->machine, 5, 3, 'info', 'docker:db')]);
    $this->artisan('logs:roll-up-counts')->assertSuccessful();

    LogCounts::prune([$this->machine->id], now()->subDay()->getTimestampMs());
    expect(DB::table('log_count_hours')->where('machine_id', $this->machine->id)->pluck('service')->all())->toBe(['docker:db']);

    LogCounts::forgetHours($this->machine->id, ['docker:db']);
    expect(DB::table('log_count_hours')->where('machine_id', $this->machine->id)->count())->toBe(0);
});

test('a workspace’s own log database charts from its minutes', function () {
    expect(LogCounts::keepsHours())->toBeTrue()
        ->and(LogCounts::keepsHours('their-logs'))->toBeFalse();
});

test('the admin’s last-day log volume is the same from hourly sums as from minutes', function () {
    LogCounts::add([
        ...hourLines($this->machine, 30, 9),
        ...array_map(fn (array $row) => [...$row, 'logged_at' => now()->subDay()->addMinutes(5)->getTimestampMs()], hourLines($this->machine, 0, 2)),
        ...hourLines($this->machine, 20, 3, 'info', 'docker:db'),
        ...hourLines($this->machine, 0, 4),
    ]);
    $fromMinutes = LogVolume::summary()['rows'];

    $this->artisan('logs:roll-up-counts')->assertSuccessful();

    expect(DB::table('log_count_hours')->count())->toBeGreaterThan(0)
        ->and(LogVolume::summary()['rows'])->toBe($fromMinutes)
        ->and($fromMinutes[0]['lines'])->toBe(9)
        ->and($fromMinutes[0]['top'])->toBe('docker:web');
});
