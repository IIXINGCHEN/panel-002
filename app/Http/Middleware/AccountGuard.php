<?php

namespace App\Http\Middleware;

use App\Support\Admin\Impersonation;
use App\Support\Audit\AuditContext;
use App\Support\Auth\SessionCutoff;
use App\Support\Extensions\Extensions;
use App\Support\Mobile\NativeApp;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class AccountGuard
{
    private const array NOT_WHILE_VIEWING_AS = [
        'mcp-terms.accept',
        'profile.update',
        'profile.destroy',
        'user-password.update',
        'security.edit',
        'password.confirm',
        'password.confirm.store',
        'passkey.confirm',
        'passkey.store',
        'passkey.registration-options',
        'passkey.destroy',
        'two-factor.enable',
        'two-factor.confirm',
        'two-factor.disable',
        'two-factor.qr-code',
        'two-factor.secret-key',
        'two-factor.recovery-codes',
        'two-factor.regenerate-recovery-codes',
        'social.connect',
        'social.disconnect',
        'oauth.callback',
        'app-sign-in.start',
        'app-sign-in.show',
        'app-sign-in.store',
        'app-sign-in.other',
        'sessions.destroy',
        'sessions.destroy-others',
        'workspace.domains.go',
    ];

    private const array KEYS = [
        'workspace.settings.mcp.keys.store',
        'workspace.settings.api.keys.store',
        'workspace.settings.scim.tokens.store',
        'mcp.oauth.approve',
    ];

    private const array CONNECTIONS = [
        'workspace.github.connect',
        'github.setup',
        'workspace.github.destroy',
    ];

    private const array WORKFLOWS = [
        'workspace.workflows.store',
        'workspace.workflows.update',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user?->suspended_at !== null && ! Impersonation::active($request)) {
            return $this->signOut($request, 'This account has been suspended. If you think that’s a mistake, email '.config('mail.support.address').'.');
        }

        if ($user !== null && ! Impersonation::active($request) && SessionCutoff::ended($request, $user)) {
            AuditContext::nothingChanged();

            return $this->signOut($request, 'You were signed out everywhere. Sign in again.', 401);
        }

        if (Impersonation::active($request) && Impersonation::impersonator($request) === null) {
            Impersonation::stop($request);

            return $this->signOut($request, 'Your View as session ended because your admin access was removed.');
        }

        $route = $request->route()?->getName();
        $offLimits = app(Extensions::class)->offLimitsMessage($route);
        if (Impersonation::active($request) && ($offLimits !== null || in_array($route, [...self::NOT_WHILE_VIEWING_AS, ...self::KEYS, ...self::CONNECTIONS, ...self::WORKFLOWS], true))) {
            $message = match (true) {
                $offLimits !== null => $offLimits,
                in_array($route, self::WORKFLOWS, true) => 'You’re viewing as this person, so saving workflows is off limits. They’d go on running as them.',
                in_array($route, self::KEYS, true) => 'You’re viewing as this person, so keys and apps that act as them are off limits.',
                in_array($route, self::CONNECTIONS, true) => 'You’re viewing as this person, so their GitHub connection is off limits.',
                $route === 'workspace.domains.go' => 'You’re viewing as this person, so their own domain is off limits: it would sign you in there as them, outside View as.',
                default => 'You’re viewing as this person, so their sign-in settings are off limits.',
            };

            if ($request->header('X-Inertia') && ! $request->isMethod('GET')) {
                Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

                return back();
            }

            abort(403, $message);
        }

        return $next($request);
    }

    private function signOut(Request $request, string $message, int $status = 403): Response
    {
        // A session cut off after a sign-out everywhere leaves the account's newer sessions and remember cookies alone.
        $status === 401 ? Auth::guard('web')->logoutCurrentDevice() : Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return $request->expectsJson()
            ? response()->json(['message' => $message], $status)
            : redirect()->to(NativeApp::signedOutUrl($request))->with('status', $message);
    }
}
