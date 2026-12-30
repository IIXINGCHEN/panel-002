<?php

use App\Actions\Workspaces\CreateWorkspace;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceSlugs;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** @return list<array<string, mixed>> */
function sentryReport(): array
{
    return [['v' => 1, 'kind' => 'telemetry', 'payload' => ['samples' => [
        ['ts' => now()->getTimestamp(), 'cpu_percent' => 12, 'mem_used' => 1024, 'disks' => [], 'load' => [0, 0, 0]],
    ]]]];
}

function sentryMachine(): Machine
{
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    $machine = Machine::factory()->for(Workspace::factory()->create())->create();
    $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now()])->save();

    return $machine;
}

test('a machine removed while its report is being saved is unknown, not an error', function () {
    $machine = sentryMachine();
    Machine::retrieved(fn (Machine $found) => DB::table('machines')->where('id', $found->id)->delete());

    $this->withHeaders(['X-Gateway-Secret' => 'test-gateway-secret'])
        ->postJson("/api/gateway/machines/{$machine->uid}/ingest", ['envelopes' => sentryReport()])
        ->assertNotFound()
        ->assertJsonPath('code', 'machine_unknown');
});

test('a database error for a machine that is still here stays an error', function () {
    $machine = sentryMachine();
    DB::statement('drop table machine_samples');

    $this->withoutExceptionHandling();
    expect(fn () => $this->withHeaders(['X-Gateway-Secret' => 'test-gateway-secret'])
        ->postJson("/api/gateway/machines/{$machine->uid}/ingest", ['envelopes' => sentryReport()]))
        ->toThrow(QueryException::class);
});

test('a job address that isn’t a UUID never reaches the database', function (string $path) {
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();
    $asked = [];
    DB::listen(function ($query) use (&$asked) {
        if (str_contains($query->sql, 'daemon_jobs') && str_contains($query->sql, 'where "id"')) {
            $asked[] = $query->sql;
        }
    });

    $this->actingAs($workspace->owner)
        ->get('/'.$workspace->slug.'/machines/'.$machine->id.'/'.$path)
        ->assertNotFound();
    expect($asked)->toBe([]);
})->with(['jobs/abc', "services/docker:db/database/1' or 1=1--", 'updates/abc']);

test('the release feed answers 404 to an arch that isn’t text', function () {
    $this->getJson('/api/daemon/releases/latest?arch[]=x86_64')->assertNotFound();
});

test('an address someone else takes first is picked again', function () {
    $owner = User::factory()->create();
    Workspace::factory()->create(['slug' => 'acme-83']);
    $this->mock(WorkspaceSlugs::class, fn ($mock) => $mock->shouldReceive('generate')->twice()->andReturn('acme-83', 'acme-84'));

    expect(app(CreateWorkspace::class)->create($owner, null, 'Acme')->slug)->toBe('acme-84');
});

test('an address the person chose isn’t swapped for another', function () {
    $owner = User::factory()->create();
    Workspace::factory()->create(['slug' => 'acme']);

    expect(fn () => app(CreateWorkspace::class)->create($owner, 'acme', 'Acme'))->toThrow(UniqueConstraintViolationException::class)
        ->and($owner->workspaces()->count())->toBe(0);
});
