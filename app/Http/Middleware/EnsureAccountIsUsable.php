<?php

namespace App\Http\Middleware;

use App\Support\Settings;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs out suspended accounts and holds people who still owe a second factor on the page where
 * they can set one up (users who had email codes in 2.x, or everyone when the organisation requires it).
 */
class EnsureAccountIsUsable
{
    /** Routes that stay reachable while a second factor is being set up. */
    private const array SETUP_ROUTES = [
        'account.security', 'account.password', 'logout', 'two-factor.*', 'passkey.*', 'password.confirm*',
        'notifications.*', 'account.profile*',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return $next($request);
        }

        if ($user->isSuspended()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors(['email' => __('This account is suspended.')]);
        }

        $mustSetUp = $user->two_factor_setup_required
            || (Settings::bool('security.require_two_factor') && ! $user->hasSecondFactor());

        if ($mustSetUp && ! $request->routeIs(...self::SETUP_ROUTES)) {
            if ($user->hasSecondFactor()) {
                $user->forceFill(['two_factor_setup_required' => false])->saveQuietly();

                return $next($request);
            }

            return redirect()->route('account.security')->with('warning', __('Set up an authenticator app or a passkey to continue.'));
        }

        return $next($request);
    }
}
