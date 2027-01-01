<?php

use App\Models\DaemonRelease;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Updates\DaemonNotes;
use App\Support\Updates\PanelUpdates;
use App\Support\Updates\ReleaseNotes;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

const DAEMON_NOTES_FEED = 'https://api.github.com/repos/serveroshq/daemon/releases*';

function githubRelease(string $repo, string $tag, string $body, string $published = '2026-12-30T09:00:00Z'): array
{
    return [
        'tag_name' => $tag,
        'name' => $tag,
        'html_url' => "https://github.com/serveroshq/{$repo}/releases/tag/{$tag}",
        'published_at' => $published,
        'draft' => false,
        'prerelease' => str_contains($tag, '-'),
        'body' => $body,
    ];
}

test('release notes become plain lines, without names, links, library bumps or upgrade steps', function () {
    $notes = ReleaseNotes::changes(<<<'MD'
        Fixes updates that undid themselves, so **please update**.

        ## Changes

        - Deploys say where they went, by @someone
        * Send a path to another app by @someone in https://github.com/serveroshq/daemon/pull/98
        - Keep `proxy_address` <script>alert(1)</script>on [one address](https://example.com) (#82)
        * CI: Bump the actions group by @dependabot[bot] in https://github.com/serveroshq/daemon/pull/85

        ## Dependencies

        - Bump vite

        ## Upgrading

        - Click Update

        **Full Changelog**: https://github.com/serveroshq/daemon/compare/a...b
        MD);

    expect($notes)->toBe([
        'intro' => 'Fixes updates that undid themselves, so please update.',
        'changes' => ['Deploys say where they went', 'Send a path to another app', 'Keep proxy_address on one address'],
        'security' => false,
    ]);
});

test('a release that fixes an advisory says so', function (string $body, bool $security) {
    expect(ReleaseNotes::changes($body)['security'])->toBe($security);
})->with([
    ['- Close the hole in GHSA-abcd-1234-wxyz', true],
    ["## Security\n\n- Check who asks", true],
    ['- The security page loads faster', false],
]);

test('an update lists every daemon release since the one a machine runs', function () {
    Http::fake([DAEMON_NOTES_FEED => Http::response([
        githubRelease('daemon', 'v0.1.1-pre.9', '- Nine'),
        githubRelease('daemon', 'v0.1.1-pre.11', '- Eleven'),
        githubRelease('daemon', 'v0.1.1-pre.10', '- Ten'),
        githubRelease('daemon', 'v0.1.1-pre.12', '- Twelve'),
        ['tag_name' => ['odd']],
    ])]);
    expect(DaemonNotes::refresh())->toBeTrue();

    $lines = fn (?string $from, string $to) => array_merge(...array_column(DaemonNotes::between($from, $to), 'changes'));
    expect($lines('v0.1.1-pre.9', 'v0.1.1-pre.11'))->toBe(['Eleven', 'Ten'])
        ->and($lines(null, 'v0.1.1-pre.11'))->toBe(['Eleven'])
        ->and($lines('a local build', 'v0.1.1-pre.11'))->toBe(['Eleven'])
        ->and($lines('v0.1.1-pre.12', 'v0.1.1-pre.10'))->toBe(['Ten']);
});

test('notes read before stay when GitHub doesn’t answer', function () {
    Cache::forever(DaemonNotes::CACHE, [['version' => 'v0.1.1', 'url' => null, 'publishedAt' => null, 'intro' => null, 'changes' => ['Kept'], 'security' => false]]);
    Http::fake([DAEMON_NOTES_FEED => Http::response('rate limited', 403)]);

    expect(DaemonNotes::refresh())->toBeFalse()
        ->and(DaemonNotes::latest(5)[0]['changes'])->toBe(['Kept']);
});

test('a machine’s settings say what its waiting update changes, and what its last one did', function () {
    Http::fake([DAEMON_NOTES_FEED => Http::response([
        githubRelease('daemon', 'v0.2.0', '- Faster scans'),
        githubRelease('daemon', 'v0.1.0', '- First one'),
    ])]);
    DaemonNotes::refresh();
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['daemon_version' => 'v0.1.0', 'facts' => ['arch' => 'x86_64']]);
    $page = fn () => $this->actingAs($workspace->owner)->get($workspace->url("/machines/{$machine->id}/settings"))->assertOk();

    $page()->assertInertia(fn (Assert $page) => $page
        ->where('policy.daemon.available', null)
        ->where('policy.daemon.notes.0.changes', ['First one']));

    DaemonRelease::query()->create(['version' => 'v0.2.0', 'arch' => 'amd64', 'channel' => 'stable', 'sha256' => str_repeat('a', 64), 'signature' => 'sig']);
    $page()->assertInertia(fn (Assert $page) => $page
        ->where('policy.daemon.available', 'v0.2.0')
        ->has('policy.daemon.notes', 1)
        ->where('policy.daemon.notes.0.changes', ['Faster scans']));
});

test('What’s new can list every change to the dashboard and the daemon, newest first', function () {
    Http::fake([
        'https://api.github.com/repos/serveroshq/panel/releases*' => Http::response([githubRelease('panel', 'v2026.12.29', '- Robots', '2026-12-29T09:00:00Z')]),
        DAEMON_NOTES_FEED => Http::response([githubRelease('daemon', 'v0.2.0', '- Faster scans')]),
    ]);
    $this->artisan('releases:refresh-notes')->assertSuccessful();
    if (PanelUpdates::lastCheck() === null) {
        PanelUpdates::check();
    }
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)->getJson($workspace->url('/release-notes'))->assertOk()
        ->assertJsonPath('releases.0.part', 'daemon')
        ->assertJsonPath('releases.0.changes', ['Faster scans'])
        ->assertJsonPath('releases.1.part', 'panel')
        ->assertJsonPath('releases.1.changes', ['Robots']);

    $this->actingAs(Workspace::factory()->create()->owner)->getJson($workspace->url('/release-notes'))->assertForbidden();
});
