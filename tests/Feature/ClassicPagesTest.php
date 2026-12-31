<?php

use App\Models\LogEntry;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Docs\DocsUrl;
use App\Support\Logs\LogCounts;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

// The Classic dashboard is a frozen build: its pages still read what the panel sent them when it was made.

beforeEach(function () {
    $this->publicFolder = storage_path('framework/testing/public-'.Str::random(8));
    foreach (['build', 'build-classic'] as $build) {
        File::ensureDirectoryExists("{$this->publicFolder}/{$build}");
        File::put("{$this->publicFolder}/{$build}/manifest.json", json_encode(collect(['css/app.css', 'js/app.ts', ...array_map(fn (string $page) => "js/pages/workspace/{$page}.vue", ['Logs', 'settings/Api', 'settings/Mcp', 'settings/Domains'])])
            ->mapWithKeys(fn (string $src) => ["resources/{$src}" => ['file' => 'assets/'.md5($src).'.js', 'src' => "resources/{$src}", 'isEntry' => true]])));
        File::put("{$this->publicFolder}/{$build}/fonts-manifest.json", json_encode(['version' => 1, 'style' => ['inline' => '', 'familyStyles' => [], 'variables' => []], 'families' => array_fill_keys(['instrument-sans', 'mona-sans', 'geist', 'geist-mono', 'spline-sans', 'spline-sans-mono', 'cabin', 'inter', 'schibsted-grotesk'], []), 'preloads' => []]));
    }
    app()->usePublicPath($this->publicFolder);

    $this->workspace = Workspace::factory()->create();
    $this->user = User::factory()->create(['dashboard_design' => 'classic']);
    $this->workspace->members()->attach($this->user, ['role' => 'owner']);
});

afterEach(fn () => File::deleteDirectory($this->publicFolder));

test('its Logs page gets its chart, and every line that’s kept until a range is picked', function () {
    $machine = Machine::factory()->for($this->workspace)->create();
    foreach (['info', 'warn', 'error'] as $level) {
        $rows = [[
            'machine_id' => $machine->id, 'service_key' => 'docker:aaa', 'service' => 'shop-web-1',
            'logged_at' => now()->getTimestampMs(), 'level' => $level, 'stream' => 'stdout', 'message' => $level,
        ]];
        LogEntry::query()->insert($rows);
        LogCounts::add($rows);
    }
    $counted = fn (Assert $page, string $of) => collect($page->toArray()['props']['histogram']['buckets'])->sum($of);

    $this->actingAs($this->user)->get($this->workspace->url().'/logs')->assertInertia(fn (Assert $page) => $page
        ->where('filters.range', null)
        ->has('lines', 3)
        ->missing('histogram')
        ->loadDeferredProps(function (Assert $page) use ($counted) {
            expect([$counted($page, 'lines'), $counted($page, 'warn'), $counted($page, 'error')])->toBe([3, 1, 1]);
        }));

    $this->actingAs($this->user)->get($this->workspace->url().'/logs?range=1h&level=error')->assertInertia(fn (Assert $page) => $page
        ->loadDeferredProps(function (Assert $page) use ($counted) {
            expect([$counted($page, 'lines'), $counted($page, 'warn'), $counted($page, 'error')])->toBe([1, 0, 1])
                ->and($page->toArray()['props']['histogram']['bucketMinutes'])->toBe(1);
        }));
});

test('the links to a guide on its settings pages still go to that guide', function (string $path, string $prop, string $guide) {
    $this->actingAs($this->user)->get($this->workspace->url().$path)
        ->assertInertia(fn (Assert $page) => $page->where($prop, DocsUrl::page('guides', $guide)));
})->with([
    ['/settings/api', 'guideUrl', 'api'],
    ['/settings/mcp', 'guideUrl', 'ai-apps-setup'],
    ['/settings/domains', 'docsUrl', 'custom-domains'],
]);
