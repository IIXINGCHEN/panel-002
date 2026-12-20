<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Whether the panel can serve a page, for the restarting screen to ask while a
 * machine restarts. Laravel's own /up can't do it: on the panel's address a
 * workspace slug of "up" is valid, so the workspace route answers it. This one
 * answers on any host with no session and no sign-in, and touches the database
 * once, so "OK" means the panel is back and not just its web server.
 *
 * The path starts with an underscore on purpose: workspace slugs and a status
 * page's path on a custom domain both start with a letter or a number, so
 * nothing anyone saved can sit on it. ResolveCustomDomain lets it through
 * untouched on every host.
 */
class PanelHealthController extends Controller
{
    public const string PATH = '/_health';

    public function __invoke(): JsonResponse
    {
        try {
            DB::select('select 1');
        } catch (Throwable) {
            return response()->json(['ok' => false], 503)->header('Cache-Control', 'no-store');
        }

        return response()->json(['ok' => true])->header('Cache-Control', 'no-store');
    }
}
