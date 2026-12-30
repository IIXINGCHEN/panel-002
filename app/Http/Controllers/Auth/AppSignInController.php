<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\SocialAccount;
use App\Models\User;
use App\Support\Audit\NotAudited;
use App\Support\Auth\GoogleTeamAccess;
use App\Support\Auth\PasskeySignIn;
use App\Support\Extensions\Extensions;
use App\Support\LastSignIn;
use App\Support\Mobile\NativeApp;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signing in to the ServerOS app with Google, GitHub, a passkey or SSO, which need a real browser.
 *
 * The app opens start() in the phone's browser with a challenge: the hash of a secret it keeps. The
 * sign-in happens there as it would on any page, then the app gets a one-time code on its own address
 * and trades it, with its secret, for a session (open). A browser that was signed in already is asked
 * first whether that's the account to use (show). A code is no use to anyone without the secret, works
 * once, and only for a minute (PKCE, as RFC 8252 has it for apps).
 */
class AppSignInController extends Controller
{
    /** The panel's own sign-in page, for a passkey or SSO. */
    public const string BROWSER = 'browser';

    private const string SESSION = 'app_sign_in';

    private const int MINUTES = 15;

    private const int CODE_SECONDS = 60;

    public function start(Request $request, string $way): RedirectResponse
    {
        $challenge = $request->query('challenge');
        if (! is_string($challenge) || preg_match('/^[A-Za-z0-9_-]{43}$/', $challenge) !== 1) {
            return $this->failed('Update the ServerOS app, then try again.');
        }

        $request->session()->put(self::SESSION, [
            'challenge' => $challenge,
            'at' => now()->getTimestamp(),
            // Already signed in to this browser, so that sign-in stays when the app has its own.
            'kept' => $request->user() !== null,
        ]);

        return $request->user() === null ? $this->signIn($request, $way) : redirect()->route('app-sign-in.show');
    }

    /** Signed in. Someone who just did so for the app goes straight to it; a browser that already was is asked. */
    public function show(Request $request): InertiaResponse|Response
    {
        $waiting = $this->waiting($request);
        $user = $request->user();

        return match (true) {
            $waiting === null => $this->failed('That sign-in took too long. Start again from the app.'),
            $user === null => $this->signIn($request, self::BROWSER),
            ! $waiting['kept'] => $this->handOver($request, $user, $waiting),
            default => Inertia::render('auth/OpenApp', ['account' => ['name' => $user->name, 'email' => $user->email]]),
        };
    }

    #[NotAudited('Hands a sign-in that is already in the record to the app')]
    public function store(Request $request): Response
    {
        $waiting = $this->waiting($request);
        $user = $request->user();

        return $waiting === null || $user === null
            ? $this->failed('That sign-in took too long. Start again from the app.')
            : $this->handOver($request, $user, $waiting);
    }

    /** @param  array{challenge: string, at: int, kept: bool}  $waiting */
    private function handOver(Request $request, User $user, array $waiting): Response
    {
        $carried = [];
        foreach (app(Extensions::class)->signInHooks() as $hooks) {
            $carried = [...$carried, ...$hooks->handoff($request)];
        }
        $code = Str::random(64);
        Cache::put(self::key($code), [
            ...$carried,
            'user' => $user->id,
            'challenge' => $waiting['challenge'],
            'via' => $request->session()->get(GoogleTeamAccess::VIA),
            'hd' => $request->session()->get(GoogleTeamAccess::HD),
            'passkey' => PasskeySignIn::verified($request, $user),
        ], self::CODE_SECONDS);

        if ($waiting['kept']) {
            $request->session()->forget(self::SESSION);
        } else {
            $this->leave($request);
        }

        // A full page load, which is what the phone watches for.
        return Inertia::location(NativeApp::SCHEME.'://signed-in?code='.$code);
    }

    /** The browser is signed in as someone else: out of that, and start again. */
    #[NotAudited('Signs this browser out, to sign in as someone else')]
    public function other(Request $request): RedirectResponse
    {
        $waiting = $this->waiting($request);
        if ($waiting === null) {
            return $this->failed('That sign-in took too long. Start again from the app.');
        }

        $this->signOut($request);
        $request->session()->put(self::SESSION, [...$waiting, 'kept' => false]);

        return $this->signIn($request, self::BROWSER);
    }

    /** In the app: the code and the app's secret, for a session of its own. */
    public function open(Request $request): RedirectResponse
    {
        // A browser sent here by someone else's link must not end up in that person's account.
        abort_unless(NativeApp::is($request), 404);

        $code = $request->query('code');
        $secret = $request->query('verifier');
        $sent = is_string($code) && is_string($secret) ? Cache::pull(self::key($code)) : null;
        if (! is_array($sent) || ! hash_equals((string) $sent['challenge'], self::challenge((string) $secret))) {
            return $this->failed('That sign-in took too long. Try again.');
        }
        $user = User::query()->whereKey($sent['user'])->first();
        if ($user === null || $user->suspended_at !== null) {
            return $this->failed('We couldn’t sign you in. Try again.');
        }

        if ($request->user() !== null && ! $request->user()->is($user)) {
            $this->signOut($request);
        }
        $via = is_string($sent['via'] ?? null) ? $sent['via'] : null;
        // An SSO sign-in lasts as long as the company says, so it's never remembered past that.
        Auth::guard('web')->login($user, remember: $via !== 'sso');
        $request->session()->regenerate();
        $request->session()->put(array_filter([
            GoogleTeamAccess::VIA => $via,
            GoogleTeamAccess::HD => is_string($sent['hd'] ?? null) ? $sent['hd'] : null,
            PasskeySignIn::VERIFIED => ($sent['passkey'] ?? false) === true ? $user->id : null,
        ]));
        foreach (app(Extensions::class)->signInHooks() as $hooks) {
            $hooks->receiveHandoff($request, $sent, $user);
        }
        // A passkey counts as two-factor, and goes on counting once remember me signs them back in.
        PasskeySignIn::signedIn($user, ($sent['passkey'] ?? false) === true ? 'passkey' : 'app');
        if ($via !== null) {
            LastSignIn::remember($via);
        }

        return redirect()->intended(route('dashboard'));
    }

    private function signIn(Request $request, string $way): RedirectResponse
    {
        $request->session()->put('url.intended', route('app-sign-in.show'));

        return in_array($way, SocialAccount::enabled(), true)
            ? redirect()->route('oauth.redirect', ['provider' => $way])
            : redirect()->route('login');
    }

    /** @return array{challenge: string, at: int, kept: bool}|null */
    private function waiting(Request $request): ?array
    {
        $waiting = $request->session()->get(self::SESSION);
        if (! is_array($waiting) || ! is_string($waiting['challenge'] ?? null) || ! is_int($waiting['at'] ?? null)
            || $waiting['at'] < now()->subMinutes(self::MINUTES)->getTimestamp()) {
            return null;
        }

        return ['challenge' => $waiting['challenge'], 'at' => $waiting['at'], 'kept' => ($waiting['kept'] ?? true) === true];
    }

    private function signOut(Request $request): void
    {
        $guard = Auth::guard('web');
        if ($guard instanceof SessionGuard) {
            $guard->logoutCurrentDevice();
        }
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    /** Out of this browser without a sign-out in the account's history: the sign-in goes on, in the app. */
    private function leave(Request $request): void
    {
        $guard = Auth::guard('web');
        if ($guard instanceof SessionGuard) {
            Cookie::queue(Cookie::forget($guard->getRecallerName(), '/', config('session.domain')));
            $guard->forgetUser();
        }
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    private function failed(string $message): RedirectResponse
    {
        return redirect()->route('login')->with('oauth_error', __($message));
    }

    private static function challenge(string $secret): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $secret, true)), '+/', '-_'), '=');
    }

    private static function key(string $code): string
    {
        return 'app-sign-in:'.hash('sha256', $code);
    }
}
