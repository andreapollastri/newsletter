<?php

namespace App\Http\Middleware;

use App\Models\SsoProvider;
use App\Sso\SsoSession;
use App\Support\Settings;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs out suspended accounts and holds people who still owe a second factor on the page where
 * they can set one up (everyone without one, when the organisation requires it). Keeps "last access" current.
 * Enforces "single sign-on only" for everyone but Administrators.
 */
class EnsureAccountIsUsable
{
    /** Routes that stay reachable while a second factor is being set up. */
    private const array SETUP_ROUTES = [
        'account.security', 'account.password', 'logout', 'two-factor.*', 'passkey.*', 'password.confirm*',
        'notifications.*', 'account.profile*', 'account.email-codes.*', 'account.passkeys.*',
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

        // With "single sign-on only", a session opened with a password or a passkey is accepted only
        // from Administrators: they are the way back in when the provider is down.
        if (SsoSession::of($request, $user) === null && ! $user->isAdministrator() && SsoProvider::isTheOnlyWayIn()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors(['sso' => __('Sign in with single sign-on.')]);
        }

        // A provider that answers for the second factor replaces ours for this session.
        $mustSetUp = ! SsoSession::trustsSecondFactor($request, $user)
            && ($user->two_factor_setup_required || (Settings::bool('security.require_two_factor') && ! $user->hasSecondFactor()));

        if ($mustSetUp && ! $request->routeIs(...self::SETUP_ROUTES)) {
            if ($user->hasSecondFactor()) {
                $user->forceFill(['two_factor_setup_required' => false])->saveQuietly();

                return $next($request);
            }

            return redirect()->route('account.security')->with('warning', __('Set up a second factor to continue: an authenticator app, a passkey or codes by email.'));
        }

        // "Last access" is the last time the person used the application, not only the last time they
        // typed a password: a session can last for weeks. Written at most every quarter of an hour.
        if ($user->last_login_at === null || $user->last_login_at->lt(now()->subMinutes(15))) {
            $user->newQuery()->toBase()->where('id', $user->id)->update(['last_login_at' => $now = now()]);
            $user->setAttribute('last_login_at', $now)->syncOriginalAttribute('last_login_at');
        }

        return $next($request);
    }
}
