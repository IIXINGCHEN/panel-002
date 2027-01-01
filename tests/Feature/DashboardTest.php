<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Admin\Impersonation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page()
    {
        $response = $this->get(route('dashboard'));
        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_users_are_sent_to_their_workspace()
    {
        $workspace = Workspace::factory()->create();
        $this->actingAs($workspace->owner);

        $response = $this->get(route('dashboard'));
        $response->assertRedirect($workspace->url());
    }

    public function test_users_without_a_workspace_get_one_created()
    {
        $user = User::factory()->create(['name' => 'Alex Rivera']);
        $this->actingAs($user);

        $response = $this->get(route('dashboard'));

        $workspace = $user->defaultWorkspace();
        $this->assertNotNull($workspace);
        $this->assertSame('alex-rivera', $workspace->slug);
        $response->assertRedirect($workspace->url());
    }

    public function test_it_opens_the_workspace_you_had_open_last()
    {
        [$user, $first, $second] = $this->twoWorkspaces();

        $this->actingAs($user)->get(route('dashboard'))->assertRedirect($first->url());

        $this->get($second->url())->assertOk();
        $this->get(route('dashboard'))->assertRedirect($second->url());
        $this->get(route('dashboard', ['to' => '/machines']))->assertRedirect($second->url('/machines'));

        $this->get($first->url())->assertOk();
        $this->get(route('dashboard'))->assertRedirect($first->url());
    }

    public function test_it_follows_your_account_to_another_browser()
    {
        [$user, , $second] = $this->twoWorkspaces();
        $this->actingAs($user)->get($second->url())->assertOk();

        $this->flushSession();

        $this->actingAs($user->fresh())->get(route('dashboard'))->assertRedirect($second->url());
    }

    public function test_switching_inside_the_dashboard_counts_but_background_refreshes_do_not()
    {
        [$user, $first, $second] = $this->twoWorkspaces();
        $inertia = ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())];

        $this->actingAs($user)->get($second->url(), $inertia)->assertOk()->assertHeader('X-Inertia', 'true');
        $this->assertSame($second->id, $user->fresh()->last_workspace_id);

        $this->get($first->url(), [...$inertia, 'X-Inertia-Partial-Component' => 'workspace/Home', 'X-Inertia-Partial-Data' => 'workspaces'])->assertOk();
        $this->get($first->url(), [...$inertia, 'Purpose' => 'prefetch'])->assertOk();
        $this->assertSame($second->id, $user->fresh()->last_workspace_id);
    }

    public function test_a_workspace_you_left_or_that_is_gone_falls_back_to_your_first()
    {
        [$user, $first, $second] = $this->twoWorkspaces();
        $this->actingAs($user)->get($second->url())->assertOk();

        $second->members()->detach($user);
        $this->actingAs($user->fresh())->get(route('dashboard'))->assertRedirect($first->url());

        $second->members()->attach($user, ['role' => 'member']);
        $second->delete();
        $this->actingAs($user->fresh())->get(route('dashboard'))->assertRedirect($first->url());
    }

    public function test_staff_looking_around_as_someone_do_not_change_where_they_land()
    {
        [$user, $first, $second] = $this->twoWorkspaces();
        $this->actingAs($user)->get($first->url())->assertOk();
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();

        $this->withSession([Impersonation::KEY => $admin->id])->get($second->url())->assertOk();

        $this->assertSame($first->id, $user->fresh()->last_workspace_id);
    }

    /** @return array{User, Workspace, Workspace} */
    private function twoWorkspaces(): array
    {
        $user = User::factory()->create();
        $first = Workspace::factory()->create(['owner_id' => $user->id]);
        $second = Workspace::factory()->create();
        $second->members()->attach($user, ['role' => 'member']);

        return [$user, $first, $second];
    }
}
