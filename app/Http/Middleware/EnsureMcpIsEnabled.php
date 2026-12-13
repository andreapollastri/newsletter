<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The MCP server can be switched off for a whole installation (NEWSLETTER_MCP_ENABLED): its
 * address then answers as if it were not there.
 */
class EnsureMcpIsEnabled
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('newsletter.mcp.enabled', true), 404);

        return $next($request);
    }
}
