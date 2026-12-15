<?php

use App\Enums\Plan;
use App\Models\Activity;
use App\Models\MarketplaceSubmission;
use App\Models\User;
use App\Models\Workspace;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(fn () => $this->withoutVite());

test('the marketplace lists every app and automation, ready to use here', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();

    $this->actingAs($workspace->owner)->get($workspace->url('/marketplace'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/Marketplace')
            ->where('canDeploy', true)
            ->where('canAutomate', true)
            ->where('apps', fn ($apps) => collect($apps)->contains('slug', 'postgres'))
            ->where('automations', fn ($automations) => collect($automations)->contains('key', 'site-down')
                && ! collect($automations)->contains('key', 'blank')
                && collect($automations)->firstWhere('key', 'site-down')['steps'][0]['kind'] === 'trigger')
            ->where('shared', [])
            ->where('submissions', []));
});

test('a viewer can browse but not deploy or share', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);

    $this->actingAs($viewer)->get($workspace->url('/marketplace'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('canDeploy', false)->where('canAutomate', false)->where('machines', []));

    $this->post($workspace->url('/marketplace/submissions'), ['kind' => 'app', 'name' => 'Nope', 'description' => str_repeat('a', 30), 'category' => 'Apps', 'source' => 'ghost:5'])
        ->assertForbidden();
});

test('sharing an app needs a real repository or image, and waits for a review', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $this->actingAs($workspace->owner);

    $this->post($workspace->url('/marketplace/submissions'), ['kind' => 'app', 'name' => 'Shop', 'description' => 'Too short', 'category' => 'Apps', 'source' => 'not a repo!'])
        ->assertSessionHasErrors(['description', 'source']);

    $this->post($workspace->url('/marketplace/submissions'), [
        'kind' => 'app', 'name' => 'Acme shop', 'description' => 'A Laravel shop with Stripe and a queue worker.',
        'category' => 'Apps', 'source' => 'https://github.com/acme/shop/',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $submission = MarketplaceSubmission::query()->sole();
    expect($submission->state)->toBe('in_review')
        ->and($submission->source)->toBe('https://github.com/acme/shop')
        ->and($submission->workspace_id)->toBe($workspace->id);
    expect(Activity::query()->where('action', 'marketplace.submit')->sole()->subject)->toBe('Acme shop');

    // Not listed for anyone until it's reviewed; the workspace sees it as its own.
    $this->get($workspace->url('/marketplace'))->assertInertia(fn (Assert $page) => $page
        ->where('shared', [])
        ->where('submissions.0.name', 'Acme shop')
        ->where('submissions.0.state', 'in_review'));
});

test('sharing an automation keeps its steps as they were, and only from this workspace', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $graph = ['nodes' => [['id' => 'a', 'kind' => 'trigger', 'title' => 'When a deploy fails']], 'edges' => []];
    $workflow = $workspace->workflows()->create(['name' => 'Fix deploys', 'graph' => $graph, 'trigger' => 'manual', 'enabled' => false]);
    $theirs = Workspace::factory()->onPlan(Plan::Pro)->create()->workflows()->create(['name' => 'Theirs', 'graph' => $graph, 'trigger' => 'manual', 'enabled' => false]);
    $this->actingAs($workspace->owner);

    $this->post($workspace->url('/marketplace/submissions'), ['kind' => 'automation', 'workflow' => $theirs->id, 'description' => 'Somebody else’s workflow, not ours.'])
        ->assertSessionHasErrors('workflow');

    $this->post($workspace->url('/marketplace/submissions'), ['kind' => 'automation', 'workflow' => $workflow->id, 'description' => 'Opens a pull request when a deploy fails.'])
        ->assertSessionHasNoErrors();

    $workflow->update(['graph' => ['nodes' => [], 'edges' => []]]);
    $submission = MarketplaceSubmission::query()->sole();
    expect($submission->name)->toBe('Fix deploys')
        ->and($submission->graph['nodes'][0]['title'])->toBe('When a deploy fails');
});

test('what’s been approved shows to every workspace', function () {
    $sharer = Workspace::factory()->onPlan(Plan::Pro)->create();
    MarketplaceSubmission::query()->create(['workspace_id' => $sharer->id, 'kind' => 'app', 'name' => 'Listed app', 'description' => 'Approved and listed for everyone.', 'category' => 'Apps', 'source' => 'ghost:5', 'state' => 'published', 'published_at' => now()]);
    MarketplaceSubmission::query()->create(['workspace_id' => $sharer->id, 'kind' => 'app', 'name' => 'Waiting app', 'description' => 'Still waiting on its review.', 'category' => 'Apps', 'source' => 'ghost:5']);

    $other = Workspace::factory()->onPlan(Plan::Pro)->create();
    $this->actingAs($other->owner)->get($other->url('/marketplace'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('shared', 1)
            ->where('shared.0.name', 'Listed app')
            ->where('shared.0.state', null)
            ->where('submissions', []));
});

test('OrangePost keeps its Cloudflare option on its catalogue entry without local deployment support', function () {
    config()->set('daemon.commands_enabled', false);
    $workspace = Workspace::factory()->create();
    $this->actingAs($workspace->owner)->get($workspace->url('/marketplace'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('machines', 0)
            ->where('apps', function ($apps) {
                $cloudflare = collect($apps)->filter(fn ($app) => $app['cloudflareUrl'] !== null);

                return $cloudflare->count() === 1
                    && $cloudflare->first()['slug'] === 'orangepost'
                    && str_ends_with($cloudflare->first()['cloudflareUrl'], '/tree/60ce0d9d5a2f8b56d92c9594efed2cffd8364480');
            }));
});
