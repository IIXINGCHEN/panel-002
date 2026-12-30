<?php

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\Str;

test('anyone can swap between the new dashboard and Classic, and an older account can go back to the original', function () {
    $user = User::factory()->create();
    expect($user->dashboard_design)->toBeNull();

    foreach (['new' => 'new', 'classic' => 'classic', 'original' => null] as $design => $stored) {
        $this->actingAs($user)
            ->from('/settings/appearance')
            ->put('/settings/appearance/dashboard', ['design' => $design])
            ->assertRedirect('/settings/appearance');

        expect($user->refresh()->dashboard_design)->toBe($stored);
    }
});

/** A public folder holding the panel's build and, unless told otherwise, the frozen Classic one. */
function publicFolderWithBuilds(bool $classic = true): void
{
    $public = storage_path('framework/testing/public-'.Str::random(8));
    foreach ($classic ? ['build', 'build-classic'] : ['build'] as $build) {
        File::ensureDirectoryExists("{$public}/{$build}");
        File::put("{$public}/{$build}/manifest.json", json_encode(collect([
            'resources/css/app.css', 'resources/js/app.ts', 'resources/js/pages/workspace/settings/Appearance.vue',
        ])->mapWithKeys(fn (string $src) => [$src => ['file' => 'assets/'.md5($src).'.js', 'src' => $src, 'isEntry' => true]])));
        File::put("{$public}/{$build}/fonts-manifest.json", json_encode(['version' => 1, 'style' => ['inline' => '', 'familyStyles' => [], 'variables' => []], 'families' => array_fill_keys(['instrument-sans', 'mona-sans', 'geist', 'geist-mono', 'spline-sans', 'spline-sans-mono', 'cabin', 'inter', 'schibsted-grotesk'], []), 'preloads' => []]));
    }
    app()->usePublicPath($public);
    test()->publicFolder = $public;
    test()->withVite();
    Vite::useHotFile("{$public}/hot");
}

afterEach(fn () => isset($this->publicFolder) ? File::deleteDirectory($this->publicFolder) : null);

test('Classic loads its own frozen build, and the new and original dashboards the panel’s', function (?string $design, bool $frozen) {
    publicFolderWithBuilds();
    $workspace = Workspace::factory()->create();
    $user = User::factory()->create(['dashboard_design' => $design]);
    $workspace->members()->attach($user, ['role' => 'owner']);

    $page = $this->actingAs($user)->get($workspace->url().'/settings/appearance')->assertOk();

    expect(str_contains($page->getContent(), '/build-classic/assets/'))->toBe($frozen)
        ->and(str_contains($page->getContent(), '/build/assets/'))->toBe(! $frozen);
})->with([['classic', true], ['new', false], [null, false]]);

test('swapping to Classic reloads a page that was open on the new dashboard', function () {
    publicFolderWithBuilds();
    $workspace = Workspace::factory()->create();
    $user = User::factory()->create(['dashboard_design' => 'new']);
    $workspace->members()->attach($user, ['role' => 'owner']);
    $url = $workspace->url().'/settings/appearance';
    $open = ['X-Inertia' => 'true', 'X-Inertia-Version' => hash_file('xxh128', public_path('build/manifest.json'))];

    $this->actingAs($user)->get($url, $open)->assertOk();

    $user->forceFill(['dashboard_design' => 'classic'])->save();
    $this->actingAs($user)->get($url, $open)->assertStatus(409)->assertHeader('X-Inertia-Location', $url);
});

test('an install without the frozen build shows the new dashboard to someone on Classic', function () {
    publicFolderWithBuilds(classic: false);
    $workspace = Workspace::factory()->create();
    $user = User::factory()->create(['dashboard_design' => 'classic']);
    $workspace->members()->attach($user, ['role' => 'owner']);

    $this->actingAs($user)->get($workspace->url().'/settings/appearance')
        ->assertOk()
        ->assertSee('dash-new', false)
        ->assertSee('/build/assets/', false);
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

test('the new dashboard wears the website’s colours and has a boot screen, and the original one does not', function () {
    $workspace = Workspace::factory()->create();
    $new = User::factory()->create(['dashboard_design' => 'new']);
    $original = User::factory()->create();
    $workspace->members()->attach($new, ['role' => 'owner']);
    $workspace->members()->attach($original, ['role' => 'member']);

    $this->actingAs($new)->get($workspace->url().'/settings/appearance')
        ->assertOk()
        ->assertSee('dash-new', false)
        ->assertSee('id="boot"', false);

    $this->actingAs($original)->get($workspace->url().'/settings/appearance')
        ->assertOk()
        ->assertDontSee('dash-new', false)
        ->assertDontSee('id="boot"', false);
});

test('new accounts start on the new dashboard, and older ones stay on the original until they switch', function () {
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

test('Classic is only offered where its build is installed', function (bool $installed) {
    publicFolderWithBuilds(classic: $installed);
    $workspace = Workspace::factory()->create();
    $user = User::factory()->create(['dashboard_design' => 'new']);
    $workspace->members()->attach($user, ['role' => 'owner']);

    $this->actingAs($user)->get($workspace->url().'/settings/appearance')
        ->assertInertia(fn ($page) => $page->where('classicAvailable', $installed));
})->with([true, false]);

test('moving everyone to the new dashboard leaves other choices alone, tells them and lets them go back', function () {
    $older = User::factory()->create();
    $classic = User::factory()->create(['dashboard_design' => 'classic']);

    $this->artisan('dashboard:move-to-new', ['--dry-run' => true])->expectsOutput('1 would move.')->assertSuccessful();
    expect($older->refresh()->dashboard_design)->toBeNull();

    $this->artisan('dashboard:move-to-new')->expectsOutput('Moved 1.')->assertSuccessful();
    expect($older->refresh()->dashboard_design)->toBe('new')
        ->and($older->moved_to_new_dashboard_at)->not->toBeNull()
        ->and($classic->refresh()->dashboard_design)->toBe('classic')
        ->and($classic->moved_to_new_dashboard_at)->toBeNull();

    // Someone who goes back stays there if it runs again.
    $this->actingAs($older)->put('/settings/appearance/dashboard', ['design' => 'original']);
    $this->artisan('dashboard:move-to-new')->expectsOutput('Moved 0.')->assertSuccessful();
    expect($older->refresh()->dashboard_design)->toBeNull();
});
