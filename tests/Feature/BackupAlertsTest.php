<?php

use App\Models\Backup;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\MonitorAlert;
use App\Support\Health\MachineWatcher;
use App\Support\Health\WeeklySummary;
use App\Support\Health\WorkspaceHealth;
use App\Support\Machines\MachineIdentity;
use App\Support\SetupGuide;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/** @param  array<string, mixed>  $attributes */
function backupAlertMachine(Workspace $workspace, string $name = 'web-1', array $attributes = []): Machine
{
    $machine = Machine::factory()->for($workspace)->create(['name' => $name, 'environment' => 'production', 'last_backup_at' => null]);
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'inventory' => ['services' => [
            ['key' => 'docker:db', 'name' => 'shop-db', 'kind' => 'database', 'status' => 'running', 'ports' => [], 'details' => ['managed' => 'true', 'backup' => 'pg_dumpall', 'image' => 'postgres:17']],
            ['key' => 'docker:web', 'name' => 'ghost', 'kind' => 'app', 'status' => 'running', 'ports' => [], 'details' => ['managed' => 'true', 'backup' => 'tar']],
        ]],
        ...$attributes,
    ])->save();

    return $machine->refresh();
}

function watchBackups(Machine ...$machines): int
{
    foreach ($machines as $machine) {
        $machine->refresh()->forceFill(['last_seen_at' => now()])->saveQuietly();
    }

    return app(MachineWatcher::class)->run();
}

function backupRow(Machine $machine, string $state, ?string $error = null): Backup
{
    $backup = new Backup(['service' => 'docker:db', 'service_name' => 'shop-db', 'trigger' => 'scheduled', 'state' => $state]);
    $backup->forceFill(['machine_id' => $machine->id, 'error' => $error, 'finished_at' => now()])->save();

    return $backup;
}

/** @return list<string> */
function backupSubjects(User $user): array
{
    return array_values(Notification::sent($user, MonitorAlert::class)->map(fn (MonitorAlert $n) => $n->subject)->all());
}

test('a late backup alerts once, says why, and says when it’s caught up', function () {
    Notification::fake();
    $workspace = Workspace::factory()->create();
    $destination = $workspace->backupDestinations()->create(['name' => 'R2', 'type' => 's3', 'settings' => []]);
    $machine = backupAlertMachine($workspace);
    $machine->forceFill(['backup_destination_id' => $destination->id, 'backup_schedule' => 'daily'])->save();
    $machine->forceFill(['last_backup_at' => now()])->save();

    $this->travel(30)->hours();
    expect(watchBackups($machine))->toBe(0);

    $this->travel(7)->hours();
    backupRow($machine, 'failed', 'The bucket refused the key.');
    expect(watchBackups($machine))->toBe(1)->and(watchBackups($machine))->toBe(0);
    $this->travel(2)->days();
    expect(watchBackups($machine))->toBe(0);
    Notification::assertSentTo($workspace->owner, MonitorAlert::class, fn (MonitorAlert $n) => $n->subject === 'web-1 hasn’t been backed up for 1 day'
        && $n->bad && $n->url === $workspace->url('/backups')
        && $n->lines[0] === 'It’s set to back up every day, and the next backup is overdue.');

    // The failure's own alert says so too, so this one only edits what the chats have.
    $machine->forceFill(['last_backup_at' => now()])->save();
    expect(watchBackups($machine))->toBe(0)->and($machine->refresh()->alert_state ?? [])->not->toHaveKey('backup_late');

    Backup::query()->delete();
    $this->travel(37)->hours();
    expect(watchBackups($machine))->toBe(1);
    $machine->forceFill(['last_backup_at' => now()])->save();
    expect(watchBackups($machine))->toBe(1)
        ->and(backupSubjects($workspace->owner))->toBe(['web-1 hasn’t been backed up for 1 day', 'web-1 hasn’t been backed up for 1 day', 'web-1 is backed up again']);
});

test('a schedule with nowhere to send its backups is late, and the alert says so', function () {
    Notification::fake();
    $workspace = Workspace::factory()->create();
    $machine = backupAlertMachine($workspace);
    $machine->forceFill(['backup_schedule' => 'weekly'])->save();

    $this->travel(7)->days();
    expect(watchBackups($machine))->toBe(0);
    $this->travel(2)->days();
    expect(watchBackups($machine))->toBe(1);
    Notification::assertSentTo($workspace->owner, MonitorAlert::class, fn (MonitorAlert $n) => $n->subject === 'web-1 hasn’t been backed up yet'
        && $n->lines === [
            'It’s set to back up every week, and no backup has finished yet.',
            'It has nowhere to send them: its destination was removed or moved. Choose another one.',
        ]);

    // Turned off: not late any more, but nothing to celebrate either.
    $machine->refresh()->forceFill(['backup_schedule' => 'off'])->save();
    expect(watchBackups($machine))->toBe(0)->and($machine->refresh()->alert_state ?? [])->not->toHaveKey('backup_late');
});

test('turning a schedule on for an old machine gives it time to run first', function () {
    Notification::fake();
    $workspace = Workspace::factory()->create();
    $machine = backupAlertMachine($workspace, attributes: ['last_backup_at' => now()->subMonths(2), 'backup_asked_at' => now()]);
    $machine->forceFill(['created_at' => now()->subYear()])->save();

    $machine->forceFill(['backup_schedule' => 'daily'])->save();
    expect(watchBackups($machine))->toBe(0)
        ->and(array_column(app(WorkspaceHealth::class)->issues($workspace), 'id'))->not->toContain("backup-{$machine->id}-overdue");

    $this->travel(37)->hours();
    expect(watchBackups($machine))->toBe(1);
});

test('a machine left behind, in maintenance or with backup alerts off says nothing about late backups', function () {
    Notification::fake();
    $workspace = Workspace::factory()->create();
    $late = ['backup_schedule' => 'daily', 'last_backup_at' => now()->subDays(20), 'backup_scheduled_at' => now()->subMonth()];
    $gone = backupAlertMachine($workspace, 'gone');
    $gone->forceFill([...$late, 'last_seen_at' => now()->subDays(12), 'alert_state' => ['offline' => now()->subDays(12)->getTimestamp()]])->saveQuietly();
    $worked = backupAlertMachine($workspace, 'worked-on');
    $worked->forceFill([...$late, 'maintenance_until' => now()->addHour()])->saveQuietly();

    expect(watchBackups($worked))->toBe(0)->and($worked->refresh()->alert_state ?? [])->not->toHaveKey('backup_late');

    // Back after days away, its next backup gets to run before anyone hears it's late.
    $gone->refresh()->forceFill(['alert_state' => ['backup_late' => $gone->alert_state['backup_late']]])->saveQuietly();
    expect(watchBackups($gone))->toBe(0);
    $gone->refresh()->forceFill(['last_backup_at' => now()])->saveQuietly();
    expect(watchBackups($gone))->toBe(0)->and($gone->refresh()->alert_state ?? [])->not->toHaveKey('backup_late');

    $workspace->forceFill(['alert_muted' => ['backups']])->save();
    $this->travel(2)->hours();
    watchBackups($worked, $gone);
    expect(backupSubjects($workspace->owner))->toBe([]);
});

test('a machine that gets its first database is asked about backups a day later, once', function () {
    Notification::fake();
    $workspace = Workspace::factory()->create();
    $machine = backupAlertMachine($workspace);
    $empty = backupAlertMachine($workspace, 'empty', ['inventory' => ['services' => []]]);
    $dev = backupAlertMachine($workspace, 'laptop', ['environment' => 'development']);
    $asked = backupAlertMachine($workspace, 'asked', ['backup_asked_at' => now()]);
    $all = [$machine, $empty, $dev, $asked];

    expect(watchBackups(...$all))->toBe(0);
    $this->travel(23)->hours();
    expect(watchBackups(...$all))->toBe(0);
    $this->travel(2)->hours();
    expect(watchBackups(...$all))->toBe(1);
    $this->travel(3)->days();
    expect(watchBackups(...$all))->toBe(0);

    Notification::assertSentToTimes($workspace->owner, MonitorAlert::class, 1);
    Notification::assertSentTo($workspace->owner, MonitorAlert::class, fn (MonitorAlert $n) => $n->subject === 'web-1 has no backups'
        && str_starts_with($n->lines[0], 'It runs shop-db and ghost.') && $n->actionLabel === 'Turn on backups');
});

test('nobody who set backups up is asked to turn them on', function () {
    Notification::fake();
    $workspace = Workspace::factory()->create();
    $machine = backupAlertMachine($workspace);
    watchBackups($machine);

    $machine->refresh()->forceFill(['backup_schedule' => 'daily'])->save();
    $machine->forceFill(['backup_schedule' => 'off'])->save();
    $this->travel(2)->days();

    expect(watchBackups($machine))->toBe(0)->and($machine->refresh()->backup_asked_at)->not->toBeNull();
});

test('Home, the weekly summary and the setup guide ask for backups', function () {
    $workspace = Workspace::factory()->create();
    $db = backupAlertMachine($workspace, 'db-1');
    $app = backupAlertMachine($workspace, 'app-1', ['inventory' => ['services' => [
        ['key' => 'docker:a', 'name' => 'ghost', 'kind' => 'app', 'ports' => [], 'details' => ['managed' => 'true', 'backup' => 'tar']],
        ['key' => 'docker:b', 'name' => 'proxy', 'kind' => 'web_server', 'ports' => [], 'details' => ['managed' => 'true', 'backup' => 'none']],
    ]]]);
    $seen = backupAlertMachine($workspace, 'seen-1', ['inventory' => ['services' => [
        ['key' => 'systemd:mongod.service', 'name' => 'mongodb', 'kind' => 'database', 'ports' => [], 'details' => []],
        ['key' => 'systemd:postgresql.service', 'name' => 'postgresql', 'kind' => 'database', 'ports' => [], 'details' => []],
    ]]]);

    $issues = collect(app(WorkspaceHealth::class)->issues($workspace))->keyBy('id');
    expect($issues["backup-{$db->id}-off"])->toMatchArray(['severity' => WorkspaceHealth::WARNING, 'title' => 'db-1 isn’t backed up', 'action' => 'Turn on backups'])
        ->and($issues["backup-{$db->id}-off"]['detail'])->toStartWith('It runs shop-db and ghost, with nothing to restore from')
        ->and($issues["backup-{$app->id}-off"]['severity'])->toBe(WorkspaceHealth::NOTICE)
        ->and($issues["backup-{$app->id}-off"]['detail'])->toStartWith('It runs ghost, with nothing')
        ->and($issues["backup-{$seen->id}-unmanaged"])->toMatchArray(['severity' => WorkspaceHealth::NOTICE, 'title' => 'postgresql on seen-1 isn’t backed up', 'href' => "/machines/{$seen->id}/services/systemd%3Apostgresql.service"]);

    $summary = app(WeeklySummary::class)->build($workspace);
    expect(collect($summary['sections'])->firstWhere('title', 'Needs attention')['lines'])->toBe(['db-1 isn’t backed up', 'app-1 isn’t backed up']);

    $done = fn () => collect(SetupGuide::build($workspace, $workspace->owner)['groups'])->flatMap(fn ($g) => $g['steps'])->firstWhere('key', 'backups')['done'];
    $db->forceFill(['last_backup_at' => now()])->save();
    expect($done())->toBeFalse();
    $destination = $workspace->backupDestinations()->create(['name' => 'R2', 'type' => 's3', 'settings' => []]);
    $db->forceFill(['backup_destination_id' => $destination->id, 'backup_schedule' => 'daily'])->save();
    expect($done())->toBeTrue();
});

test('swapping two machines’ hardware leaves the backup alerts with the machine that backs up', function () {
    $workspace = Workspace::factory()->create();
    $a = backupAlertMachine($workspace, 'a', ['alert_state' => ['backup_late' => 1_700_000_000, 'disk' => 1_700_000_000]]);
    $b = backupAlertMachine($workspace, 'b');

    MachineIdentity::swap($a, $b);

    expect($a->refresh()->alert_state)->toBe(['backup_late' => 1_700_000_000])
        ->and($b->refresh()->alert_state)->toBe(['disk' => 1_700_000_000]);
});
