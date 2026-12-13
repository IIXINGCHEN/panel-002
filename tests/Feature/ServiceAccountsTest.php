<?php

use App\Enums\Plan;
use App\Models\Activity;
use App\Models\McpToken;
use App\Models\User;
use App\Models\Workspace;
use Inertia\Testing\AssertableInertia as Assert;

test('a service account is a member that isn’t a person: no email to verify, its own keys, its own name', function () {
    $this->withoutVite();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create(['require_two_factor' => true]);
    $workspace->owner->forceFill(['two_factor_secret' => 'x', 'two_factor_confirmed_at' => now()])->save();
    $this->actingAs($workspace->owner);

    $this->post($workspace->url('/settings/service-accounts'), ['name' => 'GitHub Actions', 'role' => 'member'])->assertRedirect();

    $account = User::query()->whereNotNull('service_for_workspace_id')->sole();
    expect($account->isServiceAccount())->toBeTrue()
        ->and($account->email_verified_at)->not->toBeNull()
        ->and($account->email)->toEndWith('@service.invalid')
        ->and($workspace->roleOf($account)?->value)->toBe('member');

    $this->get($workspace->url('/settings/members'))->assertInertia(fn (Assert $page) => $page
        ->where('serviceAccounts.0.name', 'GitHub Actions')
        ->where('members', fn ($members) => collect($members)->doesntContain('id', $account->id)));

    $secret = $this->postJson($workspace->url("/settings/service-accounts/{$account->id}/keys"), ['name' => 'CI', 'access' => 'write'])
        ->assertCreated()->json('secret');

    // The workspace asks everyone for two-factor; a service account never signs in, so its key still works.
    $this->withToken($secret)->postJson('/api/v1/tags', ['name' => 'from ci'])->assertSuccessful();
    $entry = Activity::query()->where('action', 'tag.create')->sole();
    expect($entry->actor_name)->toBe('GitHub Actions')->and($entry->actor_email)->toBeNull();
});

test('service account keys can’t run commands, and only managers make them', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $this->actingAs($workspace->owner)->post($workspace->url('/settings/service-accounts'), ['name' => 'Bot', 'role' => 'viewer']);
    $account = User::query()->whereNotNull('service_for_workspace_id')->sole();

    $this->postJson($workspace->url("/settings/service-accounts/{$account->id}/keys"), ['name' => 'CI', 'access' => 'commands'])
        ->assertUnprocessable();

    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'member']);
    $this->actingAs($member)->post($workspace->url('/settings/service-accounts'), ['name' => 'Mine', 'role' => 'viewer'])->assertForbidden();
    $this->postJson($workspace->url("/settings/service-accounts/{$account->id}/keys"), ['name' => 'CI', 'access' => 'read'])->assertForbidden();
});

test('removing a service account revokes its keys, and another workspace’s can’t be touched', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $this->actingAs($workspace->owner)->post($workspace->url('/settings/service-accounts'), ['name' => 'Deployer', 'role' => 'admin']);
    $account = User::query()->whereNotNull('service_for_workspace_id')->sole();
    [, $secret] = McpToken::issueKey($workspace, $account, 'CI', ['read'], McpToken::API);

    $other = Workspace::factory()->onPlan(Plan::Pro)->create();
    $this->actingAs($other->owner)->delete($other->url("/settings/service-accounts/{$account->id}"))->assertNotFound();

    $this->actingAs($workspace->owner)->delete($workspace->url("/settings/service-accounts/{$account->id}"))->assertRedirect();
    expect(User::query()->find($account->id))->toBeNull()
        ->and(Activity::query()->where('action', 'member.service_remove')->sole()->subject)->toBe('Deployer');
    $this->withToken($secret)->getJson('/api/v1/tags')->assertUnauthorized();
});

test('a workspace’s service accounts go with it', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $this->actingAs($workspace->owner)->post($workspace->url('/settings/service-accounts'), ['name' => 'Bot', 'role' => 'viewer']);
    expect(User::query()->whereNotNull('service_for_workspace_id')->count())->toBe(1);

    $workspace->delete();

    expect(User::query()->whereNotNull('service_for_workspace_id')->count())->toBe(0);
});
