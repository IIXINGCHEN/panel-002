<?php

use App\Models\User;
use App\Models\Workspace;

test('the classic dashboard is the default, and anyone can swap to the new one and back', function () {
    $user = User::factory()->create();
    expect($user->dashboard_design)->toBeNull();

    $this->actingAs($user)
        ->from('/settings/appearance')
        ->put('/settings/appearance/dashboard', ['design' => 'new'])
        ->assertRedirect('/settings/appearance');

    expect($user->refresh()->dashboard_design)->toBe('new');

    $this->actingAs($user)
        ->put('/settings/appearance/dashboard', ['design' => 'classic'])
        ->assertRedirect();

    expect($user->refresh()->dashboard_design)->toBeNull();
});

test('only the known designs are accepted', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->put('/settings/appearance/dashboard', ['design' => 'retro'])
        ->assertSessionHasErrors('design');

    expect($user->refresh()->dashboard_design)->toBeNull();
});

test('guests cannot change it', function () {
    $this->put('/settings/appearance/dashboard', ['design' => 'new'])
        ->assertRedirect();
});

test('the dashboard knows which design to draw', function () {
    $user = User::factory()->create(['dashboard_design' => 'new']);
    $workspace = Workspace::factory()->create();
    $workspace->members()->attach($user, ['role' => 'owner']);

    $this->actingAs($user)
        ->get($workspace->url().'/settings/appearance')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('workspace/settings/Appearance')
            ->where('auth.user.dashboard_design', 'new'));
});

test('the new dashboard wears the website’s colours and has a boot screen, and the classic one does not', function () {
    $workspace = Workspace::factory()->create();
    $new = User::factory()->create(['dashboard_design' => 'new']);
    $classic = User::factory()->create();
    $workspace->members()->attach($new, ['role' => 'owner']);
    $workspace->members()->attach($classic, ['role' => 'member']);

    $this->actingAs($new)->get($workspace->url().'/settings/appearance')
        ->assertOk()
        ->assertSee('dash-new', false)
        ->assertSee('id="boot"', false);

    $this->actingAs($classic)->get($workspace->url().'/settings/appearance')
        ->assertOk()
        ->assertDontSee('dash-new', false)
        ->assertDontSee('id="boot"', false);
});

test('new accounts start on the new dashboard, and older ones stay on the classic one until they switch', function () {
    $older = User::factory()->create();

    $this->post(route('register.store'), [
        'name' => 'New Person',
        'email' => 'new@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    expect(User::where('email', 'new@example.com')->value('dashboard_design'))->toBe('new')
        ->and($older->refresh()->dashboard_design)->toBeNull();

    $this->actingAs($older)->put('/settings/appearance/dashboard', ['design' => 'new']);
    expect($older->refresh()->dashboard_design)->toBe('new');
});
