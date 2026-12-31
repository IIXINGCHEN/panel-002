<?php

use App\Http\Middleware\AllowWorkspacePasskeys;
use App\Models\User;
use App\Support\Auth\PanelCookies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/** A self-hosted panel's settings as it starts. */
function panelStarts(array $config = []): void
{
    config([
        'serveros.edition' => 'self-hosted', 'serveros.dashboard_domain' => null,
        'app.url' => 'https://panel.acme.io', 'app.domain' => 'panel.acme.io',
        'session.cookie' => 'serveros-session', 'session.domain' => '.panel.acme.io', 'session.secure' => true, 'session.path' => '/', 'session.shared' => null,
        ...$config,
    ]);
    PanelCookies::keepToPanel();
}

/** @return list<array{string, string|null, bool}> each cookie's name and domain, and whether it takes the cookie away */
function cookiesSet(Response $response): array
{
    return array_map(fn (Cookie $c) => [$c->getName(), $c->getDomain(), $c->isCleared()], $response->headers->getCookies());
}

test('a self-hosted panel keeps its sign-in to its own address', function () {
    panelStarts();
    expect(config('session.cookie'))->toBe('__Host-serveros-session')->and(config('session.domain'))->toBeNull();

    $user = User::factory()->create(['password' => 'a-long-password-1']);
    $response = $this->post('https://panel.acme.io/login', ['email' => $user->email, 'password' => 'a-long-password-1', 'remember' => 'on'])->assertRedirect();
    $this->assertAuthenticatedAs($user);
    $set = collect(cookiesSet($response->baseResponse));
    expect($set->pluck(0))->toContain('__Host-serveros-session', 'XSRF-TOKEN')
        ->and($set->contains(fn (array $c) => str_starts_with($c[0], 'remember_web_')))->toBeTrue()
        ->and($set->pluck(1)->filter()->all())->toBe([]);
});

test('settings that were cached are left as they are', function () {
    panelStarts();
    $cached = config('session');
    PanelCookies::keepToPanel();
    expect(config('session'))->toBe($cached);
});

test('without HTTPS the cookie still has a name of its own, one the browser takes', function () {
    panelStarts(['session.secure' => null]);
    expect(config('session.cookie'))->toBe('panel-serveros-session')->and(config('session.domain'))->toBeNull();
});

test('serveros.com, and a panel whose workspaces open on another name, still share the sign-in', function (array $config, ?string $domain) {
    panelStarts($config);
    expect(config('session.cookie'))->toBe('serveros-session')->and(config('session.domain'))->toBe($domain)->and(config('session.shared'))->toBeNull();
})->with([
    'serveros.com' => [['serveros.edition' => 'cloud', 'session.domain' => '.acme.io'], '.acme.io'],
    'a name under the panel’s' => [['serveros.dashboard_domain' => 'cloud.panel.acme.io', 'session.domain' => ''], '.panel.acme.io'],
    'a name beside it' => [['serveros.dashboard_domain' => 'cloud.acme.io', 'session.domain' => '.acme.io'], '.acme.io'],
]);

test('the first visit takes the old cookies away, before it sets new ones', function () {
    panelStarts();
    User::factory()->create();
    $old = ['serveros-session' => 'x', 'XSRF-TOKEN' => 'x', 'remember_web_59ba36' => 'x', 'locale' => 'de', 'last_sign_in' => 'x', 'sidebar_state' => 'true'];
    $set = cookiesSet($this->withUnencryptedCookies($old)->get('https://panel.acme.io/login')->assertOk()->baseResponse);

    expect(array_slice($set, 0, 5))->toBe([
        ['serveros-session', '.panel.acme.io', true],
        ['XSRF-TOKEN', '.panel.acme.io', true],
        ['remember_web_59ba36', '.panel.acme.io', true],
        ['locale', '.panel.acme.io', true],
        ['last_sign_in', '.panel.acme.io', true],
    ])->and(array_slice($set, 5))->toContain(['XSRF-TOKEN', null, false], ['__Host-serveros-session', null, false])
        ->and(collect($set)->pluck(0))->not->toContain('sidebar_state');

    // From then on there's nothing to take away.
    $again = $this->withUnencryptedCookies([...$old, '__Host-serveros-session' => 'x'])->get('https://panel.acme.io/login');
    expect(collect(cookiesSet($again->baseResponse))->where(2, true)->all())->toBe([]);
});

test('a form left open over the update takes them away too', function () {
    panelStarts();
    $request = Request::create('https://panel.acme.io/login', 'POST', cookies: ['XSRF-TOKEN' => 'x', 'serveros-session' => 'x']);
    expect(collect(PanelCookies::leftover($request))->map(fn (Cookie $c) => $c->getName())->all())->toBe(['XSRF-TOKEN', 'serveros-session']);

    $request->attributes->set('custom_domain', 'ops.other.io');
    expect(PanelCookies::leftover($request))->toBe([]);
});

test('a wider name it was set to before is cleared as well', function () {
    panelStarts(['session.domain' => '.acme.io']);
    $request = Request::create('https://panel.acme.io/login', cookies: ['XSRF-TOKEN' => 'x']);
    expect(collect(PanelCookies::leftover($request))->map(fn (Cookie $c) => $c->getDomain())->all())->toBe(['.acme.io', '.panel.acme.io']);
});

test('“remember me” from before stops working on a self-hosted panel, and only there', function () {
    $migration = require database_path('migrations/2027_01_30_000000_end_remembered_sign_ins_on_self_hosted.php');
    $user = User::factory()->create(['remember_token' => 'kept']);
    $token = fn () => DB::table('users')->where('id', $user->id)->value('remember_token');

    config(['serveros.edition' => 'cloud']);
    $migration->up();
    expect($token())->toBe('kept');

    panelStarts(['serveros.dashboard_domain' => 'cloud.acme.io', 'session.domain' => '.acme.io']);
    $migration->up();
    expect($token())->toBe('kept');

    panelStarts();
    $migration->up();
    expect($token())->toBeNull();
});

test('a name under a self-hosted panel’s can’t use the panel’s passkeys', function () {
    panelStarts(['passkeys.allowed_origins' => ['https://panel.acme.io']]);
    (new AllowWorkspacePasskeys)->handle(Request::create('https://blog.panel.acme.io/login'), fn () => new Response);
    expect(config('passkeys.allowed_origins'))->toBe(['https://panel.acme.io']);
});
