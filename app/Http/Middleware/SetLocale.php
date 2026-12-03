<?php

namespace App\Http\Middleware;

use App\Support\UserLocale;
use Closure;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * The application follows the language of the signed-in user. The public pages — sign-up,
 * unsubscribe, preferences, a message read on the web — follow the reader: the language they picked
 * there (`?lang=`), remembered for the visit, then their browser's. That holds for somebody who
 * happens to be signed in too: a member of staff looking at the Spanish sign-up page sees it in
 * Spanish, whatever the language of their account.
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
        $chosen = is_string($chosen) && UserLocale::isAllowed($chosen) ? $chosen : null;
        $account = $user !== null && UserLocale::isAllowed($user->locale) ? $user->locale : null;

        App::setLocale(match (true) {
            $this->isPublicPage($request) => $chosen ?? $account ?? UserLocale::negotiateFromRequest($request),
            default => $account ?? $chosen ?? UserLocale::negotiateFromRequest($request),
        });

        return $next($request);
    }

    /**
     * A page anybody can open: its route does not ask for a signed-in user.
     */
    private function isPublicPage(Request $request): bool
    {
        foreach ($request->route()?->gatherMiddleware() ?? [] as $middleware) {
            if (is_string($middleware) && ($middleware === 'auth' || str_starts_with($middleware, 'auth:') || str_starts_with($middleware, Authenticate::class))) {
                return false;
            }
        }

        return $request->route() !== null;
    }
}
