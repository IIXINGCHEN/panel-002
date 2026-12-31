<?php

namespace App\Support\Auth;

use App\Http\Middleware\SetLocale;
use App\Support\Edition;
use App\Support\LastSignIn;
use App\Support\Workspaces\Dashboard;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * A self-hosted panel is on one address, and its cookies stay on it. They used to go to every name
 * under it too, from when each workspace had its own, so an app on blog.panel.example.com was sent the
 * sign-in of anyone who opened it. The session cookie has a new name, so one from then no longer works.
 */
final class PanelCookies
{
    private const array NAMES = ['XSRF-TOKEN', SetLocale::COOKIE, PasskeySignIn::COOKIE, LastSignIn::COOKIE, 'appearance'];

    /** As the panel starts, before anything reads the session's settings. */
    public static function keepToPanel(): void
    {
        // Cached settings have been through here already.
        if (! Edition::selfHosted() || config('session.shared') !== null) {
            return;
        }

        $panel = strtolower((string) config('app.domain'));
        $domain = config('session.domain');
        if (Dashboard::host() !== $panel) {
            // Workspaces on another name: signing in has to carry over to it.
            if (blank($domain) && str_ends_with(Dashboard::host(), '.'.$panel)) {
                config(['session.domain' => '.'.$panel]);
            }

            return;
        }

        $cookie = (string) config('session.cookie');
        // Browsers refuse a __Host- cookie from any other name, so an app can't plant one either.
        $prefix = config('session.secure') === true && config('session.path') === '/' ? '__Host-' : 'panel-';
        config([
            'session.shared' => ['cookie' => $cookie, 'domains' => array_values(array_unique(array_filter([$domain, '.'.$panel])))],
            'session.cookie' => $prefix.$cookie,
            'session.domain' => null,
        ]);
    }

    /**
     * What takes the old cookies out of a browser that hasn't been here since, so apps stop getting them
     * and they don't hide the new ones of the same name.
     *
     * @return list<Cookie>
     */
    public static function leftover(Request $request): array
    {
        $shared = config('session.shared');
        if (! is_array($shared) || $request->attributes->has('custom_domain') || $request->cookies->has((string) config('session.cookie'))) {
            return [];
        }

        $cookies = [];
        foreach (array_map(strval(...), $request->cookies->keys()) as $name) {
            if (! in_array($name, [$shared['cookie'], ...self::NAMES], true) && ! str_starts_with($name, 'remember_web_')) {
                continue;
            }
            foreach ($shared['domains'] as $domain) {
                $cookies[] = Cookie::create($name, null, 1, '/', $domain, $request->isSecure());
            }
        }

        return $cookies;
    }
}
