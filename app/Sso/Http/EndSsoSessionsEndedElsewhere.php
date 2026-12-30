<?php

namespace App\Sso\Http;

use App\Sso\SsoSession;
use App\Sso\SsoSessionTracker;
use App\Support\Mobile\NativeApp;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EndSsoSessionsEndedElsewhere
{
    public function handle(Request $request, Closure $next): Response
    {
        $tracked = $request->hasSession() ? $request->session()->get(SsoSession::TRACKED) : null;
        if (! is_int($tracked) || ! SsoSessionTracker::ended($tracked)) {
            return $next($request);
        }

        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $login = NativeApp::signedOutUrl($request);
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => 'You were signed out by your identity provider.'], 401);
        }

        return $request->header('X-Inertia') ? response('', 409, ['X-Inertia-Location' => $login]) : redirect()->away($login);
    }
}
