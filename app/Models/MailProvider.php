<?php

namespace App\Models;

use App\Support\MailDrivers;
use App\Support\Timezones;
use Carbon\CarbonImmutable;
use Database\Factories\MailProviderFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A service newsletters leave through, in the order they are tried, with the credits it has and
 * the way it reports bounces: a webhook of the provider, or a mailbox read over IMAP or POP3.
 *
 * @property int $id
 * @property string $name
 * @property string $driver
 * @property int $position
 * @property bool $sends
 * @property array<string, mixed>|null $settings
 * @property int|null $credits
 * @property string $credits_period
 * @property int $credits_used
 * @property Carbon|null $credits_period_started_at
 * @property int $consecutive_failures
 * @property Carbon|null $paused_until
 * @property string|null $last_error
 * @property Carbon|null $last_error_at
 * @property Carbon|null $last_sent_at
 * @property string $bounces
 * @property string $webhook_token
 * @property array<string, mixed>|null $bounce_settings
 * @property array<string, mixed>|null $mailbox_state
 * @property Carbon|null $bounces_checked_at
 * @property string|null $bounces_error
 */
class MailProvider extends Model
{
    /** @use HasFactory<MailProviderFactory> */
    use HasFactory;

    use LogsActivity;

    /** Credits that never start again, until somebody resets them. */
    public const string TOTAL = 'total';

    public const string DAY = 'day';

    public const string MONTH = 'month';

    public const array PERIODS = [self::TOTAL, self::DAY, self::MONTH];

    public const string BOUNCES_NONE = 'none';

    public const string BOUNCES_WEBHOOK = 'webhook';

    public const string BOUNCES_MAILBOX = 'mailbox';

    public const array BOUNCE_MODES = [self::BOUNCES_NONE, self::BOUNCES_WEBHOOK, self::BOUNCES_MAILBOX];

    protected $fillable = [
        'name', 'driver', 'position', 'sends', 'settings', 'credits', 'credits_period', 'bounces', 'bounce_settings',
    ];

    /** Credentials and the secret address of the webhook: never serialised, never in the audit log. */
    protected $hidden = ['settings', 'bounce_settings', 'webhook_token', 'mailbox_state'];

    protected $attributes = [
        'sends' => true,
        'credits_period' => self::TOTAL,
        'credits_used' => 0,
        'consecutive_failures' => 0,
        'bounces' => self::BOUNCES_NONE,
    ];

    protected static function booted(): void
    {
        static::creating(function (MailProvider $provider): void {
            $provider->webhook_token ??= Str::random(40);
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sends' => 'boolean',
            'settings' => 'encrypted:array',
            'bounce_settings' => 'encrypted:array',
            'mailbox_state' => 'array',
            'credits' => 'integer',
            'credits_used' => 'integer',
            'position' => 'integer',
            'consecutive_failures' => 'integer',
            'credits_period_started_at' => 'datetime',
            'paused_until' => 'datetime',
            'last_error_at' => 'datetime',
            'last_sent_at' => 'datetime',
            'bounces_checked_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<MessageSend, $this>
     */
    public function sendsMade(): HasMany
    {
        return $this->hasMany(MessageSend::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('sending')
            ->logOnly(['name', 'driver', 'position', 'sends', 'credits', 'credits_period', 'bounces'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * The configuration of the Laravel mailer this provider sends with.
     *
     * @return array<string, mixed>
     */
    public function mailerConfig(): array
    {
        return MailDrivers::mailerConfig($this->driver, $this->settings ?? []);
    }

    public function isPaused(): bool
    {
        return $this->paused_until !== null && $this->paused_until->isFuture();
    }

    /**
     * When the current period of the credits began: midnight, or the first of the month, in the
     * organisation's time zone. Null for credits that never start again.
     */
    public function periodStart(): ?CarbonImmutable
    {
        $now = CarbonImmutable::now(Timezones::organisation());

        return match ($this->credits_period) {
            self::DAY => $now->startOfDay()->utc(),
            self::MONTH => $now->startOfMonth()->utc(),
            default => null,
        };
    }

    /**
     * When the credits start again, if they ever do.
     */
    public function periodEnd(): ?CarbonImmutable
    {
        $now = CarbonImmutable::now(Timezones::organisation());

        return match ($this->credits_period) {
            self::DAY => $now->startOfDay()->addDay()->utc(),
            self::MONTH => $now->startOfMonth()->addMonth()->utc(),
            default => null,
        };
    }

    /**
     * Credits used in the current period: what was counted before it began no longer counts.
     */
    public function usedInPeriod(): int
    {
        $start = $this->periodStart();

        if ($start !== null && ($this->credits_period_started_at === null || $this->credits_period_started_at->lt($start))) {
            return 0;
        }

        return $this->credits_used;
    }

    /**
     * Credits left, or null when there is no limit.
     */
    public function creditsLeft(): ?int
    {
        return $this->credits === null ? null : max(0, $this->credits - $this->usedInPeriod());
    }

    public function hasCreditsLeft(): bool
    {
        return $this->credits === null || $this->creditsLeft() > 0;
    }

    /**
     * Whether a newsletter could leave through it now.
     */
    public function isAvailable(): bool
    {
        return $this->sends && ! $this->isPaused() && $this->hasCreditsLeft();
    }

    /**
     * When it can be used again, if it cannot be now: the end of the pause, or the start of the
     * next period of credits. Null when it can be used now, or never by itself.
     */
    public function availableAgainAt(): ?CarbonImmutable
    {
        if (! $this->sends) {
            return null;
        }

        $times = [];

        if ($this->isPaused()) {
            $times[] = CarbonImmutable::instance($this->paused_until);
        }

        if (! $this->hasCreditsLeft()) {
            $end = $this->periodEnd();

            if ($end === null) {
                return null;
            }

            $times[] = $end;
        }

        return $times === [] ? null : max($times);
    }

    /**
     * The address the provider calls about bounces and complaints, when it can.
     */
    public function webhookUrl(): ?string
    {
        return MailDrivers::hasWebhook($this->driver)
            ? route('webhooks.mail.provider', ['driver' => $this->driver, 'token' => $this->webhook_token])
            : null;
    }

    /**
     * The secret the provider proves its webhook calls with (signing key, token, topic).
     */
    public function webhookSecret(): ?string
    {
        $field = MailDrivers::webhookField($this->driver);
        $secret = $field === null ? null : ($this->bounce_settings[$field['key']] ?? null);

        return filled($secret) ? (string) $secret : null;
    }

    /**
     * A new secret address for the webhook: the old one stops working at once.
     */
    public function rotateWebhook(): void
    {
        $this->forceFill(['webhook_token' => Str::random(40)])->save();
    }
}
