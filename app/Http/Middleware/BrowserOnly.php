<?php

namespace App\Http\Middleware;

use App\Support\Audit\AuditContext;
use App\Support\Extensions\Extensions;
use App\Support\Mobile\NativeApp;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the ServerOS app on a phone doesn't do, and says so: the pages a package names with
 * Extensions::browserOnly, and connecting another service, whose site opens outside the app and
 * can't come back to it.
 */
class BrowserOnly
{
    private const array CONNECTIONS = [
        'social.connect',
        'workspace.github.connect',
        'workspace.integrations.oauth',
        'workspace.integrations.discord.install',
    ];

    public function __construct(private Extensions $extensions) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! NativeApp::is($request)) {
            return $next($request);
        }

        $route = $request->route()?->getName();
        $connects = in_array($route, self::CONNECTIONS, true);
        $message = $connects
            ? 'You can’t connect this in the app yet. Use a browser on your computer.'
            : $this->extensions->browserOnlyMessage($route);
        if ($message === null) {
            return $next($request);
        }

        // Turned away, so there's nothing for the activity log.
        AuditContext::nothingChanged();

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => __($message)], 403);
        }
        if ($connects || ! $request->isMethodSafe()) {
            Inertia::flash('toast', ['type' => 'info', 'message' => __($message)]);

            return redirect()->to(url()->previous(route('dashboard')), $request->isMethodSafe() ? 302 : 303);
        }

        return Inertia::render('auth/BrowserOnly', ['message' => __($message)])->toResponse($request);
    }
}
