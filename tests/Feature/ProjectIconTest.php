<?php

use App\Actions\Machines\MoveMachines;
use App\Jobs\FetchProjectIcon;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Monitors\HostResolver;
use App\Support\Projects\Environments;
use App\Support\Projects\ProjectIcons;
use App\Support\Projects\SiteFavicon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

const ICON_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><script>alert(1)</script><path d="M0 0h1v1z"/></svg>';

beforeEach(function () {
    Storage::fake('local');
    Http::preventStrayRequests();
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        protected function addresses(string $host): array
        {
            return [str_starts_with($host, 'private.') ? '10.0.0.5' : (str_starts_with($host, 'metadata.') ? '169.254.169.254' : '8.8.8.8')];
        }
    });
});

function iconPng(int $size = 64): string
{
    ob_start();
    imagepng(imagecreatetruecolor($size, $size));

    return (string) ob_get_clean();
}

/** @param  list<string>  $domains */
function iconDeploy(Machine $machine, string $service, array $domains, string $state = 'succeeded'): DaemonJob
{
    return DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'user_id' => $machine->workspace->owner_id,
        'kind' => 'deploy',
        'service' => $service,
        'state' => $state,
        'command' => ['job' => ['repo' => 'https://github.com/acme/site', 'domains' => $domains]],
        'result' => [],
    ]);
}

/** @param  list<string>  $domains */
function iconProject(array $domains = ['orbit.example.com']): Project
{
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();
    $project = $workspace->projects()->create(['name' => 'Orbit']);
    $project->nodes()->create(['machine_id' => $machine->id, 'environment_id' => $project->production()->id, 'name' => 'web', 'kind' => 'app']);
    iconDeploy($machine, 'web', $domains);

    return $project->refresh();
}

function lookUpIcon(Project $project): Project
{
    app(ProjectIcons::class)->refresh($project);

    return $project->refresh();
}

test('an icon the page links to is kept and shown on the projects pages', function () {
    $project = iconProject();
    Http::fake([
        'https://orbit.example.com/' => Http::response('<link rel="icon" href="/small.png" sizes="16x16"><link rel="icon" href="/sharp.png" sizes="96x96">'),
        'https://orbit.example.com/sharp.png' => Http::response(iconPng()),
    ]);

    lookUpIcon($project);

    expect($project->icon_path)->toEndWith('.png')->and($project->icon_host)->toBe('orbit.example.com')
        ->and($project->icon_due_at->diffInDays(now(), true))->toBeGreaterThan(6.9);
    Storage::disk('local')->assertExists($project->icon_path);
    $url = ProjectIcons::url($project);
    $this->actingAs($project->workspace->owner);
    $this->get($project->workspace->url('projects'))->assertInertia(fn (Assert $page) => $page->where('projects.0.icon', $url));
    $this->get($project->workspace->url("projects/{$project->uid}"))->assertInertia(fn (Assert $page) => $page->where('project.icon', $url));
    $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
});

test('an svg is served so that it can’t run scripts, and only to its own workspace', function () {
    $project = iconProject();
    Http::fake([
        'https://orbit.example.com/' => Http::response('<link rel="icon" href="icon.svg">'),
        'https://orbit.example.com/icon.svg' => Http::response(ICON_SVG),
    ]);
    $url = ProjectIcons::url(lookUpIcon($project));

    $response = $this->actingAs($project->workspace->owner)->get($url)->assertOk()
        ->assertHeader('Content-Type', 'image/svg+xml')->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($response->headers->get('Content-Security-Policy'))->toContain("default-src 'none'")->toContain('sandbox');

    $other = Workspace::factory()->create();
    $this->actingAs($other->owner)->get($other->url("projects/{$project->uid}/icon"))->assertNotFound();
    $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
});

test('favicon.ico is used when the page names no icon', function () {
    $ico = pack('vvvCCCCvvVV', 0, 1, 1, 16, 16, 0, 0, 1, 32, 4, 22).'data';
    Http::fake([
        'https://orbit.example.com/' => Http::response('<title>Orbit</title>'),
        'https://orbit.example.com/favicon.ico' => Http::response($ico),
    ]);

    expect(lookUpIcon(iconProject())->icon_path)->toEndWith('.ico');
});

test('a page that’s too big to read still has its favicon.ico tried', function () {
    Http::fake([
        'https://orbit.example.com/' => Http::response(str_repeat('x', 2 * 1024 * 1024 + 1)),
        'https://orbit.example.com/favicon.ico' => Http::response(iconPng()),
    ]);

    expect(lookUpIcon(iconProject())->icon_path)->toEndWith('.png');
});

test('what isn’t an image is never kept, whatever the site calls it', function (string $body) {
    Http::fake(['*' => Http::response($body, 200, ['Content-Type' => 'image/png'])]);

    expect(lookUpIcon(iconProject())->icon_path)->toBeNull();
})->with([
    'a page' => '<html><body>Not found</body></html>',
    'a page with an svg in it' => '<html><body><svg xmlns="http://www.w3.org/2000/svg"></svg></body></html>',
    'an svg with entities' => '<!DOCTYPE svg [<!ENTITY a "b">]><svg xmlns="http://www.w3.org/2000/svg"><text>&a;</text></svg>',
    'a tracking pixel' => fn () => iconPng(1),
    'a huge image' => fn () => iconPng(1100),
    'a huge file' => fn () => iconPng().str_repeat('x', 512 * 1024),
]);

test('links are ranked for a small sharp icon', function () {
    $html = '<base href="/assets/"><link rel="mask-icon" href="mask.svg"><link rel="stylesheet" href="a.css">'
        .'<link rel="shortcut icon" href="plain.png"><link rel="icon" sizes="32x32" href="32.png"><link rel="icon" sizes="512x512" href="512.png">'
        .'<link rel="apple-touch-icon" href="touch.png"><link rel="icon" sizes="48x48" href="//cdn.example.net/48.png">'
        .'<link rel="icon" media="(prefers-color-scheme: dark)" href="dark.svg"><link rel="icon" href="logo.svg?v=1"><link rel="icon" href="javascript:alert(1)">';

    expect(SiteFavicon::links($html, 'https://orbit.example.com/en'))->toBe([
        'https://orbit.example.com/assets/logo.svg?v=1',
        'https://cdn.example.net/48.png',
        'https://orbit.example.com/assets/touch.png',
        'https://orbit.example.com/assets/512.png',
        'https://orbit.example.com/assets/plain.png',
        'https://orbit.example.com/assets/32.png',
        'https://orbit.example.com/assets/dark.svg',
    ]);
});

test('an icon written into the page is used', function () {
    Http::fake(['https://orbit.example.com/' => Http::response('<link rel="icon" href="data:image/svg+xml,'.rawurlencode(ICON_SVG).'">')]);

    expect(lookUpIcon(iconProject())->icon_path)->toEndWith('.svg');
});

test('private and metadata addresses are never asked, also not through a redirect or a link', function (string $domain, array $answers) {
    Http::fake([...$answers, '*' => Http::response('', 404)]);

    expect(lookUpIcon(iconProject([$domain]))->icon_path)->toBeNull();
    Http::assertNotSent(fn (Request $request) => preg_match('#//(private\.|metadata\.|169\.|127\.|[^/]+:\d)#', $request->url()) === 1);
})->with([
    'a private domain' => ['private.example.com', []],
    'a metadata domain' => ['metadata.example.com', []],
    'a redirect' => ['example.com', fn () => ['https://example.com/' => Http::response('', 302, ['Location' => 'https://private.example.com/'])]],
    'an icon that redirects' => ['example.com', fn () => ['https://example.com/favicon.ico' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest'])]],
    'links' => ['example.com', fn () => ['https://example.com/' => Http::response('<link rel="icon" href="http://127.0.0.1/a.png"><link rel="icon" href="https://metadata.example.com/a.png"><link rel="icon" href="https://example.com:8443/a.png">')]],
]);

test('a self-hosted panel that allows private addresses gets their icons, but never link-local ones', function () {
    config()->set('serveros.edition', 'self-hosted');
    config()->set('monitors.allow_private', true);
    Http::fake(['*/favicon.ico' => Http::response(iconPng()), '*' => Http::response('')]);

    expect(lookUpIcon(iconProject(['private.example.com']))->icon_path)->toEndWith('.png')
        ->and(lookUpIcon(iconProject(['metadata.example.com']))->icon_path)->toBeNull();
});

test('a redirect to www is followed, one to another site isn’t', function () {
    Http::fake([
        'https://example.com/' => Http::response('', 301, ['Location' => 'https://www.example.com/']),
        'https://www.example.com/' => Http::response('<link rel="icon" href="/a.png">'),
        'https://www.example.com/a.png' => Http::response(iconPng()),
        'https://app.example.org/' => Http::response('', 302, ['Location' => 'https://login.example.net/']),
        'https://app.example.org/favicon.ico' => Http::response('', 404),
    ]);

    expect(lookUpIcon(iconProject(['example.com']))->icon_path)->not->toBeNull()
        ->and(lookUpIcon(iconProject(['app.example.org']))->icon_path)->toBeNull();
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'login.example.net'));
});

test('a site that’s down is tried again, less and less often, and keeps its icon', function () {
    $project = iconProject();
    Http::fake(fn () => throw new ConnectionException('Connection refused'));

    foreach ([5, 30, 120, 720, 1440, 7 * 1440, 7 * 1440] as $minutes) {
        lookUpIcon($project);
        expect(round(now()->diffInMinutes($project->icon_due_at)))->toEqual($minutes);
    }

    Storage::disk('local')->put('project-icons/1/a.png', iconPng());
    $project->forceFill(['icon_path' => 'project-icons/1/a.png', 'icon_host' => 'orbit.example.com'])->save();
    expect(lookUpIcon($project)->icon_path)->toBe('project-icons/1/a.png');
    Storage::disk('local')->assertExists('project-icons/1/a.png');

    // Another domain: the old icon isn't this site's.
    $project->forceFill(['icon_host' => 'old.example.com'])->save();
    expect(lookUpIcon($project)->icon_path)->toBeNull();
    Storage::disk('local')->assertMissing('project-icons/1/a.png');
});

test('production’s domain is used first, never a preview’s or a wildcard', function () {
    $project = iconProject([]);
    $machine = $project->nodes()->first()->machine;
    expect(ProjectIcons::host($project))->toBeNull()
        ->and(lookUpIcon($project)->icon_due_at)->toBeNull();

    foreach (['preview' => 1, 'staging' => null] as $name => $pullRequest) {
        $environment = $project->environments()->create(['name' => $name, 'position' => 1]);
        $environment->forceFill(['pull_request' => $pullRequest])->save();
        $project->nodes()->create(['machine_id' => $machine->id, 'environment_id' => $environment->id, 'name' => $name, 'kind' => 'app']);
        iconDeploy($machine, $name, ["{$name}.example.com"]);
    }
    expect(ProjectIcons::host($project))->toBe('staging.example.com');

    $this->travel(1)->minutes();
    iconDeploy($machine, 'web', ['*.example.com', 'Example.com', 'www.example.com']);
    iconDeploy($machine, 'web', ['failed.example.com'], 'failed');
    expect(ProjectIcons::host($project))->toBe('example.com');
});

test('a deploy that worked and a new app ask for a lookup, which is queued once', function () {
    Queue::fake();
    $project = iconProject();
    expect($project->icon_due_at)->not->toBeNull();

    $this->artisan('projects:icons')->assertSuccessful();
    $this->artisan('projects:icons')->assertSuccessful();
    Queue::assertPushedTimes(FetchProjectIcon::class, 1);

    $project->forceFill(['icon_due_at' => null, 'icon_misses' => 4])->save();
    $machine = $project->nodes()->first()->machine;
    ProjectIcons::deployFinished(iconDeploy($machine, 'web', [], 'failed'));
    ProjectIcons::deployFinished(iconDeploy($machine, 'other', []));
    expect($project->refresh()->icon_due_at)->toBeNull();

    // The machine says the deploy finished, as it does after a domain change.
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    $machine->forceFill(['uid' => (string) Str::uuid()])->save();
    $job = iconDeploy($machine, 'web', ['orbit.example.com'], 'running');
    $this->postJson("/api/gateway/machines/{$machine->uid}/ingest", [
        'envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => ['job_id' => $job->id, 'state' => 'succeeded']]],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
    expect($project->refresh()->icon_due_at)->not->toBeNull()->and($project->icon_misses)->toBe(0);
});

test('a rollback asks for a lookup too, as the site shows its older icon again', function () {
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    $project = iconProject();
    $machine = $project->nodes()->first()->machine;
    $machine->forceFill(['uid' => (string) Str::uuid()])->save();
    $project->forceFill(['icon_due_at' => null])->save();
    $job = iconDeploy($machine, 'web', [], 'running');
    $job->forceFill(['kind' => 'rollback'])->save();

    $this->postJson("/api/gateway/machines/{$machine->uid}/ingest", [
        'envelopes' => [['v' => 1, 'kind' => 'job_update', 'payload' => ['job_id' => $job->id, 'state' => 'succeeded']]],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();

    expect($project->refresh()->icon_due_at)->not->toBeNull();
});

test('an icon that can’t be fetched right now keeps the one there was, one that’s gone doesn’t', function (string $page, Closure $icon, Closure $ico, bool $kept) {
    $project = iconProject();
    Storage::disk('local')->put('project-icons/1/a.png', iconPng());
    $project->forceFill(['icon_path' => 'project-icons/1/a.png', 'icon_host' => 'orbit.example.com'])->save();
    Http::fake([
        'https://orbit.example.com/' => Http::response($page),
        'https://orbit.example.com/a.png' => $icon,
        'https://orbit.example.com/favicon.ico' => $ico,
    ]);

    expect(lookUpIcon($project)->icon_path)->toBe($kept ? 'project-icons/1/a.png' : null)
        ->and(Storage::disk('local')->exists('project-icons/1/a.png'))->toBe($kept)
        ->and(round(now()->diffInMinutes($project->icon_due_at)))->toEqual(5);
})->with(function () {
    $link = '<link rel="icon" href="/a.png">';
    $timeout = fn () => throw new ConnectionException('Timed out');
    $busy = fn () => Http::response('', 503);
    $missing = fn () => Http::response('', 404);

    return [
        'the link answers 503, no favicon.ico' => [$link, $busy, $missing, true],
        'the link times out, favicon.ico answers 503' => [$link, $timeout, $busy, true],
        'the link is gone, favicon.ico times out' => [$link, $missing, $timeout, true],
        'no link, favicon.ico times out' => ['', $missing, $timeout, true],
        'both are gone' => [$link, $missing, $missing, false],
    ];
});

test('a slow lookup never undoes a newer one', function (?string $slow) {
    $project = iconProject();
    Storage::disk('local')->put('project-icons/1/a.png', iconPng());
    $project->forceFill(['icon_path' => 'project-icons/1/a.png', 'icon_host' => 'orbit.example.com', 'icon_due_at' => now()->addMinutes(30)])->save();
    $newer = null;
    Http::fake(function () use ($project, $slow, &$newer) {
        if ($newer !== null) {
            return Http::response('<link rel="icon" href="data:image/svg+xml,'.rawurlencode(ICON_SVG).'">');
        }
        // While the first lookup waits for the site, a deploy asks for another, and that one finishes first.
        $newer = '';
        ProjectIcons::due($project->id);
        $newer = lookUpIcon(Project::query()->findOrFail($project->id))->icon_path;

        return $slow === null ? throw new ConnectionException('Timed out') : Http::response($slow);
    });

    lookUpIcon($project);

    expect($newer)->toEndWith('.svg')->and($project->icon_path)->toBe($newer)
        ->and($project->icon_due_at->diffInDays(now(), true))->toBeGreaterThan(6.9)
        ->and(Storage::disk('local')->allFiles())->toBe([$newer]);
})->with([
    'the slow one fails' => [null],
    'the slow one finds an older icon' => fn () => '<link rel="icon" href="data:image/png;base64,'.base64_encode(iconPng()).'">',
]);

test('an app that leaves with its machine or environment asks for a lookup', function (Closure $leave) {
    $project = iconProject();
    $staging = $project->environments()->create(['name' => 'Staging', 'position' => 1]);
    $machine = Machine::factory()->for($project->workspace)->create();
    $project->nodes()->create(['machine_id' => $machine->id, 'environment_id' => $staging->id, 'name' => 'staging', 'kind' => 'app']);
    $project->forceFill(['icon_due_at' => null, 'icon_misses' => 4])->save();

    $leave($machine, $staging, $project->workspace->owner);

    expect($project->nodes()->pluck('name')->all())->toBe(['web'])
        ->and($project->refresh()->icon_due_at)->not->toBeNull()->and($project->icon_misses)->toBe(0);
})->with([
    'the machine moves to another workspace' => [fn (Machine $machine, $staging, User $user) => app(MoveMachines::class)->move(collect([$machine]), Workspace::factory()->create(), $user)],
    'the machine is removed' => [fn (Machine $machine) => $machine->delete()],
    'the environment is removed, its services stay' => [fn ($machine, $staging, User $user) => app(Environments::class)->remove($staging, false, $user)],
]);

test('a deleted project’s icon goes too', function () {
    $project = iconProject();
    Storage::disk('local')->put('project-icons/1/a.png', iconPng());
    $project->forceFill(['icon_path' => 'project-icons/1/a.png'])->save();

    $project->delete();

    Storage::disk('local')->assertMissing('project-icons/1/a.png');
});
