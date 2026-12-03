<?php

namespace App\Providers;

use App\Audit\AccessEventSubscriber;
use App\Http\Controllers\L5SwaggerController;
use App\Mail\RecordProviderMessageId;
use App\Sso\EndProviderSession;
use App\Support\Settings;
use App\Support\Timezones;
use App\Updates\Updater;
use App\Updates\UpdateState;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use L5Swagger\Http\Controllers\SwaggerController;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(SwaggerController::class, L5SwaggerController::class);
        $this->app->singleton(Updater::class, fn (): Updater => new Updater(new UpdateState((string) config('updates.state'))));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Password::defaults(fn (): Password => Password::min(8)
            ->mixedCase()
            ->numbers()
            ->symbols()
            ->uncompromised(),
        );

        // Every public subscribe request may send a confirmation email: cap per client and per address.
        // Per token, so that one integration cannot use up what the others are allowed.
        RateLimiter::for('api', fn (Request $request): Limit => Limit::perMinute((int) config('newsletter.api.rate_limit', 120))
            ->by((string) ($request->user()?->currentAccessToken()?->id ?? $request->user()?->id ?? $request->ip())));

        RateLimiter::for('subscribe', fn (Request $request): array => [
            Limit::perMinute(10)->by('ip:'.$request->ip()),
            Limit::perHour(5)->by('email:'.Str::lower((string) $request->input('email'))),
        ]);

        if (! $this->app->environment('local')) {
            URL::forceScheme('https');
        }

        Settings::flush();
        Event::subscribe(AccessEventSubscriber::class);
        Event::listen(Logout::class, EndProviderSession::class);
        Event::listen(MessageSent::class, RecordProviderMessageId::class);

        // Clock-time settings (nightly update, backups) follow the organisation's zone, not UTC.
        config(['app.schedule_timezone' => Timezones::organisation()]);

        if (($retention = (int) Settings::get('audit.retention_days', 0)) > 0) {
            config(['activitylog.clean_after_days' => $retention]);
        }
    }
}
