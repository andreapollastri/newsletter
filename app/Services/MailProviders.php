<?php

namespace App\Services;

use App\Mail\NewsletterMail;
use App\Models\MailProvider;
use App\Models\MessageSend;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Throwable;

/**
 * The providers newsletters leave through, and the rules for choosing one.
 *
 * - Order: in "failover" the first provider that can send takes every email; in "round robin" each
 *   email starts from the next provider, so that the load is spread.
 * - Credits: a provider with no credits left in its period (all of them, today's, this month's)
 *   is skipped until they start again or somebody adds more.
 * - Failures: when a provider fails, the same email is tried at once on the next one. After a few
 *   failures in a row the provider is paused for a while, so that the next emails do not wait for
 *   it; it is tried again when the pause ends.
 * - Last resort: optionally, the mailer of the environment (MAIL_MAILER in .env) when every saved
 *   provider has failed or is unavailable.
 */
class MailProviders
{
    /** The Laravel mailer that sends through the providers (see config/mail.php). */
    public const string MAILER = 'providers';

    public const string FAILOVER = 'failover';

    public const string ROUND_ROBIN = 'round_robin';

    public const array STRATEGIES = [self::FAILOVER, self::ROUND_ROBIN];

    /** @var array<string, TransportInterface> transports already built, by provider and version */
    private array $transports = [];

    /** @var array<int, TransportInterface> transports put in place by tests, by provider */
    private array $replaced = [];

    public static function strategy(): string
    {
        $strategy = Settings::get('sending.strategy');

        return in_array($strategy, self::STRATEGIES, true) ? $strategy : self::FAILOVER;
    }

    /** Failures in a row after which a provider is paused. */
    public static function pauseAfter(): int
    {
        return max(1, min(50, (int) Settings::get('sending.pause_after', 3)));
    }

    /** How long a provider that keeps failing is left aside. */
    public static function pauseMinutes(): int
    {
        return max(1, min(1440, (int) Settings::get('sending.pause_minutes', 15)));
    }

    public static function usesEnvironmentAsLastResort(): bool
    {
        return Settings::bool('sending.environment_fallback') && self::environmentMailer() !== null;
    }

    /**
     * Whether the application's own emails (confirmations, sign-in codes, reports) go out through
     * the providers too. They always keep the mailer of the environment as last resort: nobody
     * must be locked out because the credits ran out.
     */
    public static function carriesSystemEmails(): bool
    {
        return Settings::bool('sending.system_emails');
    }

    /**
     * The mailer configured in the environment (.env), whatever it is — never the providers.
     */
    public static function environmentMailerName(): ?string
    {
        $name = (string) (config('newsletter.mailer') ?: config('newsletter.environment_mailer') ?: config('mail.default'));

        return $name === '' || $name === self::MAILER || config("mail.mailers.{$name}") === null ? null : $name;
    }

    /**
     * The mailer of the environment, when it really sends: never the log or the array mailers.
     */
    public static function environmentMailer(): ?string
    {
        $name = self::environmentMailerName();

        return $name === null || in_array(config("mail.mailers.{$name}.transport"), ['log', 'array', 'providers'], true) ? null : $name;
    }

    /**
     * Whether newsletters go out through the providers saved in the settings. With none, they go
     * out as before, through the mailer of the environment.
     */
    public function inUse(): bool
    {
        return MailProvider::query()->where('sends', true)->exists();
    }

    /**
     * The mailer newsletters leave through.
     */
    public function newsletterMailer(): ?string
    {
        return $this->inUse() ? self::MAILER : (config('newsletter.mailer') ?: null);
    }

    /**
     * Providers that send, in their order.
     *
     * @return Collection<int, MailProvider>
     */
    public function sending(): Collection
    {
        return MailProvider::query()->where('sends', true)->orderBy('position')->orderBy('id')->get();
    }

    /**
     * Providers to try for the next email, in the order to try them: those paused or out of
     * credits are left out.
     *
     * @param  Collection<int, MailProvider>|null  $sending  the providers that send, when already read
     * @return list<MailProvider>
     */
    public function candidates(?Collection $sending = null): array
    {
        $available = $this->available($sending);

        // Each email moves the turn on by one: only the transport asks, once per email.
        if ($available->count() > 1 && self::strategy() === self::ROUND_ROBIN) {
            $turn = (int) Cache::increment('mail-providers:turn');
            $start = $turn % $available->count();

            $available = $available->slice($start)->concat($available->take($start))->values();
        }

        return $available->all();
    }

    /**
     * Providers that can take an email now, in their order.
     *
     * @param  Collection<int, MailProvider>|null  $sending
     * @return Collection<int, MailProvider>
     */
    public function available(?Collection $sending = null): Collection
    {
        return ($sending ?? $this->sending())->filter(fn (MailProvider $provider): bool => $provider->isAvailable())->values();
    }

    /**
     * When at least one provider can take emails again, if none can now.
     */
    public function availableAgainAt(): ?CarbonImmutable
    {
        $times = $this->sending()->map(fn (MailProvider $provider): ?CarbonImmutable => $provider->isAvailable() ? CarbonImmutable::now() : $provider->availableAgainAt())->filter();

        return $times->isEmpty() ? null : $times->min();
    }

    /**
     * Whether an email could leave now, through a provider or the last resort.
     */
    public function canSendNow(): bool
    {
        return $this->available()->isNotEmpty() || self::usesEnvironmentAsLastResort();
    }

    /**
     * Takes one credit before the email is handed over. False when the credits ran out in the
     * meantime — another worker took the last one.
     */
    public function reserve(MailProvider $provider): bool
    {
        $start = $provider->periodStart();

        // A new day, or a new month: the count starts again. Done once, by whichever worker comes first.
        if ($start !== null) {
            $this->row($provider)
                ->where(fn (Builder $query) => $query->whereNull('credits_period_started_at')->orWhere('credits_period_started_at', '<', $start))
                ->update(['credits_used' => 0, 'credits_period_started_at' => $start]);
        }

        return $this->row($provider)
            ->where(fn (Builder $query) => $query->whereNull('credits')->orWhereColumn('credits_used', '<', 'credits'))
            ->increment('credits_used') === 1;
    }

    /**
     * Gives back the credit of an email the provider did not take.
     */
    public function release(MailProvider $provider): void
    {
        $this->row($provider)->where('credits_used', '>', 0)->decrement('credits_used');
    }

    /**
     * The provider took the email: the failures in a row are over, and the send remembers who carried it.
     */
    public function succeeded(MailProvider $provider, RawMessage $message): void
    {
        $this->row($provider)
            ->where(fn (Builder $query) => $query->where('consecutive_failures', '>', 0)->orWhereNull('last_sent_at')->orWhere('last_sent_at', '<', now()->subMinute()))
            ->update(['consecutive_failures' => 0, 'last_sent_at' => now()]);

        $sendId = $this->sendId($message);

        if ($sendId !== null) {
            MessageSend::query()->whereKey($sendId)->update(['mail_provider_id' => $provider->id]);
        }
    }

    /**
     * The provider failed: the error is kept for the settings page, and after too many failures in
     * a row it is paused.
     */
    public function failed(MailProvider $provider, Throwable $error): void
    {
        $this->row($provider)->increment('consecutive_failures', 1, [
            'last_error' => Str::limit($error->getMessage(), 1000),
            'last_error_at' => now(),
        ]);

        $this->row($provider)
            ->where('consecutive_failures', '>=', self::pauseAfter())
            ->update(['paused_until' => now()->addMinutes(self::pauseMinutes()), 'consecutive_failures' => 0]);
    }

    /**
     * Back in use at once, whatever its last failures.
     */
    public function resume(MailProvider $provider): void
    {
        $provider->forceFill(['paused_until' => null, 'consecutive_failures' => 0])->save();
    }

    /**
     * The credits of the current period start again from zero.
     */
    public function resetCredits(MailProvider $provider): void
    {
        $provider->forceFill(['credits_used' => 0, 'credits_period_started_at' => $provider->periodStart()])->save();
    }

    /**
     * The transport of a provider, built once per version of its settings.
     */
    public function transport(MailProvider $provider): TransportInterface
    {
        if (isset($this->replaced[$provider->id])) {
            return $this->replaced[$provider->id];
        }

        $config = $provider->mailerConfig();
        $key = $provider->id.':'.hash('sha256', serialize($config));

        return $this->transports[$key] ??= app('mail.manager')->createSymfonyTransport($config);
    }

    /**
     * The transport of the mailer of the environment: for the last resort only one that really
     * sends, otherwise whatever it is.
     */
    public function environmentTransport(bool $mustSend = true): ?TransportInterface
    {
        $name = $mustSend ? self::environmentMailer() : self::environmentMailerName();

        return $name === null ? null : app('mail.manager')->mailer($name)->getSymfonyTransport();
    }

    /**
     * For tests: the provider sends through this transport instead of its own.
     */
    public function replaceTransport(MailProvider $provider, TransportInterface $transport): void
    {
        $this->replaced[$provider->id] = $transport;
    }

    /**
     * The row of a provider, for counters: changing them is not changing the provider, so its
     * `updated_at` stays as it is.
     */
    private function row(MailProvider $provider): Builder
    {
        return MailProvider::query()->whereKey($provider->id)->toBase();
    }

    /**
     * Whether the email is a newsletter (one send of a message) rather than one of the
     * application's own emails.
     */
    public function isNewsletter(RawMessage $message): bool
    {
        return $this->sendId($message) !== null;
    }

    private function sendId(RawMessage $message): ?string
    {
        if (! method_exists($message, 'getHeaders')) {
            return null;
        }

        $id = $message->getHeaders()->get(NewsletterMail::SEND_HEADER)?->getBodyAsString();

        return is_string($id) && Str::isUuid($id) ? $id : null;
    }
}
