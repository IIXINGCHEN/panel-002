<?php

use App\Models\AccountEvent;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Auth\GoogleTeamAccess;
use App\Support\Auth\PasskeySignIn;
use App\Support\Mobile\NativeApp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

const APP_AGENT = 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_6 like Mac OS X) AppleWebKit/605.1.15 ServerOSApp/1.0.0';

const APP_SECRET = 'app-secret-app-secret-app-secret-app-secret-0123';

function appChallenge(string $secret = APP_SECRET): string
{
    return rtrim(strtr(base64_encode(hash('sha256', $secret, true)), '+/', '-_'), '=');
}

function startAppSignIn(string $way = 'browser'): TestResponse
{
    return test()->get(route('app-sign-in.start', ['way' => $way, 'challenge' => appChallenge()]));
}

/** The code on the way back to the app, from the page load that sends it there. */
function appCode(TestResponse $response): string
{
    $to = (string) ($response->headers->get('Location') ?? $response->headers->get('X-Inertia-Location'));
    expect($to)->toStartWith(NativeApp::SCHEME.'://signed-in?code=');

    return substr($to, strlen(NativeApp::SCHEME.'://signed-in?code='));
}

/** The app's own web view: another session, with none of the browser's cookies. */
function inTheApp(string $code, string $secret = APP_SECRET): TestResponse
{
    test()->flushSession();
    auth()->guard('web')->logout();
    app('auth')->forgetGuards();

    return test()->withHeader('User-Agent', APP_AGENT)->get(route('app-sign-in.open', ['code' => $code, 'verifier' => $secret]));
}

test('starting needs the app’s challenge, and goes on to the way in it asked for', function () {
    config(['services.google.client_id' => 'id', 'services.google.client_secret' => 'secret']);

    $this->get(route('app-sign-in.start', ['way' => 'google']))->assertRedirect(route('login'))
        ->assertSessionHas('oauth_error', 'Update the ServerOS app, then try again.');
    $this->get(route('app-sign-in.start', ['way' => 'google', 'challenge' => 'short']))->assertSessionHas('oauth_error');
    $this->get('/app/sign-in/myspace?challenge='.appChallenge())->assertNotFound();

    startAppSignIn('google')->assertRedirect(route('oauth.redirect', ['provider' => 'google']))
        ->assertSessionHas('url.intended', route('app-sign-in.show'));
    startAppSignIn()->assertRedirect(route('login'));
});

test('someone who signs in for the app goes straight back to it, and the browser keeps nothing', function () {
    $user = User::factory()->create();
    startAppSignIn();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password', 'remember' => '1'])
        ->assertRedirect(route('app-sign-in.show'));
    $code = appCode($this->get(route('app-sign-in.show')));
    $this->assertGuest();
    expect(AccountEvent::query()->where('event', 'signout')->exists())->toBeFalse();

    inTheApp($code)->assertRedirect(route('dashboard'));
    $this->assertAuthenticatedAs($user);
});

test('a browser that was signed in already is asked first, and stays signed in', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    startAppSignIn('google')->assertRedirect(route('app-sign-in.show'));
    $this->get(route('app-sign-in.show'))->assertInertia(fn (Assert $page) => $page
        ->component('auth/OpenApp')->where('account.email', $user->email));

    $code = appCode($this->withHeader('X-Inertia', 'true')->post(route('app-sign-in.store'))->assertStatus(409));
    $this->assertAuthenticatedAs($user);
    $this->flushHeaders();

    inTheApp($code)->assertRedirect(route('dashboard'));
    $this->assertAuthenticatedAs($user);
});

test('they can pick another account, which signs the browser out and starts again', function () {
    $this->actingAs(User::factory()->create());
    startAppSignIn();

    $this->post(route('app-sign-in.other'))->assertRedirect(route('login'));
    $this->assertGuest();

    $other = User::factory()->create();
    $this->post(route('login.store'), ['email' => $other->email, 'password' => 'password'])->assertRedirect(route('app-sign-in.show'));
    inTheApp(appCode($this->get(route('app-sign-in.show'))));
    $this->assertAuthenticatedAs($other);
});

test('a code works once, only with the app’s secret, for a minute, and only in the app', function () {
    $user = User::factory()->create();
    $fresh = function () use ($user): string {
        $this->flushHeaders();
        $this->actingAs($user);
        startAppSignIn();

        return appCode($this->post(route('app-sign-in.store')));
    };

    inTheApp($fresh(), 'another-secret')->assertRedirect(route('login'));
    $this->assertGuest();

    $code = $fresh();
    inTheApp($code);
    $this->assertAuthenticated();
    inTheApp($code)->assertRedirect(route('login'));
    $this->assertGuest();

    $code = $fresh();
    $this->travel(61)->seconds();
    inTheApp($code)->assertRedirect(route('login'));
    $this->assertGuest();
    $this->travelBack();

    $code = $fresh();
    auth()->guard('web')->logout();
    $this->get(route('app-sign-in.open', ['code' => $code, 'verifier' => APP_SECRET]))->assertNotFound();
    $this->assertGuest();
});

test('waiting too long, or never having started, says to start again', function () {
    $this->get(route('app-sign-in.show'))->assertRedirect(route('login'))->assertSessionHas('oauth_error');

    $this->actingAs(User::factory()->create());
    startAppSignIn();
    $this->travel(16)->minutes();
    $this->post(route('app-sign-in.store'))->assertRedirect(route('login'))->assertSessionHas('oauth_error');
});

test('how they signed in goes along: Google’s domain and a passkey still count', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    startAppSignIn();
    session()->put([GoogleTeamAccess::VIA => 'google', GoogleTeamAccess::HD => 'acme.com', PasskeySignIn::VERIFIED => $user->id]);

    inTheApp(appCode($this->post(route('app-sign-in.store'))))
        ->assertSessionHas(GoogleTeamAccess::VIA, 'google')
        ->assertSessionHas(GoogleTeamAccess::HD, 'acme.com')
        ->assertSessionHas(PasskeySignIn::VERIFIED, $user->id)
        ->assertCookie(PasskeySignIn::COOKIE);
});

test('a suspended account isn’t let in through the app', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    startAppSignIn();
    $code = appCode($this->post(route('app-sign-in.store')));
    $user->forceFill(['suspended_at' => now()])->save();

    inTheApp($code)->assertRedirect(route('login'));
    $this->assertGuest();
});

test('the code is kept hashed', function () {
    $this->actingAs(User::factory()->create());
    startAppSignIn();
    $code = appCode($this->post(route('app-sign-in.store')));

    expect(Cache::get('app-sign-in:'.$code))->toBeNull()
        ->and(Cache::get('app-sign-in:'.hash('sha256', $code)))->toBeArray();
});

test('in the app, signed-out pages and signing out stay on the panel, and a browser goes to the main domain', function () {
    $workspace = Workspace::factory()->create();

    $this->get($workspace->url())->assertRedirect('https://serveros.test/login');
    $this->withHeader('User-Agent', APP_AGENT)->get($workspace->url())->assertRedirect(parse_url($workspace->url(), PHP_URL_SCHEME).'://'.parse_url($workspace->url(), PHP_URL_HOST).'/login');

    $this->actingAs($workspace->owner)->post(route('logout'))->assertRedirect(url('/login'));
    $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('nativeApp', true));

    $this->flushHeaders()->actingAs($workspace->owner)->post(route('logout'))->assertRedirect('https://serveros.test');
    $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('nativeApp', false));
});

test('a new owner goes to Home in the app, and to the welcome steps in a browser', function () {
    $workspace = Workspace::factory()->create(['onboarded_at' => null]);

    $this->actingAs($workspace->owner)->get($workspace->url())->assertRedirectContains('/welcome');
    $this->withHeader('User-Agent', APP_AGENT)->get($workspace->url())->assertOk();
});
