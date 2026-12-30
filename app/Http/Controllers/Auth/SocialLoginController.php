<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Workspaces\CreateWorkspace;
use App\Http\Controllers\Controller;
use App\Listeners\RecordAccountEvents;
use App\Models\AccountEvent;
use App\Models\SocialAccount;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\Auth\GoogleIdToken;
use App\Support\Auth\GoogleTeamAccess;
use App\Support\Auth\SignUps;
use App\Support\Extensions\Extensions;
use App\Support\ProviderAvatar;
use App\Support\TeamPush;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Laravel\Fortify\Fortify;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Contracts\User as ProviderUser;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as SocialiteUser;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirect;
use Throwable;

class SocialLoginController extends Controller
{
    public const string GOOGLE_DOMAIN_HINT = 'oauth.google_hd_hint';

    public function __construct(private CreateWorkspace $createWorkspace) {}

    public function redirect(Request $request, string $provider): SymfonyRedirect
    {
        if (! in_array($provider, SocialAccount::enabled(), true)) {
            return $this->failed('That sign-in option isn’t available yet.');
        }

        $driver = $this->driver($request, $provider);

        $hint = $request->session()->pull(self::GOOGLE_DOMAIN_HINT);
        if ($provider === 'google' && is_string($hint) && $hint !== '' && $driver instanceof AbstractProvider) {
            $driver->with(['hd' => $hint]);
        }

        return $driver->redirect();
    }

    public function connect(Request $request, string $provider): SymfonyRedirect
    {
        if (! in_array($provider, SocialAccount::enabled(), true)) {
            return $this->backToSettings($request, 'error', 'That sign-in option isn’t available yet.');
        }

        $request->session()->put('oauth.connect', [
            'provider' => $provider,
            'return' => $this->settingsUrl($request),
        ]);

        return $this->driver($request, $provider)->redirect();
    }

    /**
     * Google and GitHub only send people back to an address they know, which is the main domain's. A
     * sign-in that starts somewhere else the session covers, like the dashboard's own domain, ends there.
     */
    private function driver(Request $request, string $provider): Provider
    {
        $driver = Socialite::driver($provider);
        $main = rtrim((string) config('app.url'), '/');
        $shared = '.'.ltrim(strtolower((string) config('session.domain')), '.');
        $covered = fn (string $host): bool => $shared !== '.' && str_ends_with('.'.strtolower($host), $shared);

        if ($driver instanceof AbstractProvider && $covered($request->getHost()) && $covered((string) parse_url($main, PHP_URL_HOST))) {
            $driver->redirectUrl($main.route('oauth.callback', ['provider' => $provider], absolute: false));
        }

        return $driver;
    }

    #[Audited]
    public function disconnect(Request $request, string $provider): RedirectResponse
    {
        $user = $request->user();
        $account = $user->socialAccounts()->where('provider', $provider)->firstOrFail();
        $waysIn = $user->socialAccounts()->count() + ($user->password_set_at !== null ? 1 : 0);

        if ($waysIn <= 1) {
            AuditContext::nothingChanged();
            Inertia::flash('toast', ['type' => 'error', 'message' => 'Set a password or connect another account first, so you can still sign in.']);

            return back();
        }

        $account->delete();
        AccountEvent::record($user, 'social.disconnected', ['provider' => $provider]);
        Inertia::flash('toast', ['type' => 'success', 'message' => $this->label($provider).' disconnected.']);

        return back();
    }

    public function callback(Request $request, string $provider): RedirectResponse
    {
        if (! in_array($provider, SocialAccount::enabled(), true)) {
            return $this->failed('That sign-in option isn’t available yet.');
        }

        $connecting = null;
        if ($request->user() !== null) {
            $connecting = $request->session()->pull('oauth.connect');
            if (! is_array($connecting) || ($connecting['provider'] ?? null) !== $provider) {
                return redirect()->intended(Fortify::redirects('login'));
            }
        }

        try {
            $account = Socialite::driver($provider)->user();
        } catch (Throwable $e) {
            if (! $e instanceof InvalidStateException && $request->filled('code')) {
                report($e);
            }

            return $connecting !== null
                ? $this->toSettings($connecting, 'error', 'We couldn’t connect '.$this->label($provider).'. Try again?')
                : $this->failed('We couldn’t sign you in with '.$this->label($provider).'. Try again?');
        }

        if ($connecting !== null) {
            return $this->link($request->user(), $provider, $account, $connecting);
        }

        return $this->signIn($request, $provider, $account);
    }

    public function credential(Request $request, GoogleIdToken $tokens, string $provider): RedirectResponse
    {
        if (! SocialAccount::googleIdentityButton()) {
            return $this->failed('That sign-in option isn’t available yet.');
        }

        $credential = $request->input('credential');
        $claims = is_string($credential) ? $tokens->claims($credential) : null;
        if ($claims === null) {
            return $this->failed('We couldn’t sign you in with '.$this->label($provider).'. Try again?');
        }

        $account = (new SocialiteUser)->setRaw($claims)->map([
            'id' => $claims['sub'],
            'name' => $claims['name'] ?? null,
            'email' => $claims['email'],
            'avatar' => $claims['picture'] ?? null,
        ]);

        return $this->signIn($request, $provider, $account);
    }

    private function signIn(Request $request, string $provider, ProviderUser $account): RedirectResponse
    {
        $email = Str::lower(trim((string) $account->getEmail()));
        if ($email === '' || ! $this->emailVerified($provider, $account)) {
            return $this->failed('Your '.$this->label($provider).' account needs a verified email address.');
        }

        $user = SocialAccount::query()
            ->where('provider', $provider)
            ->where('provider_id', (string) $account->getId())
            ->first()?->user;

        $existing = $user ?? User::query()->whereRaw('lower(email) = ?', [$email])->orderBy('id')->first();
        foreach (app(Extensions::class)->signInHooks() as $hooks) {
            if (($refused = $hooks->refuseSocialSignIn($request, $existing, $email)) !== null) {
                return $this->failed($refused);
            }
        }

        if ($user === null) {
            if ($existing !== null && $existing->email_verified_at === null) {
                return $this->failed('There’s already an account with this email, but its email was never confirmed. Sign in with your password, or reset it, then connect '.$this->label($provider).' from your settings.');
            }
            if ($existing === null && ! SignUps::allows($email, $provider === 'google' ? GoogleTeamAccess::verifiedDomain($account) : null)) {
                return $this->failed(SignUps::CLOSED);
            }

            $user = DB::transaction(function () use ($existing, $account, $provider, $email): User {
                $user = $existing ?? $this->createUser($account, $email);
                $user->socialAccounts()->create([
                    'provider' => $provider,
                    'provider_id' => (string) $account->getId(),
                    'email' => $email,
                ]);

                return $user;
            });
        }

        if ($user->suspended_at !== null) {
            return $this->failed('This account has been suspended. If you think that’s a mistake, email '.config('mail.support.address').'.');
        }

        ProviderAvatar::apply($user, $account->getAvatar());

        $hd = $provider === 'google' ? GoogleTeamAccess::verifiedDomain($account) : null;
        $hd !== null
            ? $request->session()->put(GoogleTeamAccess::PENDING_HD, $hd)
            : $request->session()->forget(GoogleTeamAccess::PENDING_HD);

        if ($user->hasEnabledTwoFactorAuthentication()) {
            $request->session()->put(['login.id' => $user->getKey(), 'login.remember' => true, RecordAccountEvents::VIA => $provider]);

            return redirect()->route('two-factor.login');
        }

        Auth::login($user, remember: true);
        $request->session()->regenerate();

        return redirect()->intended(Fortify::redirects('login'));
    }

    /** @param  array{provider: string, return?: string}  $connecting */
    private function link(User $user, string $provider, ProviderUser $account, array $connecting): RedirectResponse
    {
        $label = $this->label($provider);
        $existing = SocialAccount::query()->where('provider', $provider)->where('provider_id', (string) $account->getId())->first();

        if ($existing !== null && $existing->user_id !== $user->id) {
            return $this->toSettings($connecting, 'error', "That {$label} account is connected to another ServerOS account.");
        }
        if ($existing === null && $user->socialAccounts()->where('provider', $provider)->exists()) {
            return $this->toSettings($connecting, 'error', "You already have a {$label} account connected. Disconnect it first.");
        }

        if ($existing === null) {
            $user->socialAccounts()->create([
                'provider' => $provider,
                'provider_id' => (string) $account->getId(),
                'email' => Str::lower(trim((string) $account->getEmail())) ?: null,
            ]);
            AccountEvent::record($user, 'social.connected', ['provider' => $provider]);
        }

        return $this->toSettings($connecting, 'success', "{$label} connected. You can sign in with it now.");
    }

    /** @param  array{provider: string, return?: string}  $connecting */
    private function toSettings(array $connecting, string $type, string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => $type, 'message' => $message]);

        return redirect()->to($connecting['return'] ?? route('security.edit'));
    }

    private function backToSettings(Request $request, string $type, string $message): RedirectResponse
    {
        return $this->toSettings(['provider' => '', 'return' => $this->settingsUrl($request)], $type, $message);
    }

    private function settingsUrl(Request $request): string
    {
        $previous = (string) url()->previous();
        $host = (string) parse_url($previous, PHP_URL_HOST);
        $domain = (string) config('app.domain');

        return $host !== '' && ($host === $domain || str_ends_with($host, '.'.$domain)) && str_contains($previous, '/settings/security')
            ? $previous
            : route('security.edit');
    }

    private function createUser(ProviderUser $account, string $email): User
    {
        $name = trim((string) ($account->getName() ?: $account->getNickname() ?: Str::before($email, '@')));

        $user = User::create([
            'name' => Str::limit($name, 255, ''),
            'email' => $email,
            'password' => Str::random(64),
        ]);
        $user->forceFill([
            'email_verified_at' => now(),
            'dashboard_design' => User::NEW_ACCOUNT_DASHBOARD,
        ])->save();

        $extensions = app(Extensions::class);
        $extensions->signedUp(request(), $user);

        $this->createWorkspace->create($user);

        $from = $extensions->signUpSource($user);
        TeamPush::send('New signup', 'A new user signed up with a social login'.($from !== null ? " from {$from}" : ''), TeamPush::admin('admin.users'), 'wave');

        request()->session()->put('celebrate_trial', true);

        return $user;
    }

    private function emailVerified(string $provider, ProviderUser $account): bool
    {
        if ($provider !== 'google') {
            return true;
        }

        $raw = method_exists($account, 'getRaw') ? $account->getRaw() : [];

        return ($raw['email_verified'] ?? $raw['verified_email'] ?? false) === true;
    }

    private function label(string $provider): string
    {
        return $provider === 'github' ? 'GitHub' : 'Google';
    }

    private function failed(string $message): RedirectResponse
    {
        return redirect()->route('login')->with('oauth_error', $message);
    }
}
