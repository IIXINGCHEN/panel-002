<?php

use App\Actions\Machines\MoveMachines;
use App\Enums\Plan;
use App\Jobs\ApplyMachinePolicy;
use App\Mcp\McpContext;
use App\Mcp\Scopes;
use App\Mcp\Tools\Tag\ListTags;
use App\Models\Activity;
use App\Models\DaemonEnrolment;
use App\Models\Machine;
use App\Models\McpToken;
use App\Models\Project;
use App\Models\Tag;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceStatusPage;
use App\Support\Activity\ActivityLine;
use App\Support\Machines\MachinePolicies;
use App\Support\Tags\Tags;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

function tagsUrl(Workspace $workspace, string $path = ''): string
{
    return $workspace->url().'/tags'.$path;
}

function aTag(Workspace $workspace, string $name, string $color = 'gray'): Tag
{
    return Tag::query()->forceCreate(['workspace_id' => $workspace->id, 'name' => $name, 'key' => mb_strtolower($name), 'color' => $color]);
}

function aProject(Workspace $workspace, string $name): Project
{
    return Project::query()->forceCreate(['workspace_id' => $workspace->id, 'name' => $name]);
}

function tagNames(Machine|Project $model): array
{
    return $model->fresh()->tags->pluck('name')->all();
}

function tagsViewer(Workspace $workspace): User
{
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);

    return $viewer;
}

function tagsCsr(): string
{
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1', 'private_key_bits' => 384]);
    $csr = openssl_csr_new(['commonName' => 'pending'], $key);
    openssl_csr_export($csr, $pem);

    return $pem;
}

/** @return list<int> machine ids an ApplyMachinePolicy job was pushed for, in order */
function policyPushes(): array
{
    return array_values(Queue::pushed(ApplyMachinePolicy::class)->map(fn (ApplyMachinePolicy $job) => $job->machineId)->all());
}

test('tags are created, renamed, recoloured and deleted from settings', function () {
    $workspace = Workspace::factory()->create();
    $owner = $workspace->owner;

    $this->actingAs($owner)->post(tagsUrl($workspace), ['name' => '  team:web ', 'color' => 'blue', 'description' => 'The web team'])->assertSessionHasNoErrors();
    $tag = Tag::query()->sole();
    expect($tag)->name->toBe('team:web')->key->toBe('team:web')->color->toBe('blue')->description->toBe('The web team')
        ->and($tag->scope())->toBe('team');

    $this->actingAs($owner)->post(tagsUrl($workspace), ['name' => 'TEAM:WEB'])->assertSessionHasErrors('name');
    $this->actingAs($owner)->post(tagsUrl($workspace), ['name' => 'a,b'])->assertSessionHasErrors('name');
    $this->actingAs($owner)->post(tagsUrl($workspace), ['name' => str_repeat('x', 101)])->assertSessionHasErrors('name');
    $this->actingAs($owner)->post(tagsUrl($workspace), ['name' => 'Legacy'])->assertSessionHasNoErrors();
    $legacy = Tag::query()->where('key', 'legacy')->sole();
    expect($legacy->color)->toBe(Tags::colorFor('Legacy'));

    $this->actingAs($owner)->patch(tagsUrl($workspace, '/'.$tag->id), ['name' => 'Team:Frontend'])->assertSessionHasNoErrors();
    expect($tag->fresh())->name->toBe('Team:Frontend')->key->toBe('team:frontend');

    $this->actingAs($owner)->patch(tagsUrl($workspace, '/'.$tag->id), ['name' => 'LEGACY'])->assertSessionHasErrors('name');
    expect($tag->fresh()->name)->toBe('Team:Frontend');

    $this->actingAs($owner)->patch(tagsUrl($workspace, '/'.$tag->id), ['name' => 'team:frontend'])->assertSessionHasNoErrors();
    expect($tag->fresh()->name)->toBe('team:frontend');

    $this->actingAs($owner)->patch(tagsUrl($workspace, '/'.$tag->id), ['color' => 'green'])->assertSessionHasNoErrors();
    $this->actingAs($owner)->patch(tagsUrl($workspace, '/'.$tag->id), ['color' => 'neon'])->assertSessionHasErrors('color');
    expect($tag->fresh()->color)->toBe('green');

    $this->actingAs($owner)->delete(tagsUrl($workspace, '/'.$legacy->id))->assertSessionHasNoErrors();
    expect(Tag::query()->pluck('name')->all())->toBe(['team:frontend']);

    expect(Activity::query()->orderBy('id')->get()->map(fn (Activity $a) => ActivityLine::sentence($a))->all())->toBe([
        "{$owner->name} created the tag team:web",
        "{$owner->name} created the tag Legacy",
        "{$owner->name} renamed a tag to Team:Frontend (was team:web)",
        "{$owner->name} renamed a tag to team:frontend (was Team:Frontend)",
        "{$owner->name} changed the tag team:frontend",
        "{$owner->name} deleted the tag Legacy",
    ]);
});

test('viewers cannot change tags, and another workspace’s tags are not found', function () {
    $workspace = Workspace::factory()->create();
    $mine = aTag($workspace, 'Mine');
    $machine = Machine::factory()->for($workspace)->create();
    $other = Workspace::factory()->create();
    $theirs = aTag($other, 'Theirs');
    $viewer = tagsViewer($workspace);

    $this->actingAs($viewer)->get($workspace->url().'/settings/tags')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('canManage', false));
    $this->actingAs($viewer)->post(tagsUrl($workspace), ['name' => 'X'])->assertForbidden();
    $this->actingAs($viewer)->patch(tagsUrl($workspace, '/'.$mine->id), ['name' => 'X'])->assertForbidden();
    $this->actingAs($viewer)->post(tagsUrl($workspace, '/'.$mine->id.'/merge'), ['into' => $mine->id])->assertForbidden();
    $this->actingAs($viewer)->delete(tagsUrl($workspace, '/'.$mine->id))->assertForbidden();
    $this->actingAs($viewer)->post(tagsUrl($workspace, '/assign'), ['type' => 'machine', 'ids' => [$machine->id], 'add' => ['X']])->assertForbidden();

    $owner = $workspace->owner;
    $this->actingAs($owner)->patch(tagsUrl($workspace, '/'.$theirs->id), ['name' => 'Stolen'])->assertNotFound();
    $this->actingAs($owner)->post(tagsUrl($workspace, '/'.$theirs->id.'/merge'), ['into' => $mine->id])->assertNotFound();
    $this->actingAs($owner)->post(tagsUrl($workspace, '/'.$mine->id.'/merge'), ['into' => $theirs->id])->assertSessionHasErrors('into');
    $this->actingAs($owner)->delete(tagsUrl($workspace, '/'.$theirs->id))->assertNotFound();
    expect($theirs->fresh()->name)->toBe('Theirs')
        ->and(Tag::query()->count())->toBe(2)
        ->and(Activity::query()->count())->toBe(0);
});

test('the tags settings page lists the workspace’s tags with how many machines and projects carry each', function () {
    $workspace = Workspace::factory()->create();
    [$a, $b] = Machine::factory()->count(2)->for($workspace)->create();
    $shop = aProject($workspace, 'Shop');
    $web = aTag($workspace, 'team:web', 'blue');
    $idle = aTag($workspace, 'Idle');
    $web->machines()->attach([$a->id, $b->id]);
    $web->projects()->attach($shop);
    aTag(Workspace::factory()->create(), 'Elsewhere');

    $this->actingAs($workspace->owner)->get($workspace->url().'/settings/tags')->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/settings/Tags')
            ->where('canManage', true)
            ->where('colors', Tags::COLORS)
            ->where('tags', [
                ['id' => $idle->id, 'name' => 'Idle', 'color' => 'gray', 'description' => null, 'scope' => null, 'machines' => 0, 'projects' => 0],
                ['id' => $web->id, 'name' => 'team:web', 'color' => 'blue', 'description' => null, 'scope' => 'team', 'machines' => 2, 'projects' => 1],
            ]));
});

test('listing tags uses a fixed number of queries and preserves counts and members', function (bool $withMembers) {
    $workspace = Workspace::factory()->create();
    $web = Machine::factory()->for($workspace)->create(['name' => 'web']);
    $db = Machine::factory()->for($workspace)->create(['name' => 'db']);
    $shop = aProject($workspace, 'Shop');
    $blog = aProject($workspace, 'Blog');
    $tag = aTag($workspace, 'team:infra');
    aTag($workspace, 'Empty');
    aTag(Workspace::factory()->create(), 'Elsewhere');
    $tag->machines()->attach([$web->id, $db->id]);
    $tag->projects()->attach([$shop->id, $blog->id]);
    $context = new McpContext($workspace, $workspace->owner);
    $context->url(); // looks up the workspace's domain once, before the queries are counted

    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $listed = (new ListTags)->handle($context, ['with_members' => $withMembers]);
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
    }

    expect($queries)->toHaveCount($withMembers ? 3 : 1)
        ->and(collect($listed['tags'])->pluck('name')->all())->toBe(['Empty', 'team:infra'])
        ->and($listed['tags'][0])->toMatchArray(['machineCount' => 0, 'projectCount' => 0])
        ->and($listed['tags'][1])->toMatchArray(['machineCount' => 2, 'projectCount' => 2]);

    if ($withMembers) {
        expect($listed['tags'][0]['machines'])->toBe([])
            ->and($listed['tags'][0]['projects'])->toBe([])
            ->and($listed['tags'][1]['machines'])->toBe([
                ['id' => $db->id, 'name' => 'db'],
                ['id' => $web->id, 'name' => 'web'],
            ])
            ->and($listed['tags'][1]['projects'])->toBe([
                ['id' => $blog->uid, 'name' => 'Blog'],
                ['id' => $shop->uid, 'name' => 'Shop'],
            ]);
    } else {
        expect($listed['tags'][0])->not->toHaveKeys(['machines', 'projects'])
            ->and($listed['tags'][1])->not->toHaveKeys(['machines', 'projects']);
    }
})->with([false, true]);

test('machines and projects are tagged a few at a time or all at once', function () {
    $workspace = Workspace::factory()->create();
    [$a, $b] = Machine::factory()->count(2)->for($workspace)->create();
    $shop = aProject($workspace, 'Shop');
    $infra = aTag($workspace, 'team:infra');
    $owner = $workspace->owner;

    $this->actingAs($owner)->post(tagsUrl($workspace, '/assign'), ['type' => 'machine', 'ids' => [$a->id, $b->id], 'add' => [$infra->id, 'EU']])->assertSessionHasNoErrors();
    $eu = Tag::query()->where('key', 'eu')->sole();
    expect(tagNames($a))->toBe(['EU', 'team:infra'])
        ->and(tagNames($b))->toBe(['EU', 'team:infra']);

    // A scoped tag takes the place of the one in its scope.
    $this->actingAs($owner)->post(tagsUrl($workspace, '/assign'), ['type' => 'machine', 'ids' => [$a->id], 'add' => ['Team:Web']])->assertSessionHasNoErrors();
    expect(tagNames($a))->toBe(['EU', 'Team:Web'])
        ->and(tagNames($b))->toBe(['EU', 'team:infra']);

    $this->actingAs($owner)->post(tagsUrl($workspace, '/assign'), ['type' => 'machine', 'ids' => [$a->id, $b->id], 'remove' => ['eu']])->assertSessionHasNoErrors();
    expect(tagNames($a))->toBe(['Team:Web'])
        ->and(tagNames($b))->toBe(['team:infra']);

    $this->actingAs($owner)->post(tagsUrl($workspace, '/assign'), ['type' => 'machine', 'ids' => [$b->id], 'set' => [$eu->id, 'Critical']])->assertSessionHasNoErrors();
    expect(tagNames($b))->toBe(['Critical', 'EU']);

    $this->actingAs($owner)->post(tagsUrl($workspace, '/assign'), ['type' => 'machine', 'ids' => [$b->id], 'set' => []])->assertSessionHasNoErrors();
    expect(tagNames($b))->toBe([]);

    $this->actingAs($owner)->post(tagsUrl($workspace, '/assign'), ['type' => 'project', 'ids' => [$shop->id], 'add' => ['EU', 'team:infra']])->assertSessionHasNoErrors();
    expect(tagNames($shop))->toBe(['EU', 'team:infra']);
    $this->actingAs($owner)->post(tagsUrl($workspace, '/assign'), ['type' => 'project', 'ids' => [$shop->id], 'add' => ['team:web'], 'remove' => [$eu->id]])->assertSessionHasNoErrors();
    expect(tagNames($shop))->toBe(['Team:Web']);

    $assigned = Activity::query()->where('action', 'tags.assign')->orderBy('id')->get();
    expect($assigned)->toHaveCount(7)
        ->and(ActivityLine::sentence($assigned[0]))->toBe("{$owner->name} changed the tags of 2 machines")
        ->and($assigned[0]->meta)->toMatchArray(['type' => 'machine', 'count' => 2, 'added' => 'team:infra, EU'])
        ->and(ActivityLine::sentence($assigned[6]))->toBe("{$owner->name} changed the tags of 1 project");

    // Nothing to change records nothing.
    $this->actingAs($owner)->post(tagsUrl($workspace, '/assign'), ['type' => 'project', 'ids' => [$shop->id], 'add' => ['team:web']])->assertSessionHasNoErrors();
    expect(Activity::query()->where('action', 'tags.assign')->count())->toBe(7);
});

test('tagging refuses two tags of one scope, other workspaces’ machines and tags, and too many tags', function () {
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();
    $theirMachine = Machine::factory()->create();
    $theirProject = aProject($theirMachine->workspace, 'Theirs');
    $theirTag = aTag($theirMachine->workspace, 'Theirs');
    $owner = $workspace->owner;

    $this->actingAs($owner)->post(tagsUrl($workspace, '/assign'), ['type' => 'machine', 'ids' => [$machine->id], 'set' => ['team:web', 'Team:Infra']])
        ->assertSessionHasErrors('set');
    $this->actingAs($owner)->postJson(tagsUrl($workspace, '/assign'), ['type' => 'machine', 'ids' => [$machine->id], 'add' => ['team:web', 'team:infra']])
        ->assertUnprocessable()->assertJsonValidationErrors('add');
    expect(tagNames($machine))->toBe([]);

    $this->actingAs($owner)->post(tagsUrl($workspace, '/assign'), ['type' => 'machine', 'ids' => [$machine->id, $theirMachine->id], 'add' => ['X']])->assertNotFound();
    $this->actingAs($owner)->post(tagsUrl($workspace, '/assign'), ['type' => 'project', 'ids' => [$theirProject->id], 'add' => ['X']])->assertNotFound();
    $this->actingAs($owner)->post(tagsUrl($workspace, '/assign'), ['type' => 'machine', 'ids' => [$machine->id], 'add' => [$theirTag->id]])->assertSessionHasErrors('add');
    $this->actingAs($owner)->post(tagsUrl($workspace, '/assign'), ['type' => 'machine', 'ids' => [$machine->id], 'remove' => ['Nope']])->assertSessionHasErrors('remove');
    $this->actingAs($owner)->post(tagsUrl($workspace, '/assign'), ['type' => 'server', 'ids' => [$machine->id], 'add' => ['X']])->assertSessionHasErrors('type');

    $this->actingAs($owner)->post(tagsUrl($workspace, '/assign'), ['type' => 'machine', 'ids' => [$machine->id], 'add' => array_map(fn ($i) => "t{$i}", range(1, 30))])->assertSessionHasNoErrors();
    $this->actingAs($owner)->post(tagsUrl($workspace, '/assign'), ['type' => 'machine', 'ids' => [$machine->id], 'add' => ['one-more']])->assertSessionHasErrors('tags');
    expect($workspace->tags()->where('key', 'one-more')->exists())->toBeFalse('a refused tag isn’t left behind')
        ->and($machine->fresh()->tags)->toHaveCount(30)
        ->and($theirMachine->fresh()->tags)->toHaveCount(0);
});

test('a refused tagging leaves no new tags behind', function () {
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();

    $this->actingAs($workspace->owner)->post(tagsUrl($workspace, '/assign'), ['type' => 'machine', 'ids' => [$machine->id], 'set' => ['team:web', 'team:infra']])
        ->assertSessionHasErrors('set');
    $this->actingAs($workspace->owner)->postJson($workspace->url().'/machines/connect', ['tags' => ['env:prod', 'env:staging']])
        ->assertUnprocessable()->assertJsonValidationErrors('tags');

    expect(Tag::query()->count())->toBe(0)
        ->and(DaemonEnrolment::query()->count())->toBe(0);
});

test('tagging a machine moves it to the policy with a rule for that tag, and the first policy in order wins', function () {
    Queue::fake([ApplyMachinePolicy::class]);
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    [$a, $b] = Machine::factory()->count(2)->for($workspace)->create();
    $gpu = aTag($workspace, 'gpu');
    $edge = aTag($workspace, 'edge');
    $default = MachinePolicies::defaultFor($workspace);
    $gpuPolicy = $workspace->machinePolicies()->create(['name' => 'GPU', 'logs' => false, 'position' => 1, 'applies_to' => [['field' => 'tag', 'value' => (string) $gpu->id]]]);
    $edgePolicy = $workspace->machinePolicies()->create(['name' => 'Edge', 'discovery' => false, 'position' => 2, 'applies_to' => [['field' => 'tag', 'value' => (string) $edge->id]]]);
    $owner = $workspace->owner;

    expect(MachinePolicies::resolve($a)['policy']->id)->toBe($default->id);

    $this->actingAs($owner)->post(tagsUrl($workspace, '/assign'), ['type' => 'machine', 'ids' => [$a->id], 'add' => ['gpu']])->assertSessionHasNoErrors();
    expect(MachinePolicies::resolve($a->fresh()))->toMatchArray(['policy' => $gpuPolicy->fresh(), 'from' => 'rule'])
        ->and(MachinePolicies::resolve($b->fresh())['from'])->toBe('default')
        ->and(policyPushes())->toBe([$a->id]);

    // Already on GPU: a second matching tag doesn't change its policy, so nothing is sent.
    $this->actingAs($owner)->post(tagsUrl($workspace, '/assign'), ['type' => 'machine', 'ids' => [$a->id, $b->id], 'add' => ['edge']])->assertSessionHasNoErrors();
    expect(MachinePolicies::for($a->fresh())->id)->toBe($gpuPolicy->id)
        ->and(MachinePolicies::for($b->fresh())->id)->toBe($edgePolicy->id)
        ->and(policyPushes())->toBe([$a->id, $b->id]);

    $this->actingAs($owner)->post($workspace->url().'/settings/machine-policies/order', ['policies' => [$edgePolicy->id, $gpuPolicy->id]])->assertSessionHasNoErrors();
    expect(MachinePolicies::for($a->fresh())->id)->toBe($edgePolicy->id)
        ->and($edgePolicy->fresh()->position)->toBeLessThan($gpuPolicy->fresh()->position)
        ->and(policyPushes())->toBe([$a->id, $b->id, $a->id])
        ->and(ActivityLine::sentence(Activity::query()->where('action', 'machine_policy.reorder')->sole()))->toBe("{$owner->name} changed which machine policy comes first");

    // The same order again changes nothing.
    $this->actingAs($owner)->post($workspace->url().'/settings/machine-policies/order', ['policies' => [$edgePolicy->id, $gpuPolicy->id]])->assertSessionHasNoErrors();
    expect(Activity::query()->where('action', 'machine_policy.reorder')->count())->toBe(1);

    // A machine's own pick still wins.
    $a->forceFill(['machine_policy_id' => $gpuPolicy->id])->save();
    expect(MachinePolicies::resolve($a->fresh()))->toMatchArray(['policy' => $gpuPolicy->fresh(), 'from' => 'machine']);

    $this->actingAs($owner)->post(tagsUrl($workspace, '/assign'), ['type' => 'machine', 'ids' => [$b->id], 'remove' => [$edge->id]])->assertSessionHasNoErrors();
    expect(MachinePolicies::for($b->fresh())->id)->toBe($default->id)
        ->and(policyPushes())->toBe([$a->id, $b->id, $a->id, $b->id]);

    $other = Workspace::factory()->create()->machinePolicies()->create(['name' => 'Theirs']);
    $this->actingAs($owner)->post($workspace->url().'/settings/machine-policies/order', ['policies' => [$other->id]])->assertSessionHasErrors('policies.0');
    $this->actingAs(tagsViewer($workspace))->post($workspace->url().'/settings/machine-policies/order', ['policies' => [$gpuPolicy->id]])->assertForbidden();
});

test('a policy rule can name its tag, and keeps it by id', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Business)->create();
    $gpu = aTag($workspace, 'gpu');
    $default = MachinePolicies::defaultFor($workspace);
    $url = $workspace->url().'/settings/machine-policies';

    $this->actingAs($workspace->owner)->post($url, ['name' => 'GPU', ...$default->settings(), 'applies_to' => [['field' => 'tag', 'value' => 'nope']]])
        ->assertSessionHasErrors('applies_to');
    $this->actingAs($workspace->owner)->post($url, ['name' => 'GPU', ...$default->settings(), 'applies_to' => [['field' => 'tag', 'value' => 'GPU'], ['field' => 'tag', 'value' => (string) $gpu->id]]])
        ->assertSessionHasNoErrors();
    $policy = $workspace->machinePolicies()->where('name', 'GPU')->sole();
    expect($policy->applies_to)->toBe([['field' => 'tag', 'value' => (string) $gpu->id]])
        ->and($policy->position)->toBeGreaterThan($default->fresh()->position);

    $this->actingAs($workspace->owner)->get($url)->assertInertia(fn (Assert $page) => $page
        ->where('tags.0.name', 'gpu')
        ->where('policies.1.appliesTo', [['field' => 'tag', 'value' => (string) $gpu->id]]));

    $machine = Machine::factory()->for($workspace)->create();
    $machine->tags()->attach($gpu);
    $this->actingAs($workspace->owner)->get($workspace->url().'/machines/'.$machine->id.'/settings')
        ->assertInertia(fn (Assert $page) => $page
            ->where('policy.from', 'rule')
            ->where('policy.rule', ['field' => 'tag', 'value' => 'gpu']));
});

test('saving a machine’s tags on its settings page sends a changed policy once', function () {
    Queue::fake([ApplyMachinePolicy::class]);
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $gpu = aTag($workspace, 'gpu');
    $workspace->machinePolicies()->create(['name' => 'GPU', 'applies_to' => [['field' => 'tag', 'value' => (string) $gpu->id]]]);

    $this->actingAs($workspace->owner)->patch($workspace->url().'/machines/'.$machine->id, [
        'name' => 'web-1', 'environment' => 'production', 'tags' => ['gpu', 'team:web'],
    ])->assertSessionHasNoErrors();

    expect(tagNames($machine))->toBe(['gpu', 'team:web'])
        ->and(policyPushes())->toBe([$machine->id]);
});

test('merging a tag moves its machines, projects, policy rules, status pages and join commands to the other', function () {
    Queue::fake([ApplyMachinePolicy::class]);
    $workspace = Workspace::factory()->onPlan(Plan::Business)->create();
    [$a, $b, $c] = Machine::factory()->count(3)->for($workspace)->create();
    $shop = aProject($workspace, 'Shop');
    $old = aTag($workspace, 'frontend');
    $into = aTag($workspace, 'web');
    $other = aTag($workspace, 'db');
    $a->tags()->attach($old);
    $b->tags()->attach([$old->id, $into->id]);
    $c->tags()->attach($into);
    $shop->tags()->attach($old);
    $quiet = $workspace->machinePolicies()->create(['name' => 'Quiet', 'applies_to' => [['field' => 'tag', 'value' => (string) $old->id], ['field' => 'tag', 'value' => (string) $into->id]]]);
    $loud = $workspace->machinePolicies()->create(['name' => 'Loud', 'applies_to' => [['field' => 'tag', 'value' => (string) $old->id], ['field' => 'tier', 'value' => 'big']]]);
    $page = WorkspaceStatusPage::query()->forceCreate(['workspace_id' => $workspace->id, 'slug' => 'acme', 'title' => 'Acme', 'machines' => [], 'tags' => [$old->id, $other->id]]);
    $enrolment = DaemonEnrolment::query()->create(['workspace_id' => $workspace->id, 'token_hash' => str_repeat('b', 64), 'expires_at' => now()->addMinutes(5), 'metadata' => ['tags' => [$old->id]]]);

    $this->actingAs($workspace->owner)->post(tagsUrl($workspace, '/'.$old->id.'/merge'), ['into' => $into->id])->assertSessionHasNoErrors();

    expect(Tag::query()->find($old->id))->toBeNull()
        ->and(DB::table('taggables')->where('tag_id', $old->id)->count())->toBe(0)
        ->and(tagNames($a))->toBe(['web'])
        ->and(tagNames($b))->toBe(['web'])
        ->and(tagNames($c))->toBe(['web'])
        ->and(tagNames($shop))->toBe(['web'])
        ->and($quiet->fresh()->applies_to)->toBe([['field' => 'tag', 'value' => (string) $into->id]])
        ->and($loud->fresh()->applies_to)->toBe([['field' => 'tag', 'value' => (string) $into->id], ['field' => 'tier', 'value' => 'big']])
        ->and($page->fresh()->tags)->toBe([$into->id, $other->id])
        ->and($enrolment->fresh()->metadata)->toBe(['tags' => [$into->id]])
        ->and(ActivityLine::sentence(Activity::query()->where('action', 'tag.merge')->sole()))->toBe("{$workspace->owner->name} merged a tag into web (was frontend)");
    // c was on Quiet through "web" all along; a and b stay on Quiet too.
    expect(MachinePolicies::for($c->fresh())->id)->toBe($quiet->id)
        ->and(policyPushes())->toBe([]);

    $this->actingAs($workspace->owner)->post(tagsUrl($workspace, '/'.$into->id.'/merge'), ['into' => $into->id])->assertSessionHasErrors('into');
});

test('merging and renaming keep one tag per scope, and a merge sends the policy to machines that only had the target', function () {
    Queue::fake([ApplyMachinePolicy::class]);
    $workspace = Workspace::factory()->onPlan(Plan::Business)->create();
    [$a, $b] = Machine::factory()->count(2)->for($workspace)->create();
    $old = aTag($workspace, 'old');
    $infra = aTag($workspace, 'team:infra');
    $web = aTag($workspace, 'team:web');
    $plain = aTag($workspace, 'plain');
    $a->tags()->attach([$old->id, $web->id, $plain->id]);
    $b->tags()->attach($infra);
    $quiet = $workspace->machinePolicies()->create(['name' => 'Quiet', 'applies_to' => [['field' => 'tag', 'value' => (string) $old->id]]]);

    $this->actingAs($workspace->owner)->patch(tagsUrl($workspace, '/'.$plain->id), ['name' => 'team:ops'])->assertSessionHasErrors('name');
    expect($plain->fresh()->name)->toBe('plain');

    $this->actingAs($workspace->owner)->post(tagsUrl($workspace, '/'.$old->id.'/merge'), ['into' => $infra->id])->assertSessionHasNoErrors();

    expect(tagNames($a))->toBe(['plain', 'team:infra'])
        ->and(MachinePolicies::for($b->fresh())->id)->toBe($quiet->id)
        ->and(policyPushes())->toContain($b->id);
});

test('deleting a tag takes it off everything and out of policy rules and status pages', function () {
    Queue::fake([ApplyMachinePolicy::class]);
    $workspace = Workspace::factory()->onPlan(Plan::Business)->create();
    $machine = Machine::factory()->for($workspace)->create();
    $shop = aProject($workspace, 'Shop');
    $gone = aTag($workspace, 'retired');
    $kept = aTag($workspace, 'kept');
    $machine->tags()->attach([$gone->id, $kept->id]);
    $shop->tags()->attach($gone);
    $only = $workspace->machinePolicies()->create(['name' => 'Only', 'logs' => false, 'applies_to' => [['field' => 'tag', 'value' => (string) $gone->id]]]);
    $mixed = $workspace->machinePolicies()->create(['name' => 'Mixed', 'applies_to' => [['field' => 'tag', 'value' => (string) $gone->id], ['field' => 'region', 'value' => 'lon1']]]);
    $both = WorkspaceStatusPage::query()->forceCreate(['workspace_id' => $workspace->id, 'slug' => 'both', 'title' => 'Both', 'machines' => [], 'tags' => [$gone->id, $kept->id]]);
    expect(MachinePolicies::for($machine)->id)->toBe($only->id);

    $this->actingAs($workspace->owner)->delete(tagsUrl($workspace, '/'.$gone->id))->assertSessionHasNoErrors();

    expect(Tag::query()->find($gone->id))->toBeNull()
        ->and(DB::table('taggables')->where('tag_id', $gone->id)->count())->toBe(0)
        ->and(tagNames($machine))->toBe(['kept'])
        ->and(tagNames($shop))->toBe([])
        ->and($only->fresh()->applies_to)->toBeNull()
        ->and($mixed->fresh()->applies_to)->toBe([['field' => 'region', 'value' => 'lon1']])
        ->and($both->fresh()->tags)->toBe([$kept->id])
        ->and(MachinePolicies::for($machine->fresh())->is_default)->toBeTrue()
        ->and(policyPushes())->toBe([$machine->id]);

    $this->actingAs($workspace->owner)->delete(tagsUrl($workspace, '/'.$kept->id))->assertSessionHasNoErrors();
    expect($both->fresh()->tags)->toBeNull();
});

test('the fleet status page covers machines by their tags, including ones tagged later', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Business)->create();
    $online = fn (string $name) => tap(Machine::factory()->for($workspace)->create(['name' => $name]), fn (Machine $m) => $m->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now()])->save());
    $lon = $online('lon-1');
    $nyc = $online('nyc-1');
    $picked = $online('picked');
    $london = aTag($workspace, 'London');
    $lon->tags()->attach($london);
    $page = WorkspaceStatusPage::query()->forceCreate(['workspace_id' => $workspace->id, 'slug' => 'acme', 'title' => 'Acme', 'machines' => [$picked->id], 'tags' => [$london->id]]);

    expect($page->covers($lon->fresh()))->toBeTrue()
        ->and($page->covers($nyc->fresh()))->toBeFalse()
        ->and($page->covers($picked->fresh()))->toBeTrue()
        ->and($page->coveredMachines()->pluck('name')->all())->toBe(['lon-1', 'picked']);

    $nyc->tags()->attach($london);
    expect($page->covers($nyc->fresh()))->toBeTrue()
        ->and($page->fresh()->coveredMachines()->pluck('name')->all())->toBe(['lon-1', 'nyc-1', 'picked']);

    $elsewhere = Machine::factory()->create();
    expect($page->covers($elsewhere))->toBeFalse();

    $this->actingAs($workspace->owner)->put($workspace->url().'/settings/status-page', [
        'enabled' => true, 'public' => true, 'slug' => 'acme', 'title' => 'Acme status', 'description' => null,
        'notice' => null, 'notice_kind' => null, 'show_uptime' => true, 'machines' => [], 'tags' => [aTag(Workspace::factory()->create(), 'Theirs')->id],
    ])->assertSessionHasErrors('tags.0');
});

test('a join command with tags puts them on the machine as it enrols, following a merge in between, one per scope', function () {
    config()->set('daemon.install_ready', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['ok' => true])]);
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $old = aTag($workspace, 'old-name');
    $web = aTag($workspace, 'web');
    $theirs = aTag(Workspace::factory()->create(), 'theirs');
    $dir = sys_get_temp_dir().'/serveros-ca-test-'.bin2hex(random_bytes(5));
    config()->set('daemon.ca_cert', $dir.'/ca.crt');
    config()->set('daemon.ca_key', $dir.'/ca.key');
    Artisan::call('daemon:ca', ['action' => 'init']);

    try {
        $this->actingAs($workspace->owner)->postJson($workspace->url().'/machines/connect', ['tags' => [$theirs->id]])->assertUnprocessable();

        $this->actingAs($workspace->owner)->getJson($workspace->url().'/machines/connect/options')->assertOk()
            ->assertJsonPath('tags.0.name', 'old-name')->assertJsonPath('tags.1.name', 'web');

        $command = $this->actingAs($workspace->owner)->postJson($workspace->url().'/machines/connect', ['tags' => [$old->id, 'Region:LON']])
            ->assertOk()->json('command');
        preg_match('/--token=\x27([a-f0-9]{64})\x27/', $command, $match);
        $region = Tag::query()->where('key', 'region:lon')->sole();
        expect(DaemonEnrolment::query()->sole()->metadata)->toBe(['tags' => [$old->id, $region->id]]);

        $this->actingAs($workspace->owner)->post(tagsUrl($workspace, '/'.$old->id.'/merge'), ['into' => $web->id])->assertSessionHasNoErrors();
        expect(DaemonEnrolment::query()->sole()->metadata)->toBe(['tags' => [$web->id, $region->id]]);
        // Renamed into the scope of another tag the command carries: the machine still joins with one of them.
        $this->actingAs($workspace->owner)->patch(tagsUrl($workspace, '/'.$web->id), ['name' => 'region:eu'])->assertSessionHasNoErrors();

        $this->app['auth']->forgetGuards();
        $enrol = $this->postJson('/api/daemon/enrol', [
            'token' => $match[1], 'csr' => tagsCsr(), 'daemon_version' => 'v0.1.1-pre.24',
            'protocol_majors' => [1], 'facts' => ['hostname' => 'lon-1', 'os' => 'ubuntu', 'interfaces' => []],
        ])->assertCreated();

        $machine = Machine::query()->where('uid', $enrol->json('machine_id'))->sole();
        expect($machine->tags->pluck('name')->all())->toBe(['region:eu']);
    } finally {
        @unlink($dir.'/ca.crt');
        @unlink($dir.'/ca.key');
        @rmdir($dir);
    }
});

test('a deleted machine or project leaves no tag links, and a machine that moves workspace leaves its tags behind', function () {
    $workspace = Workspace::factory()->create();
    [$gone, $mover, $stays] = Machine::factory()->count(3)->for($workspace)->create();
    $shop = aProject($workspace, 'Shop');
    $tag = aTag($workspace, 'web');
    foreach ([$gone, $mover, $stays] as $machine) {
        $machine->tags()->attach($tag);
    }
    $shop->tags()->attach($tag);

    $gone->delete();
    $shop->delete();
    expect(DB::table('taggables')->where('taggable_type', 'machine')->where('taggable_id', $gone->id)->exists())->toBeFalse()
        ->and(DB::table('taggables')->where('taggable_type', 'project')->where('taggable_id', $shop->id)->exists())->toBeFalse();

    $to = Workspace::factory()->create(['owner_id' => $workspace->owner_id]);
    app(MoveMachines::class)->move(collect([$mover->fresh()]), $to, $workspace->owner);
    expect($mover->fresh()->workspace_id)->toBe($to->id)
        ->and(tagNames($mover))->toBe([])
        ->and(tagNames($stays))->toBe(['web'])
        ->and($tag->fresh()->workspace_id)->toBe($workspace->id);
});

test('the projects list shows each project’s tags and the workspace’s', function () {
    $workspace = Workspace::factory()->create();
    $shop = aProject($workspace, 'Shop');
    $tag = aTag($workspace, 'team:web', 'blue');
    $shop->tags()->attach($tag);

    $this->actingAs($workspace->owner)->get($workspace->url().'/projects')->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('tags', [['id' => $tag->id, 'name' => 'team:web', 'color' => 'blue', 'description' => null, 'scope' => 'team']])
            ->where('projects.0.id', $shop->id)
            ->where('projects.0.tags.0.name', 'team:web'));
});

test('AI apps and the API list, create, change, merge and delete tags, and tag machines and projects', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Business)->create();
    $key = mcpKey($workspace);
    $web = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $db = Machine::factory()->for($workspace)->create(['name' => 'db-1']);
    Machine::factory()->for($workspace)->create(['name' => 'spare']);
    $shop = aProject($workspace, 'Shop');
    aProject($workspace, 'Blog');

    $created = mcpCall($workspace, $key, 'create_tag', ['name' => 'team:infra', 'color' => 'teal', 'description' => 'Infra team']);
    expect($created['error'])->toBeFalse()
        ->and($created['data']['tag'])->toMatchArray(['name' => 'team:infra', 'scope' => 'team', 'color' => 'teal', 'description' => 'Infra team', 'machineCount' => 0]);
    expect(mcpCall($workspace, $key, 'create_tag', ['name' => 'Team:Infra'])['error'])->toBeTrue();

    $tagged = mcpCall($workspace, $key, 'tag_resources', ['type' => 'machine', 'resources' => ['web-1', (string) $db->id], 'tags' => ['team:infra', 'EU']]);
    expect($tagged['error'])->toBeFalse()
        ->and($tagged['data']['changed'])->toBe(2)
        ->and(tagNames($web))->toBe(['EU', 'team:infra'])
        ->and(tagNames($db))->toBe(['EU', 'team:infra']);

    mcpCall($workspace, $key, 'tag_resources', ['type' => 'machine', 'resources' => ['db-1'], 'tags' => ['team:data']]);
    expect(tagNames($db))->toBe(['EU', 'team:data']);

    $replaced = mcpCall($workspace, $key, 'tag_resources', ['type' => 'machine', 'resources' => ['db-1'], 'tags' => ['critical'], 'replace' => true]);
    expect($replaced['data']['changed'])->toBe(1)
        ->and(tagNames($db))->toBe(['critical']);
    expect(mcpCall($workspace, $key, 'tag_resources', ['type' => 'machine', 'resources' => ['db-1'], 'tags' => ['team:a', 'team:b'], 'replace' => true])['error'])->toBeTrue();

    mcpCall($workspace, $key, 'tag_resources', ['type' => 'project', 'resources' => [$shop->uid], 'tags' => ['EU']]);
    expect(tagNames($shop))->toBe(['EU'])
        ->and(collect(mcpCall($workspace, $key, 'list_projects', ['tags' => ['eu']])['data']['projects'])->pluck('name')->all())->toBe(['Shop'])
        ->and(collect(mcpCall($workspace, $key, 'list_projects')['data']['projects'])->firstWhere('name', 'Shop')['tags'])->toBe(['EU']);

    $listed = mcpCall($workspace, $key, 'list_tags', ['with_members' => true])['data'];
    expect(collect($listed['tags'])->pluck('name')->all())->toBe(['critical', 'EU', 'team:data', 'team:infra'])
        ->and(collect($listed['tags'])->firstWhere('name', 'EU'))->toMatchArray(['machineCount' => 1, 'projectCount' => 1])
        ->and(collect($listed['tags'])->firstWhere('name', 'EU')['machines'])->toBe([['id' => $web->id, 'name' => 'web-1']])
        ->and(collect($listed['tags'])->firstWhere('name', 'EU')['projects'])->toBe([['id' => $shop->uid, 'name' => 'Shop']]);

    expect(collect(mcpCall($workspace, $key, 'list_machines', ['tags' => ['EU', 'team:infra'], 'match' => 'all'])['data']['machines'])->pluck('name')->all())->toBe(['web-1'])
        ->and(collect(mcpCall($workspace, $key, 'list_machines', ['tags' => ['EU', 'critical'], 'match' => 'all'])['data']['machines'])->pluck('name')->all())->toBe([])
        ->and(collect(mcpCall($workspace, $key, 'list_machines', ['tags' => ['team:infra', 'critical']])['data']['machines'])->pluck('name')->all())->toBe(['db-1', 'web-1'])
        ->and(collect(mcpCall($workspace, $key, 'list_machines', ['tags' => ['none']])['data']['machines'])->pluck('name')->all())->toBe(['spare']);

    $untagged = mcpCall($workspace, $key, 'untag_resources', ['type' => 'machine', 'resources' => ['web-1', 'db-1'], 'tags' => ['EU']]);
    expect($untagged['data']['changed'])->toBe(1)
        ->and(tagNames($web))->toBe(['team:infra'])
        ->and(mcpCall($workspace, $key, 'untag_resources', ['type' => 'machine', 'resources' => ['web-1'], 'tags' => ['Nope']])['error'])->toBeTrue();

    $color = collect(Tags::COLORS)->first(fn (string $color) => $color !== Tags::colorFor('critical'));
    $updated = mcpCall($workspace, $key, 'update_tag', ['tag' => 'critical', 'name' => 'Critical', 'color' => $color]);
    expect($updated['data']['tag'])->toMatchArray(['name' => 'Critical', 'color' => $color])
        ->and($updated['data']['changed'])->toBe(['name', 'color'])
        ->and(mcpCall($workspace, $key, 'update_tag', ['tag' => 'critical', 'name' => 'eu'])['error'])->toBeTrue()
        ->and(mcpCall($workspace, $key, 'update_tag', ['tag' => 'critical'])['text'])->toContain('nothing to change');

    $merged = mcpCall($workspace, $key, 'merge_tags', ['tag' => 'team:data', 'into' => 'team:infra']);
    expect($merged['error'])->toBeFalse()
        ->and($merged['data']['merged'])->toBe('team:data')
        ->and(Tag::query()->where('key', 'team:data')->exists())->toBeFalse();

    expect(mcpCall($workspace, $key, 'delete_tag', ['tag' => 'Critical'])['text'])->toContain('confirm')
        ->and(mcpCall($workspace, $key, 'delete_tag', ['tag' => 'Critical', 'confirm' => 'critical'])['text'])->toContain('doesn’t match')
        ->and(Tag::query()->where('key', 'critical')->exists())->toBeTrue();
    $deleted = mcpCall($workspace, $key, 'delete_tag', ['tag' => 'Critical', 'confirm' => 'Critical']);
    expect($deleted['data']['deleted'])->toMatchArray(['name' => 'Critical', 'machineCount' => 1])
        ->and(tagNames($db))->toBe([]);

    expect(Activity::query()->whereIn('action', ['tag.create', 'tag.update', 'tag.merge', 'tag.delete'])->orderBy('id')->pluck('action')->all())
        ->toBe(['tag.create', 'tag.update', 'tag.merge', 'tag.delete'])
        ->and(Activity::query()->where('action', 'tags.assign')->get()->every(fn (Activity $a) => ($a->meta['via'] ?? null) === 'mcp'))->toBeTrue();

    $readOnly = mcpKey($workspace, scopes: [Scopes::READ]);
    expect(mcpCall($workspace, $readOnly, 'list_tags')['error'])->toBeFalse()
        ->and(mcpCall($workspace, $readOnly, 'create_tag', ['name' => 'nope'])['error'])->toBeTrue();

    [, $apiKey] = McpToken::issueKey($workspace, $workspace->owner, 'CI', Scopes::ALL, McpToken::API);
    $this->withToken($apiKey)->getJson('/api/v1/tags')->assertOk()
        ->assertJsonPath('data.tags.0.name', 'EU')
        ->assertJsonPath('data.tags.1.name', 'team:infra');
    $this->withToken($apiKey)->postJson('/api/v1/tags', ['name' => 'From API'])->assertSuccessful();
    expect(Tag::query()->where('key', 'from api')->exists())->toBeTrue();
});

test('the tags migration turns groups and labels into tags', function () {
    // Back to just before the tags migration, however many came after it.
    $since = DB::table('migrations')->where('migration', '>=', '2027_01_01_000000_create_tags')->count();
    expect(DB::table('migrations')->where('migration', '2027_01_01_000000_create_tags')->exists())->toBeTrue();

    $this->artisan('migrate:rollback', ['--step' => $since])->assertSuccessful();
    expect(DB::getSchemaBuilder()->hasTable('machine_groups'))->toBeTrue()
        ->and(DB::getSchemaBuilder()->hasTable('tags'))->toBeFalse();

    // Models know the newest tables only, so nothing that listens to them runs on these.
    $workspace = Model::withoutEvents(fn () => Workspace::factory()->create());
    $other = Model::withoutEvents(fn () => Workspace::factory()->create());
    $now = now();
    $policy = fn (Workspace $w, string $name, ?array $rules = null, bool $default = false) => DB::table('machine_policies')->insertGetId([
        'workspace_id' => $w->id, 'name' => $name, 'is_default' => $default, 'applies_to' => $rules === null ? null : json_encode($rules), 'created_at' => $now, 'updated_at' => $now,
    ]);
    $default = $policy($workspace, 'Default', null, true);
    $byLabel = $policy($workspace, 'Acme', [['field' => 'label:customer', 'value' => ' acme '], ['field' => 'tier', 'value' => 'big']]);
    $grouped = $policy($workspace, 'Game');
    $mixed = $policy($workspace, 'Edge', [['field' => 'tier', 'value' => 'edge']]);
    $theirs = $policy($other, 'Theirs');

    $group = fn (Workspace $w, string $name, ?int $policyId = null) => DB::table('machine_groups')->insertGetId([
        'workspace_id' => $w->id, 'name' => $name, 'machine_policy_id' => $policyId, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $games = $group($workspace, 'Game nodes', $grouped);
    $london = $group($workspace, 'London');
    $edgeNodes = $group($workspace, 'Edge nodes', $mixed);
    $arena = $group($workspace, 'Arena', $grouped);
    $theirGroup = $group($other, 'Game nodes');

    $machine = fn (Workspace $w, string $name, ?int $groupId, ?array $labels) => DB::table('machines')->insertGetId([
        'workspace_id' => $w->id, 'name' => $name, 'ip_address' => '203.0.113.10', 'provider' => 'Other', 'environment' => 'production', 'machine_group_id' => $groupId,
        'labels' => $labels === null ? null : json_encode($labels), 'created_at' => $now, 'updated_at' => $now,
    ]);
    $a = $machine($workspace, 'a', $games, ['customer' => 'acme', 'rack' => 'b2']);
    $b = $machine($workspace, 'b', $london, ['customer' => 'zed', 'blank' => '']);
    $c = $machine($workspace, 'c', null, null);
    $e = $machine($workspace, 'e', $edgeNodes, null);
    $f = $machine($workspace, 'f', $arena, null);
    $d = $machine($other, 'd', $theirGroup, ['customer' => 'acme']);

    $page = DB::table('workspace_status_pages')->insertGetId([
        'workspace_id' => $workspace->id, 'slug' => 'acme', 'title' => 'Acme', 'machines' => json_encode([$c]),
        'machine_groups' => json_encode([$games, $london]), 'created_at' => $now, 'updated_at' => $now,
    ]);
    $enrolment = DB::table('daemon_enrolments')->insertGetId([
        'workspace_id' => $workspace->id, 'token_hash' => str_repeat('c', 64), 'expires_at' => $now->copy()->addHour(),
        'machine_group_id' => $london, 'metadata' => json_encode(['region' => 'lon1', 'labels' => ['customer' => 'new']]), 'created_at' => $now, 'updated_at' => $now,
    ]);
    $used = DB::table('daemon_enrolments')->insertGetId([
        'workspace_id' => $workspace->id, 'token_hash' => str_repeat('d', 64), 'expires_at' => $now, 'used_at' => $now,
        'machine_group_id' => $london, 'metadata' => json_encode(['labels' => ['customer' => 'old']]), 'created_at' => $now, 'updated_at' => $now,
    ]);

    $this->artisan('migrate')->assertSuccessful();

    $tag = fn (Workspace $w, string $key) => (int) DB::table('tags')->where('workspace_id', $w->id)->where('key', $key)->value('id');
    expect(DB::table('tags')->where('workspace_id', $workspace->id)->orderBy('key')->pluck('name')->all())
        ->toBe(['Arena', 'customer:acme', 'customer:new', 'customer:zed', 'Edge nodes', 'Game nodes', 'London', 'rack:b2'])
        ->and(DB::table('tags')->where('workspace_id', $other->id)->orderBy('key')->pluck('name')->all())->toBe(['customer:acme', 'Game nodes'])
        ->and(DB::table('tags')->pluck('color')->every(fn ($color) => in_array($color, Tags::COLORS, true)))->toBeTrue();

    expect(Machine::query()->find($a)->tags->pluck('name')->all())->toBe(['customer:acme', 'Game nodes', 'rack:b2'])
        ->and(Machine::query()->find($b)->tags->pluck('name')->all())->toBe(['customer:zed', 'London'])
        ->and(Machine::query()->find($c)->tags->pluck('name')->all())->toBe([])
        ->and(Machine::query()->find($d)->tagIds())->toBe([$tag($other, 'customer:acme'), $tag($other, 'game nodes')]);

    $rules = fn (int $id) => json_decode((string) DB::table('machine_policies')->where('id', $id)->value('applies_to'), true);
    $position = fn (int $id) => (int) DB::table('machine_policies')->where('id', $id)->value('position');
    expect($rules($byLabel))->toBe([['field' => 'tag', 'value' => (string) $tag($workspace, 'customer:acme')], ['field' => 'tier', 'value' => 'big']])
        // Two groups on one policy without rules of its own both go on it.
        ->and($rules($grouped))->toBe([['field' => 'tag', 'value' => (string) $tag($workspace, 'game nodes')], ['field' => 'tag', 'value' => (string) $tag($workspace, 'arena')]])
        ->and(DB::table('machine_policies')->where('name', 'Game (groups)')->exists())->toBeFalse()
        ->and(MachinePolicies::for(Machine::query()->find($f))->id)->toBe($grouped)
        ->and($rules($default))->toBeNull()
        ->and($rules($theirs))->toBeNull()
        // A group's policy with rules of its own leaves those where they were and gets a copy for its group.
        ->and($rules($mixed))->toBe([['field' => 'tier', 'value' => 'edge']])
        ->and($rules($copy = (int) DB::table('machine_policies')->where('name', 'Edge (groups)')->value('id')))->toBe([['field' => 'tag', 'value' => (string) $tag($workspace, 'edge nodes')]])
        // The groups' policies go first, then the rest by id.
        ->and([$position($grouped), $position($copy), $position($default), $position($byLabel), $position($mixed)])->toBe([1, 2, 3, 4, 5])
        ->and(MachinePolicies::for(Machine::query()->find($e))->id)->toBe($copy)
        ->and($position($theirs))->toBe(1);

    expect(json_decode((string) DB::table('workspace_status_pages')->where('id', $page)->value('tags'), true))->toBe([$tag($workspace, 'game nodes'), $tag($workspace, 'london')])
        ->and(json_decode((string) DB::table('daemon_enrolments')->where('id', $enrolment)->value('metadata'), true))
        ->toBe(['region' => 'lon1', 'tags' => [$tag($workspace, 'london'), $tag($workspace, 'customer:new')]])
        ->and(json_decode((string) DB::table('daemon_enrolments')->where('id', $used)->value('metadata'), true))->toBe(['labels' => ['customer' => 'old']]);

    // The old columns and table are gone, and policies resolve by the new rules.
    expect(DB::getSchemaBuilder()->hasTable('machine_groups'))->toBeFalse()
        ->and(DB::getSchemaBuilder()->hasColumn('machines', 'labels'))->toBeFalse()
        ->and(DB::getSchemaBuilder()->hasColumn('machines', 'machine_group_id'))->toBeFalse()
        ->and(DB::getSchemaBuilder()->hasColumn('daemon_enrolments', 'machine_group_id'))->toBeFalse()
        ->and(DB::getSchemaBuilder()->hasColumn('workspace_status_pages', 'machine_groups'))->toBeFalse()
        ->and(MachinePolicies::for(Machine::query()->find($a))->id)->toBe($grouped)
        ->and(MachinePolicies::for(Machine::query()->find($b))->id)->toBe($default);

    // Rolled back, scoped tags go back to labels, in rules and join commands too;
    // groups aren't restored, so their rules go.
    $this->artisan('migrate:rollback', ['--step' => $since])->assertSuccessful();
    expect(json_decode((string) DB::table('machines')->where('id', $a)->value('labels'), true))->toBe(['customer' => 'acme', 'rack' => 'b2'])
        ->and($rules($byLabel))->toBe([['field' => 'label:customer', 'value' => 'acme'], ['field' => 'tier', 'value' => 'big']])
        ->and($rules($grouped))->toBeNull()
        ->and(json_decode((string) DB::table('daemon_enrolments')->where('id', $enrolment)->value('metadata'), true))->toBe(['region' => 'lon1', 'labels' => ['customer' => 'new']]);

    // And migrated again, the rules point at the right tags.
    $this->artisan('migrate')->assertSuccessful();
    expect($rules($byLabel))->toBe([['field' => 'tag', 'value' => (string) $tag($workspace, 'customer:acme')], ['field' => 'tier', 'value' => 'big']])
        ->and(json_decode((string) DB::table('daemon_enrolments')->where('id', $enrolment)->value('metadata'), true))->toBe(['region' => 'lon1', 'tags' => [$tag($workspace, 'customer:new')]])
        ->and(MachinePolicies::for(Machine::query()->find($a))->id)->toBe($byLabel);
});
