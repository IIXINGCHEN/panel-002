<?php

use App\Enums\Plan;
use App\Http\Controllers\PanelHealthController;
use App\Models\Workspace;
use App\Models\WorkspaceDomain;
use App\Models\WorkspaceStatusPage;
use App\Support\Domains\CustomDomains;
use App\Support\Workspaces\Dashboard;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

// The restarting screen asks /_health, on whatever host the page is open on, with
// no session, and treats anything but a plain 200 as the panel still being away.

test('the health route answers without signing in, and never from a cache', function () {
    $response = $this->get('/_health')->assertOk()->assertJson(['ok' => true]);

    expect($response->headers->get('Cache-Control'))->toContain('no-store');
});

test('the health route answers on the panel address and on a workspace subdomain', function () {
    $workspace = Workspace::factory()->create();
    $this->get('https://'.Dashboard::host().'/_health')->assertOk();

    $this->get('http://'.$workspace->slug.'.'.config('app.domain').'/_health')->assertOk();
});

test('the health route answers for someone who is signed in, without starting a session', function () {
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)->get('/_health')->assertOk()->assertCookieMissing(config('session.cookie'));
});

test('the health route answers on a self-hosted panel and on serveros.com', function (string $edition) {
    config(['serveros.edition' => $edition]);
    DB::table('install_identity')->where('id', 1)->update(['set_up_at' => now()]);

    $this->get('/_health')->assertOk()->assertExactJson(['ok' => true]);
})->with(['self-hosted', 'cloud']);

test('the health route says 503 when the database is not answering', function () {
    DB::shouldReceive('select')->once()->andThrow(new RuntimeException('gone'));

    $this->get('/_health')->assertStatus(503)->assertJson(['ok' => false]);
});

test('a custom dashboard domain whose status page is saved at /health still answers the probe', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Business)->create(['slug' => 'acme']);
    $fleet = new WorkspaceStatusPage(['slug' => 'acme-status', 'enabled' => true, 'public' => true, 'show_uptime' => true]);
    $fleet->workspace_id = $workspace->id;
    $fleet->save();
    CustomDomains::forget();
    foreach ([[WorkspaceDomain::DASHBOARD, 'ops.acme.test', null], [WorkspaceDomain::STATUS, null, 'health']] as [$purpose, $host, $path]) {
        $workspace->domains()->create(['purpose' => $purpose, 'hostname' => $host, 'path' => $path, 'state' => 'active', 'status_page_slug' => $purpose === WorkspaceDomain::STATUS ? 'acme-status' : null]);
    }
    CustomDomains::forget();

    $this->withoutVite();

    // The status page is still served at its saved path, and the probe is not shadowed by it.
    $this->get('https://ops.acme.test/health')->assertOk()->assertInertia(fn (Assert $page) => $page->component('status/Show'));
    $this->get('https://ops.acme.test/_health')->assertOk()->assertExactJson(['ok' => true]);
});

test('a status page on its own hostname answers the probe too', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Business)->create(['slug' => 'acme']);
    $fleet = new WorkspaceStatusPage(['slug' => 'acme-status', 'enabled' => true, 'public' => true, 'show_uptime' => true]);
    $fleet->workspace_id = $workspace->id;
    $fleet->save();
    $workspace->domains()->create(['purpose' => WorkspaceDomain::STATUS, 'hostname' => 'status.acme.test', 'state' => 'active', 'status_page_slug' => 'acme-status']);
    CustomDomains::forget();

    $this->withoutVite();
    $this->get('https://status.acme.test/')->assertOk();
    $this->get('https://status.acme.test/_health')->assertOk()->assertExactJson(['ok' => true]);
});

test('a HEAD probe is answered on custom hostnames too, for uptime checks', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Business)->create(['slug' => 'acme']);
    $fleet = new WorkspaceStatusPage(['slug' => 'acme-status', 'enabled' => true, 'public' => true, 'show_uptime' => true]);
    $fleet->workspace_id = $workspace->id;
    $fleet->save();
    foreach ([[WorkspaceDomain::DASHBOARD, 'ops.acme.test', null], [WorkspaceDomain::STATUS, 'status.acme.test', 'acme-status']] as [$purpose, $host, $page]) {
        $workspace->domains()->create(['purpose' => $purpose, 'hostname' => $host, 'state' => 'active', 'status_page_slug' => $page]);
    }
    CustomDomains::forget();

    $this->withoutVite();
    foreach (['ops.acme.test', 'status.acme.test', Dashboard::host()] as $host) {
        $this->call('HEAD', 'https://'.$host.'/_health')->assertOk();
    }
});

test('the probe path cannot be saved as a status page path', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Business)->create(['slug' => 'acme']);

    $this->actingAs($workspace->owner)
        ->post(Dashboard::url('acme', '/settings/domains'), ['purpose' => WorkspaceDomain::STATUS, 'path' => PanelHealthController::PATH])
        ->assertSessionHasErrors(['path' => 'Use a short path of letters, numbers and dashes, like status, that the dashboard doesn’t use.']);

    expect($workspace->domains()->count())->toBe(0);
});
