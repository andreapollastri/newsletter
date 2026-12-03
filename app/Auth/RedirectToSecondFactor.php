<?php

namespace App\Auth;

use App\Models\User;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable;
use Laravel\Fortify\Fortify;

/**
 * After the password: an authenticator app is asked for its code as Fortify does; without one, whoever
 * switched on codes by email is sent a code and asked for it. Bound in place of Fortify's own step.
 */
class RedirectToSecondFactor extends RedirectIfTwoFactorAuthenticatable
{
    public function handle($request, $next)
    {
        $user = $this->validateCredentials($request);

        if ($user instanceof User && $user->hasEnabledTwoFactorAuthentication()) {
            return $this->twoFactorChallengeResponse($request, $user);
        }

        if ($user instanceof User && $user->usesEmailCodes()) {
            if (! app(EmailCodes::class)->send($user, $request->session(), 'login')) {
                throw ValidationException::withMessages([Fortify::username() => __('Too many codes were asked for. Try again in a few minutes.')]);
            }

            $request->session()->put(['login.id' => $user->getKey(), 'login.remember' => $request->boolean('remember')]);

            return $request->wantsJson() ? response()->json(['two_factor' => true, 'email_code' => true]) : redirect()->route('email-code.show');
        }

        return $next($request);
    }
}
