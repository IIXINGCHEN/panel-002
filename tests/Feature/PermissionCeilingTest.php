<?php

use App\Enums\Plan;
use App\Enums\WorkspacePermission;
use App\Models\DaemonJob;
use App\Models\Integration;
use App\Models\Machine;
use App\Models\McpToken;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceAiKey;
use App\Models\WorkspaceCustomRole;
use App\Support\Integrations\Grafana\GrafanaPush;
use App\Support\Metrics\MetricsTokens;
use App\Support\Monitors\HostResolver;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        protected function addresses(string $host): array
        {
            return ['52.95.150.10'];
        }
    });
});

/** @param  list<WorkspacePermission>  $permissions */
function personWith(Workspace $workspace, array $permissions): User
{
    $role = WorkspaceCustomRole::query()->forceCreate([
        'workspace_id' => $workspace->id,
        'name' => 'Role '.Str::random(6),
        'permissions' => array_map(fn (WorkspacePermission $p) => $p->value, $permissions),
    ]);
    $user = User::factory()->create();
    $workspace->members()->attach($user, ['role' => 'viewer', 'custom_role_id' => $role->id]);

    return $user;
}

function serviceAccount(Workspace $workspace, string $role): User
{
    test()->actingAs($workspace->owner)->post($workspace->url('/settings/service-accounts'), ['name' => "The {$role}", 'role' => $role])->assertSessionHasNoErrors();

    return User::query()->where('service_for_workspace_id', $workspace->id)->where('name', "The {$role}")->sole();
}

/** @param  array<string, mixed>  $attributes */
function finishedJob(Machine $machine, string $kind, array $attributes): DaemonJob
{
    return DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'user_id' => $machine->workspace->owner_id,
        'kind' => $kind,
        'state' => 'succeeded',
        'command' => ['job' => ['type' => $kind]],
        'finished_at' => now(),
        ...$attributes,
    ]);
}

test('someone who only manages members can’t make a key for a service account that can do more than they can', function (string $role, string $access) {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $account = serviceAccount($workspace, $role);
    $person = personWith($workspace, [WorkspacePermission::ManageMembers]);

    $this->actingAs($person)->postJson($workspace->url("/settings/service-accounts/{$account->id}/keys"), ['name' => 'CI', 'access' => $access])
        ->assertForbidden()->assertJsonMissingPath('secret');

    expect(McpToken::query()->where('user_id', $account->id)->count())->toBe(0);
})->with([['admin', 'read'], ['admin', 'write'], ['member', 'read'], ['member', 'write']]);

test('someone who only manages members can’t remove a service account that can do more than they can', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $admin = serviceAccount($workspace, 'admin');
    $viewer = serviceAccount($workspace, 'viewer');
    McpToken::issueKey($workspace, $admin, 'CI', ['read'], McpToken::API);
    $person = personWith($workspace, [WorkspacePermission::ManageMembers]);

    $this->actingAs($person)->delete($workspace->url("/settings/service-accounts/{$admin->id}"))->assertForbidden();
    expect($admin->fresh())->not->toBeNull()->and(McpToken::query()->where('user_id', $admin->id)->active()->count())->toBe(1);

    $this->delete($workspace->url("/settings/service-accounts/{$viewer->id}"))->assertRedirect();
    expect($viewer->fresh())->toBeNull();
});

test('a service account key that can make changes needs someone who manages machines, as their own keys do', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $viewer = serviceAccount($workspace, 'viewer');
    $member = serviceAccount($workspace, 'member');
    $keys = fn (User $account) => $workspace->url("/settings/service-accounts/{$account->id}/keys");

    $this->actingAs(personWith($workspace, [WorkspacePermission::ManageMembers]));
    $this->postJson($keys($viewer), ['name' => 'CI', 'access' => 'write'])->assertUnprocessable()->assertJsonValidationErrors('access');
    $this->postJson($keys($viewer), ['name' => 'CI', 'access' => 'read'])->assertCreated();

    $this->actingAs(personWith($workspace, [WorkspacePermission::ManageMembers, WorkspacePermission::ManageMachines]));
    $this->postJson($keys($member), ['name' => 'CI', 'access' => 'write'])->assertCreated();
});

test('the members page says which service accounts the person may manage', function () {
    $this->withoutVite();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    serviceAccount($workspace, 'admin');
    serviceAccount($workspace, 'viewer');

    $this->actingAs(personWith($workspace, [WorkspacePermission::ManageMembers]))->get($workspace->url('/settings/members'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('serviceAccounts.0.name', 'The admin')->where('serviceAccounts.0.canManage', false)
            ->where('serviceAccounts.1.name', 'The viewer')->where('serviceAccounts.1.canManage', true));
});

test('the saved Grafana token is never sent to a new address', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $credentials = ['url' => 'https://acme.grafana.net', 'token' => 'fake-grafana-token', 'otlp_token' => 'fake-saved-otlp-token'];
    $grafana = $workspace->integrations()->create([
        'provider' => 'grafana', 'label' => 'Acme', 'credentials' => $credentials,
        'fingerprint' => Integration::fingerprintOf('grafana', $credentials), 'status' => Integration::CONNECTED,
        'settings' => ['push' => ['endpoint' => 'https://otlp.example.com/otlp', 'instance' => '1', 'at' => now()->toIso8601String()]],
    ]);
    Http::fake(['*' => Http::response([])]);
    $put = fn (array $form) => $this->actingAs(personWith($workspace, [WorkspacePermission::ManageMachines]))
        ->put($workspace->url("/integrations/{$grafana->id}/grafana/push"), $form);

    $put(['endpoint' => 'https://evil.example.net/otlp', 'instance' => '1'])->assertSessionHasErrors('token');
    $put(['endpoint' => 'https://otlp.example.com:8443/otlp', 'instance' => '1', 'token' => ''])->assertSessionHasErrors('token');
    Http::assertNothingSent();
    expect(GrafanaPush::of($grafana->fresh())['endpoint'])->toBe('https://otlp.example.com/otlp');

    // The same address, however it's written, keeps the token.
    $put(['endpoint' => 'https://otlp.example.com/otlp/v1/metrics', 'instance' => '2'])->assertSessionHasNoErrors();
    Http::assertSent(fn (Request $r) => $r->header('Authorization')[0] === 'Basic '.base64_encode('2:fake-saved-otlp-token'));

    $put(['endpoint' => 'https://new.example.net/otlp', 'instance' => '2', 'token' => 'fake-new-token'])->assertSessionHasNoErrors();
    Http::assertNotSent(fn (Request $r) => ! str_contains($r->url(), 'otlp.example.com') && str_contains(base64_decode(substr($r->header('Authorization')[0], 6)), 'saved'));
});

test('a saved AI key is never sent to a new address', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    foreach (['custom' => 'https://openrouter.ai/api/v1', 'ollama' => 'https://ollama.example.com'] as $provider => $url) {
        WorkspaceAiKey::query()->create(['workspace_id' => $workspace->id, 'provider' => $provider, 'key' => 'fake-saved-ai-key', 'hint' => '…-key', 'model' => 'm', 'base_url' => $url]);
    }
    Http::fake([
        'open.example.net/*' => Http::response(['models' => [['name' => 'm', 'model' => 'm']]]),
        '*' => Http::response(['error' => 'no'], 401),
    ]);
    $put = fn (string $provider, string $url) => $this->actingAs(personWith($workspace, [WorkspacePermission::ManageSettings]))
        ->put($workspace->url("/settings/ai/{$provider}"), ['url' => $url, 'model' => 'm']);

    $put('custom', 'https://evil.example.net/v1')->assertSessionHasErrors('key');
    $put('custom', 'https://openrouter.ai/someone-else/v1')->assertSessionHasErrors('key');
    Http::assertNothingSent();

    // Ollama often needs no key, so the new address is asked without one.
    $put('ollama', 'https://evil.example.net')->assertSessionHasErrors('key');
    expect(WorkspaceAiKey::query()->where('provider', 'ollama')->sole()->only(['key', 'base_url']))->toBe(['key' => 'fake-saved-ai-key', 'base_url' => 'https://ollama.example.com']);
    $put('ollama', 'https://open.example.net')->assertSessionHasNoErrors();
    expect(WorkspaceAiKey::query()->where('provider', 'ollama')->sole()->only(['key', 'hint', 'base_url']))->toBe(['key' => '', 'hint' => '', 'base_url' => 'https://open.example.net']);

    Http::assertNotSent(fn (Request $r) => str_contains(implode(' ', $r->header('Authorization')), 'fake-saved-ai-key'));
});

test('job results that need “manage machines” elsewhere aren’t shown to a viewer', function (string $kind, array $attributes) {
    $this->withoutVite();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = Machine::factory()->for($workspace)->create();
    $job = finishedJob($machine, $kind, $attributes);
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);

    [, $key] = McpToken::issueKey($workspace, $viewer, 'read', ['read'], McpToken::API);
    foreach (["/api/v1/jobs/{$job->id}", "/api/v1/jobs?kind={$kind}", '/api/v1/jobs', "/api/v1/machines/{$machine->id}"] as $path) {
        $this->withToken($key)->getJson($path)->assertOk()->assertDontSee('hunter2');
    }
    $this->flushHeaders()->actingAs($viewer);
    $this->getJson($workspace->url("/machines/{$machine->id}/jobs/{$job->id}"))->assertDontSee('hunter2');
    $this->get($workspace->url("/machines/{$machine->id}"))->assertOk()->assertDontSee('hunter2');
})->with([
    'a folder’s files' => ['file_list', ['result' => ['entries' => [['name' => 'hunter2.key']]]]],
    'a file error' => ['file_read', ['state' => 'failed', 'error' => ['message' => 'No such file: /srv/hunter2']]],
    'a query’s error' => ['database_query', ['state' => 'failed', 'error' => ['message' => 'Key (email)=(hunter2) already exists', 'output_tail' => ['hunter2']]]],
    'a repository’s files' => ['repo_inspect', ['result' => ['files' => ['hunter2.php'], 'contents' => ['.env.example' => 'PASSWORD=hunter2']]]],
    'a repository error' => ['repo_inspect', ['state' => 'failed', 'log' => ['cloning hunter2'], 'error' => ['message' => 'It failed.', 'output_tail' => ['hunter2']]]],
    'images and volumes' => ['docker_resources', ['result' => ['images' => [['tags' => ['hunter2:latest']]]]]],
    'a Docker clean-up' => ['docker_prune', ['log' => ['removed hunter2'], 'result' => ['volumes' => ['hunter2']]]],
]);

test('nobody gets another person’s files or queries, or a repository’s raw files, from the job views', function (string $kind, array $attributes) {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = Machine::factory()->for($workspace)->create();
    $job = finishedJob($machine, $kind, $attributes);
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);

    [, $key] = McpToken::issueKey($workspace, $member, 'read', ['read'], McpToken::API);
    foreach (["/api/v1/jobs/{$job->id}", "/api/v1/jobs?kind={$kind}", "/api/v1/machines/{$machine->id}"] as $path) {
        $this->withToken($key)->getJson($path)->assertOk()->assertDontSee('hunter2');
    }
    $this->flushHeaders()->actingAs($member)->getJson($workspace->url("/machines/{$machine->id}/jobs/{$job->id}"))->assertDontSee('hunter2');
})->with([
    'a folder’s files' => ['file_list', ['result' => ['entries' => [['name' => 'hunter2.key']]]]],
    'a query’s error' => ['database_query', ['state' => 'failed', 'error' => ['message' => 'Key (email)=(hunter2) already exists']]],
    'a repository’s files' => ['repo_inspect', ['result' => ['files' => ['hunter2.php'], 'contents' => ['.env.example' => 'PASSWORD=hunter2']]]],
]);

test('people who manage machines still see images, volumes and what a repository was detected as', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = Machine::factory()->for($workspace)->create();
    $docker = finishedJob($machine, 'docker_resources', ['result' => ['images' => [['tags' => ['shop:latest']]]]]);
    $repo = finishedJob($machine, 'repo_inspect', ['result' => ['commit' => 'abc123', 'detection' => ['framework' => 'Laravel'], 'files' => ['artisan']]]);

    [, $key] = McpToken::issueKey($workspace, $workspace->owner, 'read', ['read'], McpToken::API);
    $this->withToken($key)->getJson("/api/v1/jobs/{$docker->id}")->assertOk()->assertSee('shop:latest');
    $this->withToken($key)->getJson("/api/v1/jobs/{$repo->id}")->assertOk()->assertSee('Laravel')->assertSee('abc123')->assertDontSee('artisan');
});

test('a metrics token stops working once its workspace requires two-factor and its owner hasn’t set it up', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'admin']);
    [, $secret] = MetricsTokens::issue($workspace, $member, 'Grafana');
    $scrape = fn () => $this->withHeader('Authorization', "Bearer {$secret}")->get('/api/metrics');
    $scrape()->assertOk();

    $workspace->forceFill(['require_two_factor' => true])->save();
    $scrape()->assertStatus(403)->assertSee('requires two-factor sign-in', false);

    $member->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_confirmed_at' => now()])->save();
    $scrape()->assertOk();

    // A service account has nobody to scan a code: it goes by the rule for those.
    $robot = User::factory()->create();
    $robot->forceFill(['service_for_workspace_id' => $workspace->id])->save();
    $workspace->members()->attach($robot, ['role' => 'viewer']);
    [, $secret] = MetricsTokens::issue($workspace, $robot, 'Robot');
    $scrape()->assertOk();
});
