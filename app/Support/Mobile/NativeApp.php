<?php

namespace App\Support\Mobile;

use Illuminate\Http\Request;

/** Whether a request comes from the ServerOS app on a phone, which adds its name to the browser's (mobile/ios). */
final class NativeApp
{
    public const string AGENT = 'ServerOSApp/';

    /** The address the browser hands a finished sign-in back to the app on. */
    public const string SCHEME = 'serveros';

    public static function is(Request $request): bool
    {
        return str_contains((string) $request->userAgent(), self::AGENT);
    }

    /** Where someone who isn't signed in goes: the main domain, or in the app this panel's own sign-in page, since it shows no other site. */
    public static function signedOutUrl(Request $request, string $path = '/login'): string
    {
        return self::is($request) ? url('/login') : rtrim((string) config('app.url'), '/').$path;
    }

    /** The list of all your workspaces: on the main domain, or in the app on this panel's own address, for the same reason. */
    public static function workspacesUrl(Request $request): string
    {
        $path = route('workspaces.index', absolute: false);

        return self::is($request) ? url($path) : rtrim((string) config('app.url'), '/').$path;
    }
}
