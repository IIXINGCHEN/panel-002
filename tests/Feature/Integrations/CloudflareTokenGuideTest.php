<?php

use App\Models\Integration;
use App\Models\Workspace;
use App\Support\Integrations\Cloudflare\CloudflareTokenGuide as Guide;
use Illuminate\Support\Facades\Http;

/** What Cloudflare's create-token form reads out of a link. */
function cflareLink(string $url): array
{
    $parts = parse_url($url);
    parse_str($parts['query'], $query);

    return [
        'origin' => $parts['scheme'].'://'.$parts['host'].$parts['path'],
        'query' => $query,
        'keys' => json_decode($query['permissionGroupKeys'], true, 512, JSON_THROW_ON_ERROR),
    ];
}

test('the create-token link holds exactly the permissions of the base set, a name and nothing else', function () {
    $link = cflareLink(Guide::link([]));

    expect($link['origin'])->toBe('https://dash.cloudflare.com/profile/api-tokens')
        ->and(array_keys($link['query']))->toBe(['permissionGroupKeys', 'accountId', 'zoneId', 'name'])
        ->and($link['query']['name'])->toBe('ServerOS')
        ->and($link['query']['accountId'])->toBe('*')
        ->and($link['query']['zoneId'])->toBe('all')
        ->and($link['keys'])->toBe([
            ['key' => 'zone', 'type' => 'read'],
            ['key' => 'dns', 'type' => 'edit'],
            ['key' => 'cache', 'type' => 'purge'],
        ])
        ->and(Guide::byHand([]))->toBe([]);
});

test('the link is encoded the way Cloudflare documents it, and is never the account-owned link', function () {
    $url = Guide::link([Guide::SERVERLESS]);

    expect($url)->toContain('permissionGroupKeys=%5B%7B%22key%22%3A%22zone%22%2C%22type%22%3A%22read%22%7D')
        ->and($url)->toContain('&accountId=%2A&zoneId=all&name=ServerOS')
        ->and($url)->not->toContain('to=')
        ->and($url)->not->toContain(':account')
        ->and($url)->not->toContain(' ');
});

test('serverless apps add the Workers permissions to the link, and load balancers are left for the person to add by hand', function () {
    $serverless = cflareLink(Guide::link([Guide::SERVERLESS]));
    expect($serverless['keys'])->toBe([
        ['key' => 'zone', 'type' => 'read'],
        ['key' => 'dns', 'type' => 'edit'],
        ['key' => 'cache', 'type' => 'purge'],
        ['key' => 'workers_scripts', 'type' => 'edit'],
        ['key' => 'workers_routes', 'type' => 'edit'],
    ])->and(Guide::byHand([Guide::SERVERLESS]))->toBe([]);

    // Cloudflare's docs name no link key for these, and a key it doesn't know is dropped without a word.
    expect(cflareLink(Guide::link([Guide::LOAD_BALANCERS]))['keys'])->toBe(cflareLink(Guide::link([]))['keys'])
        ->and(Guide::byHand([Guide::LOAD_BALANCERS]))->toBe([
            'Account › Load Balancing: Monitors and Pools › Edit',
            'Zone › Load Balancers › Edit',
        ])
        ->and(Guide::byHand([Guide::LOAD_BALANCERS, Guide::SERVERLESS]))->toBe(Guide::byHand([Guide::LOAD_BALANCERS]));
});

test('every key in a link has a documented source, and every permission without one is listed to add by hand', function () {
    foreach (Guide::permissions() as $permission) {
        if ($permission['key'] !== null) {
            expect($permission['type'])->toBeIn(['edit', 'read', 'revoke', 'run', 'purge'])
                ->and($permission['source'])->toStartWith('https://developers.cloudflare.com/');
        } else {
            expect($permission['type'])->toBeNull()
                ->and($permission['source'])->toBeNull()
                ->and(Guide::byHand([Guide::LOAD_BALANCERS]))->toContain($permission['label']);
        }
    }
});

test('the prompt names the same permissions as the link, the by-hand list and the dialog, for every mix of extras', function () {
    $guide = Guide::guide();
    expect(array_keys($guide['variants']))->toBe(['', Guide::LOAD_BALANCERS, Guide::SERVERLESS, Guide::LOAD_BALANCERS.','.Guide::SERVERLESS])
        ->and(array_column($guide['extras'], 'key'))->toBe([Guide::LOAD_BALANCERS, Guide::SERVERLESS]);

    foreach ($guide['variants'] as $chosen => $variant) {
        $extras = $chosen === '' ? [] : explode(',', $chosen);
        $labels = array_column(Guide::for($extras), 'label');
        $listed = collect(explode("\n", $variant['prompt']))->filter(fn (string $line) => str_starts_with($line, '- '))->map(fn (string $line) => substr($line, 2))->values()->all();

        expect($variant['permissions'])->toBe($labels)
            ->and($listed)->toBe($labels)
            ->and($variant['link'])->toBe(Guide::link($extras))
            ->and($variant['hint'])->toBe(Guide::hint($extras))
            ->and($variant['byHand'])->toBe(Guide::byHand($extras))
            ->and($variant['account'])->toBe($extras !== []);

        // Every permission in the link is one the prompt and the list name too.
        foreach (cflareLink($variant['link'])['keys'] as $key) {
            $permission = collect(Guide::for($extras))->first(fn (array $p) => $p['key'] === $key['key'] && $p['type'] === $key['type']);
            expect($permission)->not->toBeNull()
                ->and($listed)->toContain($permission['label']);
        }
    }
});

test('the link starts the form on all zones, and the dialog says so and where to narrow it, for every mix of extras', function () {
    foreach (Guide::guide()['variants'] as $chosen => $variant) {
        $extras = $chosen === '' ? [] : explode(',', $chosen);
        $query = cflareLink($variant['link'])['query'];

        // Cloudflare's docs make zoneId and accountId required and name no value but all.
        expect($query['zoneId'])->toBe('all')
            ->and($query['accountId'])->toBe('*')
            ->and($variant['hint'])->toContain('set to all')
            ->and($variant['hint'])->toContain('all zones')
            ->and($variant['hint'])->toContain('Zone Resources')
            ->and($variant['hint'])->toContain('only the zones ServerOS may change')
            ->and($variant['hint'])->not->toContain('—');

        // With an account permission the form also starts on all accounts.
        if (Guide::needsAccount($extras)) {
            expect($variant['hint'])->toContain('all accounts and all zones')
                ->and($variant['hint'])->toContain('Under Account Resources, choose the account');
        } else {
            expect($variant['hint'])->not->toContain('account');
        }
    }

    app()->setLocale('de');
    expect(Guide::hint([]))->toContain('alle Zonen')->toContain('Zone Resources')
        ->and(Guide::hint([Guide::SERVERLESS]))->toContain('alle Konten und alle Zonen')->toContain('Account Resources');
});

test('the prompt asks for the right token and holds nothing private', function () {
    $prompt = Guide::prompt([Guide::LOAD_BALANCERS, Guide::SERVERLESS]);

    expect($prompt)->toContain('user API token')
        ->and($prompt)->toContain('“ServerOS”')
        ->and($prompt)->toContain('exactly these permissions')
        ->and($prompt)->toContain('Limit it to the zones ServerOS may change')
        ->and($prompt)->toContain('show me the plan and wait for my OK')
        ->and($prompt)->toContain('Show the token only to me')
        ->and($prompt)->toContain('Don’t ask me to paste an existing key or token into this chat')
        ->and($prompt)->not->toContain('—')
        ->and($prompt)->not->toContain(parse_url(config('app.url'), PHP_URL_HOST))
        ->and($prompt)->not->toMatch('/https?:\/\//')
        ->and($prompt)->not->toMatch('/[A-Za-z0-9_-]{32,}/');
});

test('with an extra the link asks for an account permission, so the prompt says which account too', function () {
    expect(Guide::needsAccount([]))->toBeFalse()
        ->and(Guide::needsAccount([Guide::LOAD_BALANCERS]))->toBeTrue()
        ->and(Guide::needsAccount([Guide::SERVERLESS]))->toBeTrue();

    expect(Guide::prompt([]))->toContain('Limit it to the zones ServerOS may change. Ask me which zones if you don’t know.')
        ->and(Guide::prompt([]))->not->toContain('account they are in')
        ->and(Guide::prompt([Guide::SERVERLESS]))->toContain('and to the account they are in. Ask me which zones and which account if you don’t know.')
        ->and(Guide::prompt([Guide::LOAD_BALANCERS]))->toContain('and to the account they are in');
});

test('the prompt is in the person’s language, with the permission names as Cloudflare writes them', function () {
    app()->setLocale('de');

    $prompt = Guide::prompt([]);

    expect($prompt)->toContain('Erstelle mir ein Cloudflare-API-Token')
        ->and($prompt)->toContain('- Zone › DNS › Edit');
});

test('the token field still wants a token of 20 to 200 characters with no spaces, and a bad one never reaches Cloudflare', function () {
    Http::fake();
    $workspace = Workspace::factory()->create();

    foreach (['short-token', str_repeat('a', 201), 'has a space in it 0123456789'] as $token) {
        $this->actingAs($workspace->owner)
            ->from($workspace->url('/integrations'))
            ->post($workspace->url('/integrations/connect/cloudflare'), ['credentials' => ['token' => $token]])
            ->assertSessionHasErrors('credentials.token');
    }

    $this->actingAs($workspace->owner)
        ->from($workspace->url('/integrations'))
        ->post($workspace->url('/integrations/connect/cloudflare'), ['credentials' => []])
        ->assertSessionHasErrors('credentials.token');

    Http::assertNothingSent();
    expect(Integration::query()->count())->toBe(0);
});

test('the Cloudflare connect form carries the guide next to a token field that is checked as before', function () {
    $workspace = Workspace::factory()->create();

    $props = $this->actingAs($workspace->owner)->get($workspace->url('/integrations'))->assertOk()->viewData('page')['props'];
    $field = $props['providers']['cloudflare']['fields'][0];

    expect($field)->toMatchArray([
        'key' => 'token',
        'secret' => true,
        'required' => true,
        'link' => 'https://dash.cloudflare.com/profile/api-tokens',
        'linkLabel' => 'Open Cloudflare API tokens',
        'tokenGuide' => Guide::guide(),
    ])->and($props['providers']['cloudflare']['fields'])->toHaveCount(1)
        ->and(collect($props['providers'])->except('cloudflare')->pluck('fields')->flatten(1)->pluck('tokenGuide')->filter()->all())->toBe([]);
});
