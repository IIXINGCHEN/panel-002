<?php

use App\Enums\Plan;
use App\Jobs\AdvanceIntegrationOperation;
use App\Mcp\Scopes;
use App\Models\Activity;
use App\Models\BackupDestination;
use App\Models\DaemonEnrolment;
use App\Models\Integration;
use App\Models\IntegrationOperation;
use App\Models\IntegrationServer;
use App\Models\Machine;
use App\Models\McpToken;
use App\Models\McpToolCall;
use App\Models\Tag;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use App\Support\Extensions\Extensions;
use App\Support\Integrations\Servers\CloudServers;
use App\Support\Integrations\Servers\ServerOperations;
use App\Support\Servers\SetupField;
use App\Support\Servers\SetupProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\FakeHetzner;

const CLOUD_SERVER = ['name' => 'Host-1', 'location' => 'fsn1', 'type' => 'cx22', 'image' => 'ubuntu-24.04'];

beforeEach(function () {
    Sleep::fake();
    Queue::fake([AdvanceIntegrationOperation::class]);
    config()->set('daemon.install_ready', true);
    $this->hetzner = FakeHetzner::install();
    $this->workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $this->account = cloudAccount($this->workspace);
    $this->key = cloudKey($this->workspace);
});

function cloudAccount(Workspace $workspace, string $provider = 'hetzner', string $label = 'Acme prod'): Integration
{
    return $workspace->integrations()->create([
        'provider' => $provider,
        'label' => $label,
        'credentials' => ['token' => FakeHetzner::TOKEN],
        'fingerprint' => Integration::fingerprintOf($provider, ['token' => $label]),
        'meta' => ['servers' => 0],
        'status' => Integration::CONNECTED,
        'last_checked_at' => now(),
    ]);
}

/** @param  list<string>  $scopes */
function cloudKey(Workspace $workspace, array $scopes = [Scopes::READ, Scopes::WRITE], ?User $user = null): string
{
    return McpToken::issueKey($workspace, $user ?? $workspace->owner, 'CI', $scopes, McpToken::API)[1];
}

/** @param  array<string, mixed>  $body */
function cloudApi(string $method, string $path, array $body = [], ?string $key = null): TestResponse
{
    return test()->withToken($key ?? test()->key)->json($method, "/api/v1/{$path}", $body);
}

function agentProfile(): SetupProfile
{
    $profile = new SetupProfile(
        key: 'my-agent',
        label: 'My agent',
        description: 'Installs my agent.',
        fields: [new SetupField('password', 'Its password.', ['min:4']), new SetupField('note', 'A note.', required: false)],
        lines: fn (array $values) => ['curl -fsSL https://example.com/agent.sh -o /root/agent.sh', "bash /root/agent.sh {$values['password']}".(isset($values['note']) ? " {$values['note']}" : '')],
    );
    app(Extensions::class)->addSetupProfile($profile);

    return $profile;
}

function cloudMachine(): Machine
{
    test()->hetzner->server(42, 'web-1', '198.51.100.7');
    $machine = Machine::factory()->for(test()->workspace)->create(['name' => 'web-1', 'ip_address' => '198.51.100.7']);
    app(CloudServers::class)->sync(test()->account);
    test()->hetzner->calls = [];

    return $machine;
}

test('the accounts that can make servers are listed, with what each can make', function () {
    cloudAccount($this->workspace, 'proxmox', 'Home lab');
    cloudAccount($this->workspace, 'sentry', 'Errors');
    cloudAccount(Workspace::factory()->create(), label: 'Theirs');

    cloudApi('GET', 'cloud-accounts')->assertOk()
        ->assertJsonPath('data.accounts', [['id' => $this->account->id, 'provider' => 'hetzner', 'name' => 'Acme prod', 'status' => 'connected']]);

    foreach ([$this->account->id, 'acme prod'] as $reference) {
        $options = cloudApi('GET', 'cloud-accounts/'.rawurlencode((string) $reference).'/options')->assertOk()->json('data');
    }
    expect(collect($options['locations'])->firstWhere('id', 'fsn1'))->toMatchArray(['id' => 'fsn1', 'name' => 'Falkenstein'])
        ->and($options['types'][0])->toMatchArray(['id' => 'cx22', 'name' => 'CX22', 'cpus' => 2, 'memoryMb' => 4096, 'diskGb' => 40, 'architecture' => 'x86'])
        ->and($options['types'][0]['price'])->toBe(['monthly' => 4.59, 'hourly' => $options['types'][0]['prices']['fsn1']['hourly'], 'currency' => 'EUR'])
        ->and($options['types'][0]['locations'])->toContain('fsn1')
        ->and(collect($options['images'])->pluck('id')->all())->toContain('ubuntu-24.04')
        ->and($options['sshKeys'])->toBe([['id' => '7', 'name' => 'sam@laptop']]);

    cloudApi('GET', 'cloud-accounts/999/options')->assertUnprocessable()->assertJsonPath('error.type', 'unprocessable');
});

test('making a server sends the provider the same cloud-init as the dashboard, with its tags and policy waiting on the join', function () {
    $policy = $this->workspace->machinePolicies()->create(['name' => 'Hosts', 'docker_cleanup' => false]);

    $made = cloudApi('POST', 'cloud-servers', [...CLOUD_SERVER, 'account' => $this->account->id, 'sshKeys' => ['7'], 'tags' => ['env:prod'], 'policy' => 'hosts'])->assertOk()->json('data');

    $body = $this->hetzner->bodyOf('POST', 'servers');
    $enrolment = DaemonEnrolment::query()->sole();
    $operation = IntegrationOperation::query()->sole();
    preg_match('/--token=\x27([a-f0-9]{64})\x27/', $body['user_data'], $match);
    expect($body)->toMatchArray(['name' => 'host-1', 'location' => 'fsn1', 'server_type' => 'cx22', 'image' => 'ubuntu-24.04', 'ssh_keys' => [7]])
        ->and(hash('sha256', $match[1]))->toBe($enrolment->token_hash)
        ->and($enrolment->machine_policy_id)->toBe($policy->id)
        ->and($enrolment->metadata)->toBe(['tags' => [Tag::query()->where('key', 'env:prod')->sole()->id]])
        ->and($enrolment->user_id)->toBe($this->workspace->owner_id)
        ->and($made['operation'])->toMatchArray(['id' => $operation->id, 'state' => 'running', 'name' => 'host-1', 'account' => $this->account->id, 'serverId' => $operation->server_id, 'error' => null])
        ->and($made['machineId'])->toBeNull()
        ->and($made['enrolmentId'])->toBe($enrolment->id)
        ->and(Activity::query()->where('action', 'machine.server_create')->sole()->meta['via'])->toBe('api')
        ->and(ActivityLine::sentence(Activity::query()->where('action', 'machine.server_create')->sole()))->toBe($this->workspace->owner->name.' made the server host-1 at Hetzner Cloud (CX22 in Falkenstein)');
    Queue::assertPushed(AdvanceIntegrationOperation::class);
});

test('an operation is followed until the machine joins, or says why it failed', function () {
    $id = cloudApi('POST', 'cloud-servers', [...CLOUD_SERVER, 'account' => $this->account->id])->json('data.operation.id');

    cloudApi('GET', "cloud-servers/operations/{$id}")->assertOk()
        ->assertJsonPath('data.operation.state', 'running')
        ->assertJsonPath('data.operation.steps', [
            ['key' => 'create', 'label' => 'Make the server', 'state' => 'done'],
            ['key' => 'boot', 'label' => 'Start it', 'state' => 'current'],
            ['key' => 'install', 'label' => 'Install ServerOS and join', 'state' => 'todo'],
        ])
        ->assertJsonPath('data.machineId', null);

    $machine = Machine::factory()->for($this->workspace)->create(['name' => 'host-1']);
    app(CloudServers::class)->claim(DaemonEnrolment::query()->sole(), $machine);
    cloudApi('GET', "cloud-servers/operations/{$id}")->assertOk()
        ->assertJsonPath('data.operation.state', 'done')
        ->assertJsonPath('data.machineId', $machine->id);

    $failed = cloudApi('POST', 'cloud-servers', [...CLOUD_SERVER, 'name' => 'host-2', 'account' => $this->account->id])->json('data.operation');
    unset($this->hetzner->servers[(int) $failed['serverId']]);
    IntegrationOperation::query()->whereKey($failed['id'])->update(['action_id' => null]);
    app(ServerOperations::class)->advance(IntegrationOperation::query()->findOrFail($failed['id']));
    cloudApi('GET', "cloud-servers/operations/{$failed['id']}")->assertOk()
        ->assertJsonPath('data.operation.state', 'failed')
        ->assertJsonPath('data.operation.error', 'The server was deleted before it joined.');

    $resize = $this->account->operations()->create(['kind' => 'resize', 'server_id' => '42', 'state' => 'running', 'step' => 'stop']);
    $theirs = cloudAccount(Workspace::factory()->create())->operations()->create(['kind' => 'create', 'server_id' => '43', 'state' => 'running', 'step' => 'boot']);
    foreach ([$resize->id, $theirs->id] as $other) {
        cloudApi('GET', "cloud-servers/operations/{$other}")->assertUnprocessable();
    }
});

test('a server that can’t be made says why, and gives its join token back', function () {
    $make = fn (array $changes) => cloudApi('POST', 'cloud-servers', [...CLOUD_SERVER, 'account' => $this->account->id, 'tags' => ['new-tag'], ...$changes])->assertUnprocessable();

    $make(['name' => 'host 1'])->assertJsonPath('error', ['type' => 'invalid_arguments', 'message' => 'Invalid arguments: The name takes letters, numbers and dashes, like web-3.']);
    $make(['type' => 'cx42', 'location' => 'hel1'])->assertJsonPath('error', ['type' => 'invalid_arguments', 'message' => 'Invalid arguments: That server type can’t be made in this location. Pick another.']);
    $make(['type' => 'cax11', 'image' => 'debian-12'])->assertJsonPath('error.message', 'Invalid arguments: That system doesn’t run on this server type. Pick another.');
    $make(['sshKeys' => ['8']])->assertJsonPath('error.message', 'Invalid arguments: One of the SSH keys isn’t in this project any more.');
    $make(['account' => 'Nope'])->assertJsonPath('error.type', 'unprocessable');
    $make(['policy' => 'Nope'])->assertJsonPath('error.type', 'unprocessable');
    $make(['setup' => ['profile' => 'nope']])->assertJsonPath('error.message', 'There’s no setup profile “nope” here. list_setup_profiles shows them.');
    $make(['setup' => []])->assertJsonPath('error.type', 'invalid_arguments');
    expect($this->hetzner->called('POST'))->toBe([])
        ->and(Tag::query()->count())->toBe(0)
        ->and(DaemonEnrolment::query()->count())->toBe(0);

    $this->hetzner->failNext('POST', 'servers', 403, ['error' => ['code' => 'resource_limit_exceeded', 'message' => 'server limit exceeded']]);
    $make([])->assertJsonPath('error', ['type' => 'unprocessable', 'message' => 'Hetzner says this project has reached a limit: server limit exceeded.']);
    expect(DaemonEnrolment::query()->sole()->expires_at->isPast())->toBeTrue()
        ->and(IntegrationOperation::query()->count())->toBe(0)
        ->and(Activity::query()->where('action', 'machine.server_create')->count())->toBe(0);
});

test('a workspace at its machine limit can’t make one', function () {
    $this->workspace->forceFill(['machine_limit_override' => 1])->save();
    Machine::factory()->for($this->workspace)->create();

    cloudApi('POST', 'cloud-servers', [...CLOUD_SERVER, 'account' => $this->account->id])->assertUnprocessable()
        ->assertJsonPath('error.message', 'Your plan’s machines are all in use. Make room or upgrade, then make the server.');
    expect($this->hetzner->called('POST'))->toBe([]);
});

test('making and deleting need a key that makes changes, and every part needs a role that manages machines', function () {
    $machine = cloudMachine();
    $readOnly = cloudKey($this->workspace, [Scopes::READ]);
    cloudApi('GET', 'cloud-accounts', key: $readOnly)->assertOk();
    cloudApi('POST', 'cloud-servers', [...CLOUD_SERVER, 'account' => $this->account->id], $readOnly)->assertForbidden();
    cloudApi('DELETE', "machines/{$machine->id}/cloud-server", ['confirm' => 'web-1'], $readOnly)->assertForbidden();

    $viewer = User::factory()->create();
    $this->workspace->members()->attach($viewer, ['role' => 'viewer']);
    $theirs = cloudKey($this->workspace, user: $viewer);
    foreach ([['GET', 'cloud-accounts'], ['GET', "cloud-accounts/{$this->account->id}/options"], ['GET', 'setup-profiles'], ['GET', 'cloud-servers/operations/1'], ['POST', 'cloud-servers'], ['DELETE', "machines/{$machine->id}/cloud-server"]] as [$method, $path]) {
        cloudApi($method, $path, key: $theirs)->assertForbidden();
    }
    expect($this->hetzner->calls)->toBe([]);
});

test('setup profiles are listed with their fields, and the panel has none of its own', function () {
    $before = cloudApi('GET', 'setup-profiles')->assertOk()->json('data.profiles');
    agentProfile();

    expect(cloudApi('GET', 'setup-profiles')->assertOk()->json('data.profiles'))->toBe([...$before, [
        'key' => 'my-agent',
        'label' => 'My agent',
        'description' => 'Installs my agent.',
        'fields' => [['name' => 'password', 'description' => 'Its password.', 'required' => true], ['name' => 'note', 'description' => 'A note.', 'required' => false]],
    ]]);
});

test('a setup profile runs after the ServerOS install with its values quoted, and they’re never kept', function () {
    agentProfile();
    $secret = "it's $(reboot); \"hunter2\" é";

    cloudApi('POST', 'cloud-servers', [...CLOUD_SERVER, 'account' => $this->account->id, 'setup' => ['profile' => 'my-agent', 'values' => ['password' => $secret]]])->assertOk();

    $data = Yaml::parse($this->hetzner->bodyOf('POST', 'servers')['user_data']);
    $lines = explode("\n", rtrim($data['write_files'][0]['content']));
    expect($lines)->toHaveCount(7)
        ->and($lines[4])->toContain('--token=')
        ->and($lines[5])->toBe('curl -fsSL https://example.com/agent.sh -o /root/agent.sh')
        ->and($lines[6])->toBe("bash /root/agent.sh 'it'\\''s $(reboot); \"hunter2\" é'")
        ->and($data['runcmd'])->toBe([['bash', '/root/serveros-install.sh']]);

    $call = McpToolCall::query()->where('tool', 'create_cloud_server')->sole();
    expect($call->arguments['setup'])->toBe(['profile' => 'my-agent', 'values' => '[hidden]'])
        ->and(Activity::query()->where('action', 'machine.server_create')->sole()->meta['setup'])->toBe('my-agent');
    foreach (['integration_operations', 'integration_servers', 'integrations', 'activities', 'mcp_tool_calls', 'daemon_enrolments'] as $table) {
        expect(json_encode(DB::table($table)->get(), JSON_UNESCAPED_UNICODE))->not->toContain('hunter2');
    }
});

test('a setup profile’s values are checked before anything is made', function (array $values, string $why) {
    agentProfile();

    $answer = cloudApi('POST', 'cloud-servers', [...CLOUD_SERVER, 'account' => $this->account->id, 'setup' => ['profile' => 'my-agent', 'values' => $values]])
        ->assertUnprocessable()->assertJsonPath('error.type', 'invalid_arguments');

    expect($answer->json('error.message'))->toBe("Invalid arguments: {$why}")
        ->and($this->hetzner->called('POST'))->toBe([])
        ->and(DaemonEnrolment::query()->count())->toBe(0)
        ->and(McpToolCall::query()->sole()->error)->not->toContain('hunter2');
})->with([
    'missing' => [[], 'The password field is required.'],
    'its own rule' => [['password' => 'abc'], 'The password field must be at least 4 characters.'],
    'not text' => [['password' => ['hunter2']], 'The password field must be a string.'],
    'a line break' => [['password' => "hunter2\nreboot"], 'The password field format is invalid.'],
    'a Unicode line break' => [['password' => "hunter2\u{2028}reboot"], 'The password field format is invalid.'],
    'a field it doesn’t have' => [['password' => 'hunter2', 'hunter2' => 'x'], 'The setup profile my-agent only takes these values: password, note.'],
]);

test('deleting a machine’s cloud server needs its name, deletes it at the provider and removes the machine', function () {
    $machine = cloudMachine();
    $url = "machines/{$machine->id}/cloud-server";
    BackupDestination::query()->forceCreate(['workspace_id' => $this->workspace->id, 'machine_id' => $machine->id, 'name' => 'Vault', 'type' => 'sftp', 'status' => 'ok']);

    $warning = cloudApi('DELETE', $url)->assertUnprocessable()->json('error.message');
    expect($warning)->toContain('This deletes the server at Hetzner Cloud with everything on it')->toContain('“Vault”')->toContain('“web-1”');
    cloudApi('DELETE', $url, ['confirm' => 'web-2'])->assertUnprocessable();
    expect($this->hetzner->called('DELETE'))->toBe([]);

    $this->hetzner->failNext('DELETE', 'servers/42', 403, ['error' => ['code' => 'forbidden', 'message' => 'insufficient permissions']]);
    cloudApi('DELETE', $url, ['confirm' => 'web-1'])->assertUnprocessable()->assertJsonPath('error.type', 'unprocessable');
    expect($machine->fresh())->not->toBeNull()->and(IntegrationServer::query()->count())->toBe(1);

    cloudApi('DELETE', $url, ['confirm' => 'web-1'])->assertOk()
        ->assertJsonPath('data.deleted', ['id' => $machine->id, 'name' => 'web-1'])
        ->assertJsonPath('data.server', ['id' => '42', 'account' => $this->account->id, 'provider' => 'Hetzner Cloud']);
    expect($machine->fresh())->toBeNull()
        ->and(isset($this->hetzner->servers[42]))->toBeFalse()
        ->and(IntegrationServer::query()->count())->toBe(0)
        ->and(ActivityLine::sentence(Activity::query()->where('action', 'machine.server_delete')->sole()))->toBe($this->workspace->owner->name.' deleted the server of web-1 at Hetzner Cloud, and removed the machine');
});

test('a machine with no cloud server, or one being changed, isn’t deleted', function () {
    $plain = Machine::factory()->for($this->workspace)->create(['name' => 'plain']);
    cloudApi('DELETE', "machines/{$plain->id}/cloud-server", ['confirm' => 'plain'])->assertUnprocessable()
        ->assertJsonPath('error.message', 'plain isn’t linked to a cloud server that can be deleted from here. remove_machine takes it off ServerOS and leaves its server running.');

    $machine = cloudMachine();
    $this->account->operations()->create(['kind' => 'resize', 'machine_id' => $machine->id, 'server_id' => '42', 'state' => 'running', 'step' => 'stop']);
    cloudApi('DELETE', "machines/{$machine->id}/cloud-server", ['confirm' => 'web-1'])->assertUnprocessable()
        ->assertJsonPath('error.message', 'Something else is changing this server. Wait for it to finish.');
    expect($this->hetzner->called('DELETE'))->toBe([])->and(Machine::query()->count())->toBe(2);
});
