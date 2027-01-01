<?php

namespace App\Http\Middleware;

use App\Models\Workspace;
use App\Support\Admin\Impersonation;
use App\Support\Audit\WorkspaceSignIns;
use App\Support\Stats\Visits;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RecordWorkspaceVisit
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $workspace = $request->route('workspace');
        $user = $request->user();
        if ($request->isMethod('GET') && $workspace instanceof Workspace && $user !== null
            && $response->isSuccessful() && ! Impersonation::active($request)) {
            Visits::record($workspace->id, $user->id);
            WorkspaceSignIns::opened($request, $workspace, $user);

            if (self::openedPage($request, $response)) {
                rescue(fn () => $user->rememberWorkspace($workspace));
            }
        }

        return $response;
    }

    /** A page somebody went to, not a refresh from a tab left open on another workspace. */
    private static function openedPage(Request $request, Response $response): bool
    {
        return ! $request->prefetch()
            && ! $request->headers->has('X-Inertia-Partial-Component')
            && ($response->headers->has('X-Inertia') || str_starts_with((string) $response->headers->get('Content-Type'), 'text/html'));
    }
}
