<?php

namespace App\Http\Middleware;

use App\Support\UserLocale;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * The interface follows the signed-in user's language; guests get the best match for their browser.
 */
class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && UserLocale::isAllowed($user->locale)) {
            App::setLocale($user->locale);
        } else {
            App::setLocale(UserLocale::negotiateFromRequest($request));
        }

        return $next($request);
    }
}
