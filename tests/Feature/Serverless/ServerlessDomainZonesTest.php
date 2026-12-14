<?php

use App\Models\Integration;
use App\Models\Machine;
use App\Models\ServerlessApp;
use App\Models\Workspace;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    config()->set('serverless.enabled', true);
});

function zonesAccount(Workspace $workspace, string $label, string $token): Integration
{
    return Integration::query()->create([
        'workspace_id' => $workspace->id, 'provider' => 'cloudflare', 'label' => $label, 'credentials' => ['token' => $token],
        'fingerprint' => Str::random(32), 'meta' => ['account_id' => 'acc-'.Str::random(6)], 'status' => 'connected',
    ]);
}

function zonesApp(Workspace $workspace, Integration $integration, string $provider = 'cloudflare'): ServerlessApp
{
    return ServerlessApp::query()->create([
        'workspace_id' => $workspace->id, 'name' => 'Site', 'slug' => 'site', 'framework' => 'static', 'provider' => $provider,
        'integration_id' => $integration->id, 'region' => $provider === 'aws' ? 'eu-west-2' : null,
        'builder_machine_id' => Machine::factory()->for($workspace)->create()->id, 'repo' => 'https://github.com/acme/site', 'branch' => 'main',
    ]);
}

/**
 * Each token's zones, as Cloudflare lists them.
 *
 * @param  array<string, list<array<string, mixed>>>  $byToken
 */
function fakeZones(array $byToken): void
{
    Http::fake(fn (HttpRequest $request) => str_contains($request->url(), 'api.cloudflare.com/client/v4/zones')
        ? Http::response(['success' => true, 'result' => $byToken[substr($request->header('Authorization')[0] ?? '', 7)] ?? [], 'result_info' => ['total_pages' => 1]])
        : Http::response(['success' => false], 404));
}

test('a Worker’s domains tab lists the live zones in its own Cloudflare account, only once asked', function () {
    $workspace = Workspace::factory()->create();
    $own = zonesAccount($workspace, 'Acme', 'cf-token-acme-1234567890abcdef');
    zonesAccount($workspace, 'Other', 'cf-token-other-1234567890abcdef');
    $app = zonesApp($workspace, $own);
    fakeZones([
        'cf-token-acme-1234567890abcdef' => [
            ['id' => 'z2', 'name' => 'Shop.Example.com', 'status' => 'active', 'account' => ['id' => 'a', 'name' => 'Acme']],
            ['id' => 'z1', 'name' => 'example.org', 'status' => 'active', 'account' => ['id' => 'a', 'name' => 'Acme']],
            ['id' => 'z3', 'name' => 'waiting.dev', 'status' => 'pending', 'account' => ['id' => 'a', 'name' => 'Acme']],
        ],
        'cf-token-other-1234567890abcdef' => [['id' => 'z9', 'name' => 'elsewhere.net', 'status' => 'active']],
    ]);

    $this->actingAs($workspace->owner)->get($workspace->url().'/serverless/'.$app->id)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->missing('zones')->reloadOnly('zones', fn (Assert $reload) => $reload
            ->where('zones', [
                'zones' => [['name' => 'example.org', 'account' => 'Acme'], ['name' => 'shop.example.com', 'account' => 'Acme']],
                'error' => null,
            ])));

    Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->header('Authorization')[0] ?? '', 'cf-token-other'));
});

test('an app on AWS lists the zones of every connected Cloudflare account, and none when there isn’t one', function () {
    $workspace = Workspace::factory()->create();
    $aws = Integration::query()->create([
        'workspace_id' => $workspace->id, 'provider' => 'aws', 'label' => 'AWS', 'fingerprint' => Str::random(32),
        'credentials' => ['access_key_id' => 'AKIAZONESTEST0000001', 'secret_access_key' => 'zones-test-secret-key-0000000000000000', 'region' => 'eu-west-2'],
        'meta' => ['region' => 'eu-west-2'], 'status' => 'connected',
    ]);
    $app = zonesApp($workspace, $aws, 'aws');
    $page = fn () => $this->actingAs($workspace->owner)->get($workspace->url().'/serverless/'.$app->id);

    $page()->assertInertia(fn (Assert $page) => $page->reloadOnly('zones', fn (Assert $reload) => $reload->where('zones', null)));

    zonesAccount($workspace, 'Acme', 'cf-token-acme-1234567890abcdef');
    zonesAccount($workspace, 'Agency', 'cf-token-agency-1234567890abcd');
    fakeZones([
        'cf-token-acme-1234567890abcdef' => [['id' => 'z1', 'name' => 'acme.com', 'status' => 'active']],
        'cf-token-agency-1234567890abcd' => [['id' => 'z2', 'name' => 'client.io', 'status' => 'active'], ['id' => 'z3', 'name' => 'acme.com', 'status' => 'active']],
    ]);

    $page()->assertInertia(fn (Assert $page) => $page->reloadOnly('zones', fn (Assert $reload) => $reload->where('zones', [
        'zones' => [['name' => 'acme.com', 'account' => 'Acme'], ['name' => 'client.io', 'account' => 'Agency']],
        'error' => null,
    ])));
});

test('a token that can’t list zones says why, so a domain can still be typed in', function () {
    $workspace = Workspace::factory()->create();
    $app = zonesApp($workspace, zonesAccount($workspace, 'Acme', 'cf-token-acme-1234567890abcdef'));
    Http::fake(['api.cloudflare.com/*' => Http::response(['success' => false, 'errors' => [['code' => 9109, 'message' => 'Unauthorized to access requested resource']]], 403)]);

    $this->actingAs($workspace->owner)->get($workspace->url().'/serverless/'.$app->id)
        ->assertInertia(fn (Assert $page) => $page->reloadOnly('zones', fn (Assert $reload) => $reload
            ->where('zones.zones', [])
            ->where('zones.error', fn ($error) => is_string($error) && $error !== '')));
});
