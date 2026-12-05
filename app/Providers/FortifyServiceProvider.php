<?php

namespace App\Providers;

use App\Actions\Fortify\ResetUserPassword;
use App\Auth\RedirectToSecondFactor;
use App\Auth\SecondFactor;
use App\Http\Responses\LogoutResponse;
use App\Models\SsoProvider;
use App\Models\User;
use App\Sso\SsoSession;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(LogoutResponseContract::class, LogoutResponse::class);
    }

    public function boot(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);

        // Suspended accounts and invitations that were never accepted cannot sign in.
        Fortify::authenticateUsing(function (Request $request): ?User {
            $user = User::query()->where('email', (string) $request->input('email'))->first();

            if ($user === null
                || $user->isSuspended()
                || $user->password === null
                || ! Hash::check((string) $request->input('password'), $user->password)) {
                return null;
            }

            // With "single sign-on only", passwords are kept for Administrators alone.
            if (SsoProvider::isTheOnlyWayIn() && ! $user->isAdministrator()) {
                return null;
            }

            return $user;
        });

        // The step after the password also knows about codes by email.
        $this->app->bind(RedirectIfTwoFactorAuthenticatable::class, RedirectToSecondFactor::class);

        $this->configureViews();
        $this->configureRateLimiting();
    }

    private function configureViews(): void
    {
        Fortify::loginView(function (Request $request) {
            $providers = SsoProvider::usable();
            $ssoOnly = SsoProvider::isTheOnlyWayIn();

            return Inertia::render('auth/login', [
                'status' => $request->session()->get('status'),
                'providers' => $providers->map(fn (SsoProvider $provider): array => [
                    'slug' => $provider->slug,
                    'name' => $provider->name,
                    'preset' => $provider->preset,
                ])->values(),
                'ssoOnly' => $ssoOnly,
                // The way in for Administrators when the provider is unavailable.
                'passwordSignIn' => ! $ssoOnly || $request->boolean('local'),
            ]);
        });

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/forgot-password', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/reset-password', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        // Whoever also switched on codes by email can ask for one when the app is not at hand.
        Fortify::twoFactorChallengeView(function (Request $request) {
            $methods = ($user = User::query()->find($request->session()->get('login.id'))) === null ? [] : SecondFactor::methods($user);

            return Inertia::render('auth/two-factor-challenge', [
                'authenticatorApp' => in_array(SecondFactor::APP, $methods, true),
                'passkeys' => in_array(SecondFactor::PASSKEY, $methods, true),
                'emailCodes' => in_array(SecondFactor::EMAIL, $methods, true),
            ]);
        });

        Fortify::confirmPasswordView(fn (Request $request) => Inertia::render('auth/confirm-password', [
            'provider' => ($session = SsoSession::of($request, $request->user())) === null ? null : [
                'slug' => $session['provider'],
                'name' => $session['name'],
            ],
        ]));
    }

    private function configureRateLimiting(): void
    {
        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower((string) $request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('two-factor', fn (Request $request) => Limit::perMinute(5)->by($request->session()->get('login.id')));

        RateLimiter::for('passkeys', fn (Request $request) => Limit::perMinute(10)->by(
            ($request->input('credential.id') ?: $request->session()->getId()).'|'.$request->ip(),
        ));
    }
}
