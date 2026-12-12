<?php

namespace App\Providers;

use App\Audit\AccessEventSubscriber;
use App\Http\Controllers\L5SwaggerController;
use App\Mail\ProviderPoolTransport;
use App\Mail\RecordProviderMessageId;
use App\Services\MailProviders;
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
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use L5Swagger\Http\Controllers\SwaggerController;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(SwaggerController::class, L5SwaggerController::class);
        $this->app->singleton(Updater::class, fn (): Updater => new Updater(new UpdateState((string) config('updates.state'))));
        // One per process: a queue worker keeps the connections of the providers open between emails.
        $this->app->singleton(MailProviders::class);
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

        // The incoming webhook of an automation: counted per address, whoever calls it.
        RateLimiter::for('automation-webhooks', fn (Request $request): Limit => Limit::perMinute(600)->by('hook:'.$request->route('token')));

        // Per address of the caller and, where an email is sent along, per email. Without the check, the
        // pages that send none (the reason for leaving, the categories) would all share one count.
        RateLimiter::for('subscribe', fn (Request $request): array => array_values(array_filter([
            Limit::perMinute(10)->by('ip:'.$request->ip()),
            $request->filled('email') ? Limit::perHour(5)->by('email:'.Str::lower((string) $request->input('email'))) : null,
        ])));

        if (! $this->app->environment('local')) {
            URL::forceScheme('https');
        }

        Settings::flush();
        Event::subscribe(AccessEventSubscriber::class);
        Event::listen(Logout::class, EndProviderSession::class);
        Event::listen(MessageSent::class, RecordProviderMessageId::class);

        $this->registerMailTransports();

        // Clock-time settings (nightly update, backups) follow the organisation's zone, not UTC.
        config(['app.schedule_timezone' => Timezones::organisation()]);

        if (($retention = (int) Settings::get('audit.retention_days', 0)) > 0) {
            config(['activitylog.clean_after_days' => $retention]);
        }
    }

    /**
     * The providers of Administration → Mail providers as a mailer of their own, and Brevo, which Laravel reaches
     * through its Symfony transport. While the providers carry the application's own emails too, they
     * are the default mailer; the one of the environment stays behind them as last resort.
     */
    private function registerMailTransports(): void
    {
        Mail::extend('providers', fn (): ProviderPoolTransport => new ProviderPoolTransport($this->app->make(MailProviders::class)));

        Mail::extend('brevo', fn (array $config = []) => (new BrevoTransportFactory)->create(
            new Dsn('brevo+api', 'default', (string) ($config['key'] ?? config('services.brevo.key'))),
        ));

        MailProviders::applyDefaultMailer();

        // A worker lives for hours: what is changed in the settings reaches it within half a minute,
        // instead of at its next restart.
        Queue::before(function (): void {
            static $readAt = 0;

            if (time() - $readAt >= 30) {
                $readAt = time();
                Settings::flush();
                MailProviders::applyDefaultMailer();
            }
        });
    }
}
