<?php

use App\Models\User;
use App\Models\Workspace;

test('IP addresses show by default, and blurring them can be turned on and off', function () {
    $user = User::factory()->create();
    expect($user->refresh()->blur_ips)->toBeFalse();

    $this->actingAs($user)
        ->from('/settings/profile')
        ->put('/settings/profile/blur-ips', ['blur' => true])
        ->assertRedirect('/settings/profile');

    expect($user->refresh()->blur_ips)->toBeTrue();

    $this->actingAs($user)
        ->put('/settings/profile/blur-ips', ['blur' => false])
        ->assertRedirect();

    expect($user->refresh()->blur_ips)->toBeFalse();
});

test('every page knows whether to blur, so it applies in every workspace', function () {
    $user = User::factory()->create();
    $user->forceFill(['blur_ips' => true])->save();
    $workspace = Workspace::factory()->create();
    $workspace->members()->attach($user, ['role' => 'member']);

    $this->actingAs($user)
        ->get($workspace->url().'/settings/profile')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('workspace/settings/Profile')
            ->where('auth.user.blur_ips', true));
});

test('only on or off is accepted', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->put('/settings/profile/blur-ips', ['blur' => 'sometimes'])
        ->assertSessionHasErrors('blur');

    expect($user->refresh()->blur_ips)->toBeFalse();
});

test('guests cannot change it', function () {
    $this->put('/settings/profile/blur-ips', ['blur' => true])
        ->assertRedirect();
});
