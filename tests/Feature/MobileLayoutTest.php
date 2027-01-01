<?php

use App\Models\Workspace;
use Inertia\Testing\AssertableInertia as Assert;

function newDashboardWorkspace(bool $admin = false): Workspace
{
    $workspace = Workspace::factory()->create();
    $workspace->owner->forceFill(['dashboard_design' => 'new', 'is_admin' => $admin])->save();

    return $workspace;
}

test('the phone layout is off unless SERVEROS_MOBILE turns it on, and the page keeps the plain viewport', function () {
    config(['serveros.mobile' => false]);
    $workspace = newDashboardWorkspace();

    $this->actingAs($workspace->owner)->get($workspace->url().'/')
        ->assertInertia(fn (Assert $page) => $page->where('mobileLayout', false))
        ->assertDontSee('viewport-fit=cover', false)
        ->assertDontSee('name="theme-color"', false)
        ->assertDontSee('apple-mobile-web-app-capable', false);
});

test('turned on, the new dashboard gets the phone layout, a viewport that reaches under the notch and the ground colour for the browser', function () {
    config(['serveros.mobile' => true]);
    $workspace = newDashboardWorkspace();

    $this->actingAs($workspace->owner)->get($workspace->url().'/')
        ->assertInertia(fn (Assert $page) => $page->where('mobileLayout', true))
        ->assertSee('width=device-width, initial-scale=1, viewport-fit=cover', false)
        ->assertSee('<meta name="theme-color" content="#0b0b18" media="(prefers-color-scheme: dark)">', false)
        ->assertSee('<meta name="apple-mobile-web-app-capable" content="yes">', false);
});

test('an iPhone is told not to zoom in on fields, and other phones can still zoom', function () {
    config(['serveros.mobile' => true]);
    $workspace = newDashboardWorkspace();
    $page = fn (string $phone) => $this->actingAs($workspace->owner)
        ->withHeader('User-Agent', $phone)->get($workspace->url().'/')->assertOk();

    $page('Mozilla/5.0 (iPhone; CPU iPhone OS 26_6 like Mac OS X) AppleWebKit/605.1.15')
        ->assertSee('viewport-fit=cover, maximum-scale=1"', false);
    $page('Mozilla/5.0 (Linux; Android 16; Pixel 10) AppleWebKit/537.36')
        ->assertDontSee('maximum-scale', false);
});

test('a chosen appearance gives one theme colour to match it', function () {
    config(['serveros.mobile' => true]);
    $workspace = newDashboardWorkspace();

    $this->actingAs($workspace->owner)->withUnencryptedCookie('appearance', 'dark')->get($workspace->url().'/')
        ->assertSee('<meta name="theme-color" content="#0b0b18">', false)
        ->assertDontSee('prefers-color-scheme: light', false);
});

test('people on the classic dashboard keep their layout when it is on', function () {
    config(['serveros.mobile' => true]);
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)->get($workspace->url().'/')
        ->assertInertia(fn (Assert $page) => $page->where('mobileLayout', false))
        ->assertDontSee('viewport-fit=cover', false);
});

test('set to staff, only the panel’s admins get it', function () {
    config(['serveros.mobile' => 'staff']);
    $admin = newDashboardWorkspace(admin: true);
    $member = newDashboardWorkspace();

    $this->actingAs($admin->owner)->get($admin->url().'/')
        ->assertInertia(fn (Assert $page) => $page->where('mobileLayout', true));
    $this->actingAs($member->owner)->get($member->url().'/')
        ->assertInertia(fn (Assert $page) => $page->where('mobileLayout', false));
});

test('signed out, the sign-in page never gets it', function () {
    config(['serveros.mobile' => true]);

    $this->get(route('login'))
        ->assertInertia(fn (Assert $page) => $page->where('mobileLayout', false))
        ->assertDontSee('viewport-fit=cover', false);
});

test('the ServerOS app always gets it, whatever SERVEROS_MOBILE says about browsers', function (mixed $setting) {
    config(['serveros.mobile' => $setting]);
    $workspace = newDashboardWorkspace();

    $this->actingAs($workspace->owner)->withHeader('User-Agent', 'Mozilla/5.0 (iPhone) AppleWebKit/605.1.15 ServerOSApp/1.0.0')
        ->get($workspace->url().'/')
        ->assertInertia(fn (Assert $page) => $page->where('mobileLayout', true)->where('nativeApp', true));
})->with([false, 'staff']);

test('All workspaces opens the list on the main domain in a browser, and on the panel itself in the app', function () {
    $workspace = newDashboardWorkspace();
    $app = ['User-Agent' => 'Mozilla/5.0 (iPhone) AppleWebKit/605.1.15 ServerOSApp/1.0.0'];
    $here = 'https://cloud.'.config('app.domain').'/workspaces';

    $this->actingAs($workspace->owner)->get($workspace->url().'/')
        ->assertInertia(fn (Assert $page) => $page->where('workspacesUrl', config('app.url').'/workspaces'));
    $this->actingAs($workspace->owner)->withHeaders($app)->get($workspace->url().'/')
        ->assertInertia(fn (Assert $page) => $page->where('workspacesUrl', $here));
    $this->actingAs($workspace->owner)->withHeaders($app)->get($here)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('workspaces/Index')->has('workspaces', 1));
});

test('deleting a workspace in the app leaves you on the panel’s own list', function () {
    $workspace = newDashboardWorkspace();

    $this->actingAs($workspace->owner)
        ->withHeaders(['User-Agent' => 'Mozilla/5.0 (iPhone) AppleWebKit/605.1.15 ServerOSApp/1.0.0', 'X-Inertia' => 'true'])
        ->delete($workspace->url('/settings/workspace'), ['confirmation' => $workspace->slug])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', 'https://cloud.'.config('app.domain').'/workspaces');

    expect($workspace->fresh())->toBeNull();
});
