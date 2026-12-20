<?php

use App\Models\AccountEvent;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Audit\AccountEventLine;
use App\Support\Mail\Unsubscribes;
use Illuminate\Support\Facades\DB;

function marketingSignUp(array $extra = []): User
{
    test()->post(route('register.store'), [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        ...$extra,
    ]);

    return User::query()->where('email', 'test@example.com')->sole();
}

test('signing up says no to ServerOS emails unless the box is ticked', function () {
    $user = marketingSignUp();

    expect($user->marketing_emails_at)->toBeNull()
        ->and(AccountEvent::query()->where('event', 'like', 'marketing_emails.%')->exists())->toBeFalse();
});

test('ticking the box at sign-up says yes, and keeps when and where in the account history', function () {
    $this->freezeTime();

    $user = marketingSignUp(['marketing_emails' => '1']);

    expect($user->marketing_emails_at?->timestamp)->toBe(now()->timestamp);
    $event = AccountEvent::query()->where('user_id', $user->id)->where('event', 'marketing_emails.on')->sole();
    expect($event->meta)->toMatchArray(['from' => 'signup']);
});

test('a self-hosted panel never asks, and ignores the field', function () {
    config(['serveros.edition' => 'self-hosted']);
    DB::table('install_identity')->where('id', 1)->update(['set_up_at' => now()]);

    $this->get(route('register'))->assertOk()
        ->assertInertia(fn ($page) => $page->component('auth/Register')->where('selfHosted', true));

    $user = marketingSignUp(['marketing_emails' => '1']);

    expect($user->marketing_emails_at)->toBeNull();
});

test('the profile shows the setting, and it turns on and off', function () {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $workspace->members()->attach($user, ['role' => 'member']);

    $this->actingAs($user)
        ->get($workspace->url().'/settings/profile')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('workspace/settings/Profile')->where('marketingEmails', false));

    $this->actingAs($user)
        ->from('/settings/profile')
        ->put('/settings/profile/marketing-emails', ['on' => true])
        ->assertRedirect('/settings/profile');
    expect($user->refresh()->marketing_emails_at)->not->toBeNull();

    $this->actingAs($user)
        ->get($workspace->url().'/settings/profile')
        ->assertInertia(fn ($page) => $page->where('marketingEmails', true));

    $this->actingAs($user)->put('/settings/profile/marketing-emails', ['on' => false])->assertRedirect();
    expect($user->refresh()->marketing_emails_at)->toBeNull()
        ->and(AccountEvent::query()->where('user_id', $user->id)->orderBy('id')->pluck('event')->all())
        ->toBe(['marketing_emails.on', 'marketing_emails.off']);
});

test('saying yes again keeps the first time they did', function () {
    $user = User::factory()->create();
    $user->forceFill(['marketing_emails_at' => now()->subMonth()])->save();
    $first = $user->marketing_emails_at;

    $this->actingAs($user)->put('/settings/profile/marketing-emails', ['on' => true])->assertRedirect();

    expect($user->refresh()->marketing_emails_at?->equalTo($first))->toBeTrue()
        ->and(AccountEvent::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

test('only on or off is accepted, and guests cannot change it', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->put('/settings/profile/marketing-emails', ['on' => 'sometimes'])
        ->assertSessionHasErrors('on');
    expect($user->refresh()->marketing_emails_at)->toBeNull();

    auth()->logout();
    $this->put('/settings/profile/marketing-emails', ['on' => true])->assertRedirect();
});

test('a self-hosted panel has no such setting', function () {
    config(['serveros.edition' => 'self-hosted']);
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $workspace->members()->attach($user, ['role' => 'member']);

    $this->actingAs($user)
        ->get($workspace->url().'/settings/profile')
        ->assertInertia(fn ($page) => $page->where('marketingEmails', null));

    $this->actingAs($user)->put('/settings/profile/marketing-emails', ['on' => true])->assertNotFound();
    expect($user->refresh()->marketing_emails_at)->toBeNull();
});

test('unsubscribing from every email ends the yes', function () {
    $user = User::factory()->create(['email' => 'Someone@Example.com']);
    $user->forceFill(['marketing_emails_at' => now()])->save();

    Unsubscribes::add('someone@example.com');

    expect($user->refresh()->marketing_emails_at)->toBeNull();
    $event = AccountEvent::query()->where('user_id', $user->id)->where('event', 'marketing_emails.off')->sole();
    expect($event->meta)->toMatchArray(['from' => 'unsubscribe']);
});

test('the account history says what changed', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->put('/settings/profile/marketing-emails', ['on' => true]);

    $event = AccountEvent::query()->where('user_id', $user->id)->sole();
    expect(AccountEventLine::text($event))->toBe('Turned on emails about ServerOS updates and offers');
});
