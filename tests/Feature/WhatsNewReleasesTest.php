<?php

use App\Models\Workspace;
use App\Support\Extensions\Extensions;
use App\Support\Updates\PanelUpdates;
use App\Support\Updates\ReleaseNotes;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

const WHATS_NEW_FEED = 'https://api.github.com/repos/serveroshq/panel/releases?per_page=100';

function whatsNewRelease(string $tag, array $more = []): array
{
    return [
        'tag_name' => $tag,
        'name' => $tag,
        'html_url' => "https://github.com/serveroshq/panel/releases/tag/{$tag}",
        'published_at' => '2026-12-01T09:00:00Z',
        'draft' => false,
        'prerelease' => false,
        'body' => "## What's Changed\n* Add backups to S3 by @someone in https://github.com/serveroshq/panel/pull/1\n* Fix the login redirect by @someone in https://github.com/serveroshq/panel/pull/2\n\n**Full Changelog**: https://github.com/serveroshq/panel/compare/v1.0.0...v1.1.0",
        ...$more,
    ];
}

beforeEach(function () {
    config(['serveros.edition' => 'self-hosted']);
    $this->workspace = Workspace::factory()->create();
});

test('a self-hosted install lists its newest GitHub releases in What’s new, from the last update check', function () {
    $releases = [whatsNewRelease('v1.2.0', ['name' => 'Backups to S3']), whatsNewRelease('v1.1.0', ['draft' => true]), whatsNewRelease('v1.0.0-beta', ['prerelease' => true])];
    foreach (range(11, 1) as $minor) {
        $releases[] = whatsNewRelease("v1.0.{$minor}");
    }
    Http::fake([WHATS_NEW_FEED => Http::response($releases)]);
    $this->artisan('panel:check-updates')->assertSuccessful();

    $this->actingAs($this->workspace->owner)->get($this->workspace->url())
        ->assertInertia(fn (Assert $page) => $page
            ->where('changelog.unread', 0)
            ->has('changelog.latest', 10)
            ->where('changelog.latest.0', [
                'id' => 1,
                'title' => 'Backups to S3',
                'slug' => '1.2.0',
                'category' => 'feature',
                'categoryLabel' => 'v1.2.0',
                'summary' => 'Add backups to S3. Fix the login redirect.',
                'imageUrl' => null,
                'linkUrl' => null,
                'linkLabel' => null,
                'publishedAt' => '2026-12-01T09:00:00Z',
                'url' => 'https://github.com/serveroshq/panel/releases/tag/v1.2.0',
                'new' => false,
            ])
            ->where('changelog.latest.1.title', 'ServerOS 1.0.11')
            ->where('changelog.latest.1.url', 'https://github.com/serveroshq/panel/releases/tag/v1.0.11')
            ->where('changelog.latest.9.slug', '1.0.3'));
});

test('serveros.com’s changelog prop is left to the code outside this repo', function () {
    config(['serveros.edition' => 'cloud']);
    Http::fake([WHATS_NEW_FEED => Http::response([whatsNewRelease('v1.2.0')])]);
    PanelUpdates::check();

    $this->actingAs($this->workspace->owner)->get($this->workspace->url())
        ->assertInertia(fn (Assert $page) => $page->missing('changelog'));
});

test('a page request never calls GitHub, and the list is read from the cache after a check', function () {
    Http::fake([WHATS_NEW_FEED => Http::response([whatsNewRelease('v1.2.0')])]);

    $this->actingAs($this->workspace->owner)->get($this->workspace->url())
        ->assertInertia(fn (Assert $page) => $page->where('changelog', null));
    Http::assertNothingSent();

    PanelUpdates::check();
    foreach (range(1, 3) as $ignored) {
        $this->actingAs($this->workspace->owner)->get($this->workspace->url())
            ->assertInertia(fn (Assert $page) => $page->has('changelog.latest', 1));
    }
    Http::assertSentCount(1);
});

test('an unreachable or failing GitHub leaves What’s new on its empty state, with no error', function (Closure $response) {
    Http::fake([WHATS_NEW_FEED => $response]);
    $this->artisan('panel:check-updates')->assertFailed();

    $this->actingAs($this->workspace->owner)->get($this->workspace->url())
        ->assertInertia(fn (Assert $page) => $page->where('changelog', null));
})->with([
    'offline' => fn () => fn () => throw new ConnectionException('timed out'),
    'rate limited' => fn () => Http::response(['message' => 'API rate limit exceeded'], 403),
    'down' => fn () => Http::response('', 503),
]);

test('a failed check keeps the releases from the last good one', function () {
    Http::fake([WHATS_NEW_FEED => Http::response([whatsNewRelease('v1.2.0')])]);
    PanelUpdates::check();

    Http::fake([WHATS_NEW_FEED => fn () => throw new ConnectionException('timed out')]);
    PanelUpdates::check();

    $this->actingAs($this->workspace->owner)->get($this->workspace->url())
        ->assertInertia(fn (Assert $page) => $page->where('changelog.latest.0.slug', '1.2.0'));
});

test('a release body can’t put markup in What’s new', function () {
    Http::fake([WHATS_NEW_FEED => Http::response([whatsNewRelease('v1.2.0', [
        'name' => 'Fixes',
        'body' => "<script>alert('x')</script><img src=x onerror=alert(1)>\n[Click me](javascript:alert(1))\n<a href=\"https://evil.example\">Update now</a> and ![pixel](https://evil.example/p.png)\n```\n<b>code</b>\n```",
    ])])]);
    PanelUpdates::check();

    $summary = PanelUpdates::whatsNew()[0]['summary'];

    expect($summary)->toBe('Click me. Update now and.')
        ->not->toContain('<')->not->toContain('script')->not->toContain('evil.example');
});

test('a release excerpt is short plain text', function () {
    expect(ReleaseNotes::excerpt(''))->toBe('')
        ->and(ReleaseNotes::excerpt("## Only a heading\n\n**Full Changelog**: https://github.com/a/b/compare/v1...v2"))->toBe('')
        ->and(ReleaseNotes::excerpt("Faster **deploys** and `php artisan` fixes.\n\n- one\n- two"))->toBe('Faster deploys and php artisan fixes. one. two.')
        ->and(mb_strlen(ReleaseNotes::excerpt(str_repeat('word ', 200))))->toBeLessThanOrEqual(240);
});

test('an excerpt of a release in this repo’s own format has no author handles or upgrade steps', function () {
    $body = "## Changes\n\n- Self-hosted image: PHP 8.4.29, by @someone\n\n## Upgrading\n\nClick Update in Settings › General.\n\nEverything in this release: https://github.com/serveroshq/panel/compare/v1...v2";

    expect(ReleaseNotes::excerpt($body))->toBe('Self-hosted image: PHP 8.4.29.')
        ->and(ReleaseNotes::excerpt("- Import from Coolify (#257), by @a-b\n- Save views (#262), by @c and @d\n- Fix login by @e in https://github.com/serveroshq/panel/pull/1\n\n## New Contributors\n* @f made their first contribution"))
        ->toBe('Import from Coolify (#257). Save views (#262). Fix login.');
});

test('a package that shares its own changelog keeps it on a self-hosted install', function () {
    Http::fake([WHATS_NEW_FEED => Http::response([whatsNewRelease('v1.2.0')])]);
    PanelUpdates::check();
    app(Extensions::class)->addSharedProps(fn (HttpRequest $request) => ['changelog' => fn () => ['unread' => 2, 'latest' => []]]);

    $this->actingAs($this->workspace->owner)->get($this->workspace->url())
        ->assertInertia(fn (Assert $page) => $page->where('changelog', ['unread' => 2, 'latest' => []]));
});

test('What’s new only links to github.com, whatever a custom feed says', function () {
    Http::fake([WHATS_NEW_FEED => Http::response([
        whatsNewRelease('v1.3.0', ['html_url' => 'https://evil.example/releases/v1.3.0']),
        whatsNewRelease('v1.2.0', ['html_url' => 'https://github.com.evil.example/x']),
        whatsNewRelease('v1.1.0', ['html_url' => 'http://github.com/serveroshq/panel/releases/tag/v1.1.0']),
        whatsNewRelease('v1.0.0'),
    ])]);
    PanelUpdates::check();

    expect(array_column(PanelUpdates::whatsNew(), 'url'))->toBe([
        'https://github.com/serveroshq/panel/releases',
        'https://github.com/serveroshq/panel/releases',
        'https://github.com/serveroshq/panel/releases',
        'https://github.com/serveroshq/panel/releases/tag/v1.0.0',
    ]);
});

test('the update check asks GitHub once for the feed it already reads', function () {
    Http::fake([WHATS_NEW_FEED => Http::response([whatsNewRelease('v1.2.0')])]);
    PanelUpdates::check();

    Http::assertSent(fn (Request $request) => $request->url() === WHATS_NEW_FEED);
    Http::assertSentCount(1);
});
