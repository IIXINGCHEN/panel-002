<?php

namespace App\Http\Middleware;

use App\Support\Auth\PanelCookies;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DropSharedCookies
{
    public function handle(Request $request, Closure $next): Response
    {
        $old = PanelCookies::leftover($request);
        $response = $next($request);
        if ($old === []) {
            return $response;
        }

        // The old ones go first: what this response sets comes after and stays.
        $new = $response->headers->getCookies();
        $response->headers->remove('Set-Cookie');
        foreach ([...$old, ...$new] as $cookie) {
            $response->headers->setCookie($cookie);
        }

        return $response;
    }
}
