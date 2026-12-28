<?php

use App\Enums\Plan;
use App\Mcp\Scopes;
use App\Models\BackupDestination;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Machines\MachineName;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** @return array{0: Workspace, 1: Machine, 2: string} */
function machineNameSetup(): array
{
    config()->set('serveros.coming_soon', false);
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202), '*' => Http::response(null, 404)]);
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1', 'ip_address' => '10.0.0.5']);
    $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => '0.1.1-pre.51', 'facts' => ['docker_version' => '27.1'], 'inventory' => ['services' => [
        ['key' => 'docker:shop1234', 'name' => 'serveros-shop-cccccccccccc', 'kind' => 'app', 'ports' => [3000], 'details' => ['managed' => 'true']],
    ]]])->save();
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);

    return [$workspace, $machine, mcpKey($workspace, $member, [Scopes::READ, Scopes::WRITE])];
}

test('a name with a line break or a control character is refused through a connection', function (string $name) {
    [$workspace, $machine, $key] = machineNameSetup();

    $renamed = mcpCall($workspace, $key, 'update_machine', ['machine' => 'web-1', 'name' => $name]);

    expect($renamed['error'])->toBeTrue()
        ->and($renamed['text'])->toContain('one line of text')
        ->and($machine->refresh()->name)->toBe('web-1');
})->with([
    "web-1\n!echo marker\n-mkdir x",
    "web-1\r!id",
    "web\t1",
    "web\x001",
    "web\u{2028}1",
    "web\u{202E}1",
]);

test('the dashboard refuses one too, and takes an ordinary name', function () {
    [$workspace, $machine] = machineNameSetup();
    $url = $workspace->url()."/machines/{$machine->id}";

    $this->actingAs($workspace->owner)->from($url)->patch($url, ['name' => "web-1\n!echo marker", 'environment' => 'production'])
        ->assertSessionHasErrors('name');
    expect($machine->refresh()->name)->toBe('web-1');

    $this->actingAs($workspace->owner)->from($url)->patch($url, ['name' => 'Wéb 1 (EU) #2', 'environment' => 'production'])
        ->assertSessionHasNoErrors();
    expect($machine->refresh()->name)->toBe('Wéb 1 (EU) #2');
});

test('a name is saved as one line wherever it comes from', function () {
    [, $machine] = machineNameSetup();

    $machine->forceFill(['name' => "db-1\n!echo marker\r\n-mkdir x\t"])->save();

    expect($machine->refresh()->name)->toBe('db-1 !echo marker -mkdir x')
        ->and(MachineName::clean("a\x00b\u{2029}c"))->toBe('a b c');
});

test('a backup of a machine whose stored name has line breaks sends a one-line prefix', function () {
    [$workspace, $machine, $key] = machineNameSetup();
    $vault = Machine::factory()->for($workspace)->create(['name' => 'vault', 'ip_address' => '203.0.113.9']);
    $vault->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'inventory' => ['services' => []]])->save();
    $destination = new BackupDestination(['name' => 'Vault', 'type' => 'machine', 'machine_id' => $vault->id]);
    $destination->forceFill(['workspace_id' => $workspace->id, 'status' => 'ready', 'public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAID3ubrWIidC40h+ZxYSYIaudOGNpgpQmmMymSHis6Jzp serveros-backups', 'private_key' => 'test-private-key', 'host_key' => 'ssh-ed25519 AAAAhost'])->save();
    $machine->forceFill(['backup_destination_id' => $destination->id])->save();
    // As a row saved before names were checked.
    DB::table('machines')->where('id', $machine->id)->update(['name' => "web-1\n!echo marker\n-mkdir x"]);

    $run = mcpCall($workspace, $key, 'run_backup', ['machine' => (string) $machine->id]);
    expect($run['error'])->toBeFalse($run['text']);

    $prefix = DaemonJob::query()->where('kind', 'backup_to')->sole()->command['job']['prefix'];
    expect($prefix)->toBe($workspace->slug."/web-1 !echo marker -mkdir x-{$machine->uid}")
        ->and(preg_match('/[\x00-\x1f\x7f]/', $prefix))->toBe(0);
});
