<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The addresses of the API without a version keep answering for the whole 3.x line. Each answer
 * says so, and points at the address that replaces it.
 */
class MarkDeprecatedApi
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('Deprecation', 'true');
        $response->headers->set('Link', '<'.url(preg_replace('#^/?api/#', 'api/v1/', $request->path()) ?? $request->path()).'>; rel="successor-version"');

        return $response;
    }
}
