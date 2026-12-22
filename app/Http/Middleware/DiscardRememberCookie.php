<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, Cookie};
use Symfony\Component\HttpFoundation\Response;

final class DiscardRememberCookie
{
    public function handle(Request $request, Closure $next): Response
    {
        // The guard can restore a user before the controller or ApiSession runs.
        // Drop cookies from older releases before any authentication takes place.
        $name = Auth::getRecallerName();
        if (!$request->cookies->has($name)) return $next($request);

        $request->cookies->remove($name);
        $response = $next($request);
        if (!$request->is('api/auth/session')) {
            $response->headers->setCookie(Cookie::forget($name));
        }

        return $response;
    }
}
