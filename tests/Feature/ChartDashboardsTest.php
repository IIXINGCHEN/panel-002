<?php

use App\Http\Controllers\ChartDashboardController;
use App\Models\Activity;
use App\Models\ChartDashboard;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Explore\DashboardTemplates;
use App\Support\Explore\Sources;
use App\Support\Explore\Tiles;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->workspace = Workspace::factory()->create();
    $this->url = $this->workspace->url('/monitors/dashboards');
    $this->actingAs($this->workspace->owner);
});

/** @param  array<string, mixed>  $more */
function dashboardsTile(string $title, string $query, array $more = []): array
{
    return ['kind' => 'chart', 'title' => $title, 'ask' => $query, 'chart' => 'line', 'w' => 6, 'h' => 4, ...$more];
}

function dashboardsMake(Workspace $workspace, array $tiles = []): ChartDashboard
{
    return $workspace->chartDashboards()->create(['name' => 'Checkout', 'looks_back' => '24h', 'tiles' => Tiles::check($tiles, $workspace)])->refresh();
}

/** @return array<string, mixed> what the page sends to save it */
function dashboardsSave(ChartDashboard $dashboard, array $more = []): array
{
    return ['version' => $dashboard->version, 'name' => $dashboard->name, 'description' => null, 'looks_back' => $dashboard->looks_back, 'refresh' => 0, 'filters' => [], 'tiles' => $dashboard->tiles, ...$more];
}

test('every template makes a dashboard whose charts can be drawn', function (string $template) {
    $this->post($this->url, ['template' => $template])->assertSessionHasNoErrors()->assertRedirect();

    $dashboard = $this->workspace->chartDashboards()->sole();
    expect($dashboard->tiles)->not->toBeEmpty()->and($dashboard->user_id)->toBe($this->workspace->owner_id);
    // A row is twelve columns: nothing leaves a gap at the end of one.
    $across = 0;
    foreach ($dashboard->tiles as $tile) {
        $across = $across + $tile['w'] > Tiles::COLUMNS ? throw new RuntimeException("{$tile['title']} doesn’t fit its row") : ($across + $tile['w']) % Tiles::COLUMNS;
        $this->postJson($this->workspace->url('/monitors/explore'), ['query' => $tile['query'], 'range' => $tile['range'] ?? $dashboard->looks_back])->assertOk();
    }
    expect($across)->toBe(0)->and(Activity::query()->where('action', 'chart_dashboard.add')->sole()->subject)->toBe($dashboard->name);
    $this->get($this->url.'/'.$dashboard->id)->assertOk()->assertInertia(fn (Assert $page) => $page->component('workspace/DashboardShow')->has('dashboard.tiles', count($dashboard->tiles))->has('sources', 11));
    $this->get($this->url)->assertInertia(fn (Assert $page) => $page->component('workspace/Dashboards')->has('dashboards', 1)->has('templates', count(DashboardTemplates::keys())));
})->with(fn () => DashboardTemplates::keys());

test('the list says what each ready-made one looks at', function () {
    $this->get($this->url)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('templates', fn ($templates) => collect($templates)->every(fn ($one) => $one['sources'] !== [] && array_diff($one['sources'], Sources::keys()) === []))
        ->where('templates.5.sources', ['sites', 'checks']));
});

test('an empty one opens ready to add to', function () {
    $this->post($this->url, ['name' => ''])->assertSessionHasErrors('name');
    $this->post($this->url, ['name' => 'Mine'])->assertRedirect($this->url.'/'.$this->workspace->chartDashboards()->sole()->id.'?edit=1');
});

test('charts, notes, filters and the time it covers are saved as they were laid out', function () {
    $dashboard = dashboardsMake($this->workspace);

    $saved = $this->putJson($this->url.'/'.$dashboard->id, dashboardsSave($dashboard, [
        'name' => ' Checkout ', 'looks_back' => '7d', 'refresh' => 60, 'filters' => [['field' => 'app', 'op' => '==', 'value' => 'shop'], ['field' => 'app; drop', 'op' => '==', 'value' => 'x']],
        'tiles' => [dashboardsTile('Slow', 'requests | show p95(duration) by request | last 1h', ['chart' => 'list', 'w' => 40]), ['kind' => 'note', 'title' => 'Who to ask', 'text' => 'Sam', 'w' => 3, 'h' => 2]],
    ]))->assertOk()->json('dashboard');

    expect($saved['version'])->toBe($dashboard->version + 1)->and($saved['name'])->toBe('Checkout')->and($saved['filters'])->toBe([['field' => 'app', 'op' => '==', 'value' => 'shop']])
        ->and($saved['tiles'][0])->toMatchArray(['title' => 'Slow', 'chart' => 'list', 'w' => 12, 'range' => '1h'])
        ->and($saved['tiles'][0]['query'])->toMatchArray(['source' => 'requests', 'show' => ['p95(duration)'], 'by' => ['request']])
        ->and($saved['tiles'][1])->toMatchArray(['kind' => 'note', 'text' => 'Sam']);
    $this->putJson($this->url.'/'.$dashboard->id, dashboardsSave($dashboard->refresh(), ['tiles' => [dashboardsTile('Slow', 'requests | show p95(size)')]]))->assertStatus(422)->assertJsonPath('errors', fn (array $errors) => str_starts_with($errors['tiles.0'][0], 'Slow: '));
    $this->putJson($this->url.'/'.$dashboard->id, dashboardsSave($dashboard, ['looks_back' => '9y']))->assertJsonValidationErrors('looks_back');
    $this->putJson($this->url.'/'.$dashboard->id, dashboardsSave($dashboard, ['tiles' => array_fill(0, Tiles::MOST + 1, dashboardsTile('One', 'requests'))]))->assertJsonValidationErrors('tiles');
});

test('a written chart is drawn in a way that can show it, and one picked on the page stays as it was picked', function (string $query, string $asked, string $drawn) {
    $made = Tiles::check([dashboardsTile('One', $query, ['chart' => $asked])], $this->workspace)[0];
    expect($made['chart'])->toBe($drawn);

    $picked = Tiles::check([['kind' => 'chart', 'title' => 'One', 'query' => $made['query'], 'chart' => $asked]], $this->workspace)[0];
    expect($picked['chart'])->toBe($asked);
})->with([
    'times don’t stack into bars' => ['requests | show p95(duration) by request', 'bars', 'list'],
    'or into an area' => ['requests | show p95(duration) by app', 'area', 'line'],
    'counts do' => ['requests | show count() by app', 'bars', 'bars'],
    'one number can’t show several apps' => ['requests | show count() by app', 'number', 'list'],
    'and there’s no list of one' => ['requests | show count()', 'list', 'number'],
]);

test('someone who saves over a newer one is told, and the newer one stays', function () {
    $dashboard = dashboardsMake($this->workspace);
    $this->putJson($this->url.'/'.$dashboard->id, dashboardsSave($dashboard, ['name' => 'Theirs']))->assertOk();
    $this->putJson($this->url.'/'.$dashboard->id, dashboardsSave($dashboard, ['name' => 'Mine']))->assertStatus(409)->assertJsonPath('dashboard.name', 'Theirs');
    expect($dashboard->refresh()->name)->toBe('Theirs');
});

test('a chart nobody touched is kept even when what it’s about is gone', function () {
    $dashboard = dashboardsMake($this->workspace, [dashboardsTile('Kept', 'requests')]);
    $tiles = $dashboard->tiles;
    $tiles[0]['query']['show'] = ['p42(duration)'];
    $dashboard->forceFill(['tiles' => $tiles])->save();

    $this->putJson($this->url.'/'.$dashboard->id, dashboardsSave($dashboard, ['name' => 'Renamed']))->assertOk()->assertJsonPath('dashboard.tiles.0.query.show', ['p42(duration)']);
});

test('a chart goes on the end of one from Explore, and one can be copied and deleted', function () {
    $dashboard = dashboardsMake($this->workspace, [dashboardsTile('First', 'requests')]);

    $this->postJson($this->url.'/'.$dashboard->id.'/charts', ['tile' => dashboardsTile('Second', 'logs | show errors() by app')])->assertOk()->assertJsonPath('name', 'Checkout');
    expect(array_column($dashboard->refresh()->tiles, 'title'))->toBe(['First', 'Second'])->and($dashboard->version)->toBe(2);

    $this->post($this->url.'/'.$dashboard->id.'/duplicate')->assertRedirect();
    $copy = $this->workspace->chartDashboards()->latest('id')->first();
    expect($copy->name)->toBe('Checkout copy')->and($copy->tiles)->toEqual($dashboard->tiles)->and($copy->version)->toBe(1);

    $this->delete($this->url.'/'.$copy->id)->assertRedirect($this->url);
    expect(ChartDashboard::query()->pluck('id')->all())->toBe([$dashboard->id])
        ->and(Activity::query()->where('action', 'like', 'chart_dashboard.%')->orderBy('id')->pluck('action')->all())->toBe(['chart_dashboard.update', 'chart_dashboard.add', 'chart_dashboard.remove']);
});

test('a workspace has room for so many', function () {
    $this->workspace->chartDashboards()->createMany(array_fill(0, ChartDashboardController::MOST, ['name' => 'One', 'looks_back' => '24h', 'tiles' => []]));
    $this->post($this->url, ['name' => 'One more'])->assertSessionHasErrors('name');
    $this->post($this->url.'/'.$this->workspace->chartDashboards()->first()->id.'/duplicate')->assertSessionHasErrors('name');
});

test('people who can’t change machines can look and not touch, and other workspaces see nothing', function () {
    $dashboard = dashboardsMake($this->workspace, [dashboardsTile('First', 'requests')]);
    $viewer = User::factory()->create();
    $this->workspace->members()->attach($viewer, ['role' => 'viewer']);

    $this->actingAs($viewer)->get($this->url.'/'.$dashboard->id)->assertOk()->assertInertia(fn (Assert $page) => $page->where('canManage', false));
    $this->post($this->url, ['name' => 'x'])->assertForbidden();
    $this->putJson($this->url.'/'.$dashboard->id, dashboardsSave($dashboard))->assertForbidden();
    $this->postJson($this->url.'/'.$dashboard->id.'/charts', ['tile' => dashboardsTile('x', 'requests')])->assertForbidden();
    $this->post($this->url.'/'.$dashboard->id.'/duplicate')->assertForbidden();
    $this->delete($this->url.'/'.$dashboard->id)->assertForbidden();

    $other = Workspace::factory()->create();
    $this->actingAs($other->owner)->get($other->url('/monitors/dashboards/'.$dashboard->id))->assertNotFound();
    $this->delete($other->url('/monitors/dashboards/'.$dashboard->id))->assertNotFound();
    $this->get($this->url)->assertForbidden();
    expect($dashboard->fresh())->not->toBeNull();
});

test('a dashboard opens with what its charts said last time', function () {
    $dashboard = dashboardsMake($this->workspace, [
        dashboardsTile('Requests', 'requests | show count()'),
        dashboardsTile('This week', 'requests | show count()', ['range' => '7d']),
        ['kind' => 'note', 'title' => 'Read me', 'text' => 'Hello', 'w' => 6, 'h' => 2],
    ]);
    [$first, $week] = array_column($dashboard->tiles, 'id');
    $page = fn (string $search = '') => $this->get($this->url.'/'.$dashboard->id.$search)->assertOk()->viewData('page')['props']['lately'];
    expect((array) $page())->toBe([]);

    $ask = fn (array $more) => $this->postJson($this->workspace->url('/monitors/explore/charts'), ['charts' => [['query' => $dashboard->tiles[0]['query'], ...$more]]])->streamedContent();
    $ask(['range' => '24h']);
    expect(array_keys((array) $page()))->toBe([$first])->and(((array) $page())[$first]['answer']['totals'])->toHaveCount(1);
    $ask(['range' => '7d']);
    // The one with a time of its own keeps to it, and the other goes by the address.
    expect(array_keys((array) $page()))->toBe([$first, $week])
        ->and(array_keys((array) $page('?range=6h')))->toBe([$week])
        ->and((array) $page('?filters='.urlencode('[["app","==","shop"]]')))->toBe([])
        ->and(array_keys((array) $page('?filters=nonsense')))->toBe([$first, $week]);
});

test('the names of them can be asked for, to put a chart on one from the chat', function () {
    $dashboard = dashboardsMake($this->workspace);

    $this->getJson($this->url)->assertOk()->assertExactJson(['dashboards' => [['id' => $dashboard->id, 'name' => 'Checkout']]]);
    $this->actingAs(User::factory()->create())->getJson($this->url)->assertForbidden();
});
