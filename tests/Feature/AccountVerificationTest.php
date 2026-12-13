<?php

use App\Models\AccountEvent;
use App\Models\Activity;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\SelfHostedEntitlements;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

function selfHostedForVerifying(): void
{
    config(['serveros.edition' => 'self-hosted']);
    app()->forgetInstance(Entitlements::class);
    app()->singleton(Entitlements::class, fn () => new SelfHostedEntitlements);
    DB::table('install_identity')->where('id', 1)->update(['set_up_at' => now()]);
}

test('whoever installed a self-hosted panel sees accounts waiting on their email and can verify them', function () {
    selfHostedForVerifying();
    $this->withoutVite();
    $admin = User::factory()->create();
    $workspace = Workspace::factory()->for($admin, 'owner')->create();
    $waiting = User::factory()->unverified()->create(['email' => 'sam@example.com']);

    $this->actingAs($admin)->get($workspace->url('/settings/general'))
        ->assertInertia(fn (Assert $page) => $page->where('waitingAccounts.0.email', 'sam@example.com'));

    $this->post($workspace->url("/settings/accounts/{$waiting->id}/verify"))->assertRedirect();

    expect($waiting->fresh()->email_verified_at)->not->toBeNull()
        ->and(AccountEvent::query()->where('user_id', $waiting->id)->where('event', 'email.verified_by_admin')->exists())->toBeTrue()
        ->and(Activity::query()->where('action', 'account.verify')->sole()->subject)->toBe('sam@example.com');
});

test('nobody else can verify accounts, and nobody can on the cloud', function () {
    selfHostedForVerifying();
    User::factory()->create();
    $other = User::factory()->create();
    $workspace = Workspace::factory()->for($other, 'owner')->create();
    $waiting = User::factory()->unverified()->create();

    $this->actingAs($other)->post($workspace->url("/settings/accounts/{$waiting->id}/verify"))->assertNotFound();

    config(['serveros.edition' => 'cloud']);
    $owner = Workspace::factory()->create();
    $this->actingAs($owner->owner)->post($owner->url("/settings/accounts/{$waiting->id}/verify"))->assertNotFound();
    expect($waiting->fresh()->email_verified_at)->toBeNull();
});

test('an account can be verified from the command line', function () {
    $user = User::factory()->unverified()->create(['email' => 'Kai@Example.com']);

    $this->artisan('user:verify', ['email' => 'kai@example.com'])->assertSuccessful();
    expect($user->fresh()->email_verified_at)->not->toBeNull();

    $this->artisan('user:verify', ['email' => 'nobody@example.com'])->assertFailed();
});
