<?php

namespace App\Http\Middleware;

use App\Support\Edition;
use App\Support\Workspaces\Dashboard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AllowWorkspacePasskeys
{
    public function handle(Request $request, Closure $next): Response
    {
        $domain = (string) config('app.domain');
        $host = strtolower($request->getHost());

        // Names under a self-hosted panel's can be apps: one mustn't get to use the panel's passkeys.
        $ours = ! Edition::selfHosted() && $domain !== '' && str_ends_with($host, '.'.$domain);

        if ($ours || Dashboard::on($request)) {
            config(['passkeys.allowed_origins' => array_values(array_unique([
                ...(array) config('passkeys.allowed_origins', []),
                $request->getSchemeAndHttpHost(),
            ]))]);
        }

        return $next($request);
    }
}
