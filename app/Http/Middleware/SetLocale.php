<?php

namespace App\Http\Middleware;

use App\Support\UserLocale;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * The interface follows the signed-in user's language; guests get the best match for their browser,
 * or the language they picked on a public page (`?lang=`), which is remembered for the visit.
 */
class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $asked = $request->query('lang');

        if (is_string($asked) && UserLocale::isAllowed($asked) && $request->hasSession()) {
            $request->session()->put('public_locale', $asked);
        }

        $chosen = $request->hasSession() ? $request->session()->get('public_locale') : null;

        App::setLocale(match (true) {
            $user !== null && UserLocale::isAllowed($user->locale) => $user->locale,
            is_string($chosen) && UserLocale::isAllowed($chosen) => $chosen,
            default => UserLocale::negotiateFromRequest($request),
        });

        return $next($request);
    }
}
