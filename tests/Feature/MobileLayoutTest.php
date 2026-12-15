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
        ->assertSee('<meta name="theme-color" content="#0e0d14" media="(prefers-color-scheme: dark)">', false)
        ->assertSee('<meta name="apple-mobile-web-app-capable" content="yes">', false);
});

test('a chosen appearance gives one theme colour to match it', function () {
    config(['serveros.mobile' => true]);
    $workspace = newDashboardWorkspace();

    $this->actingAs($workspace->owner)->withUnencryptedCookie('appearance', 'dark')->get($workspace->url().'/')
        ->assertSee('<meta name="theme-color" content="#0e0d14">', false)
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
