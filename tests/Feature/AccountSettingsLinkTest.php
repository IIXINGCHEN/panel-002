<?php

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

/** A page outside a workspace that shows someone else's, like a customer's page in an admin area. */
function someoneElsesPage(): string
{
    Route::middleware('web')->get('/someone-else', fn () => Inertia::render('settings/Profile', [
        'workspace' => ['id' => 99, 'name' => 'Theirs', 'slug' => 'theirs', 'url' => 'https://cloud.example.com/theirs'],
        'workspaces' => [['id' => 99, 'name' => 'Theirs', 'slug' => 'theirs']],
    ]));

    return '/someone-else';
}

test('the account settings link is your own on a page that shows someone else’s workspaces', function () {
    $user = User::factory()->create();
    $mine = Workspace::factory()->create(['owner_id' => $user->id]);

    $page = $this->actingAs($user)->get(someoneElsesPage())->assertOk();

    expect($page->inertiaProps('workspaces.0.slug'))->toBe('theirs')
        ->and($page->inertiaProps('accountSettingsUrl'))->toBe($mine->url('settings/profile'));
});

test('it opens in your pinned workspace, or the first by name', function () {
    $user = User::factory()->create();
    $first = Workspace::factory()->create(['name' => 'Alpha', 'owner_id' => $user->id]);
    $second = Workspace::factory()->create(['name' => 'Beta', 'owner_id' => $user->id]);
    $url = someoneElsesPage();

    expect($this->actingAs($user)->get($url)->inertiaProps('accountSettingsUrl'))->toBe($first->url('settings/profile'));

    $second->members()->updateExistingPivot($user->id, ['pinned_at' => now()]);

    expect($this->actingAs($user->fresh())->get($url)->inertiaProps('accountSettingsUrl'))->toBe($second->url('settings/profile'));
});

test('without a workspace it opens the account page', function () {
    expect($this->actingAs(User::factory()->create())->get(someoneElsesPage())->inertiaProps('accountSettingsUrl'))->toBe(route('profile.edit'));
});

test('it is not sent to guests or inside a workspace', function () {
    $workspace = Workspace::factory()->create();

    expect($this->get(someoneElsesPage())->inertiaProps('accountSettingsUrl'))->toBeNull()
        ->and($this->actingAs($workspace->owner)->get($workspace->url())->inertiaProps('accountSettingsUrl'))->toBeNull();
});
