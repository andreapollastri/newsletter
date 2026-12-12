<?php

namespace App\Models;

use App\Enums\MessageStatus;
use App\Support\NewsletterHtml;
use App\Support\Tracking;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A sequence each person goes through on their own: emails, waits, tags, calls to other systems.
 *
 * @property int $id
 * @property string $name
 * @property string $status
 * @property string $trigger
 * @property ?string $trigger_tag_id
 * @property ?string $trigger_event
 * @property ?string $webhook_token
 * @property ?string $webhook_email_path
 * @property ?string $signing_secret
 * @property ?int $trigger_inactive_days
 * @property ?int $trigger_inactive_emails
 * @property list<array<string, mixed>> $steps
 * @property ?Carbon $activated_at
 */
class Automation extends Model
{
    use LogsActivity;

    public const string DRAFT = 'draft';

    public const string ACTIVE = 'active';

    public const string PAUSED = 'paused';

    /**
     * What starts a run: a confirmed subscription, a tag given to somebody, an event arriving from
     * another system, or somebody who stopped opening the emails.
     */
    public const array TRIGGERS = ['subscribed', 'tag_added', 'event', 'inactive'];

    protected $fillable = ['name', 'status', 'trigger', 'trigger_tag_id', 'trigger_event', 'trigger_inactive_days', 'trigger_inactive_emails', 'webhook_email_path', 'steps', 'activated_at', 'created_by'];

    /** Secrets: never part of what is serialised or written to the audit log. */
    protected $hidden = ['webhook_token', 'signing_secret'];

    protected static function booted(): void
    {
        static::creating(function (Automation $automation): void {
            $automation->webhook_token ??= Str::random(40);
            $automation->signing_secret ??= Str::random(40);
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['steps' => 'array', 'activated_at' => 'datetime', 'trigger_inactive_days' => 'integer', 'trigger_inactive_emails' => 'integer'];
    }

    /**
     * @return HasMany<AutomationRun, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(AutomationRun::class);
    }

    /**
     * @return BelongsTo<Tag, $this>
     */
    public function triggerTag(): BelongsTo
    {
        return $this->belongsTo(Tag::class, 'trigger_tag_id');
    }

    /**
     * The address other systems post to, to say its event happened to somebody.
     */
    public function webhookUrl(): string
    {
        return route('automations.webhook', ['token' => $this->webhook_token]);
    }

    /**
     * Where the email is in what arrives at that address: "email" unless told otherwise
     * ("customer.email", "data.object.customer_email").
     */
    public function emailPath(): string
    {
        return $this->webhook_email_path ?: 'email';
    }

    /**
     * A new address, or a new signing secret: the old one stops working at once.
     */
    public function rotate(string $secret): void
    {
        $this->forceFill([$secret => Str::random(40)])->save();
    }

    /**
     * @return HasMany<WebhookDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }

    /**
     * The messages its steps send.
     *
     * @return list<string>
     */
    public function messageIds(): array
    {
        return array_values(array_filter(array_column(array_filter($this->steps ?? [], fn (array $step): bool => $step['type'] === 'send'), 'message_id')));
    }

    /**
     * Why it cannot be switched on yet, or null when it can: every email must exist, still be a
     * draft, and have a subject and content.
     */
    public function problemBeforeActivation(): ?string
    {
        // Without opens and clicks, everybody looks inactive.
        if ($this->trigger === 'inactive' && Tracking::mode() === 'off') {
            return __('Opens and clicks are not recorded (Settings → Privacy): everybody would look inactive. Switch tracking on first.');
        }

        foreach ($this->messageIds() as $messageId) {
            $message = Message::query()->with('template')->find($messageId);

            if ($message === null || $message->status !== MessageStatus::Draft) {
                return __('One of the emails no longer exists or has been sent on its own: choose another one.');
            }

            if (trim($message->subject) === '' || trim(strip_tags(NewsletterHtml::compose($message))) === '') {
                return __('The email ":subject" has no subject or no content yet.', ['subject' => $message->subject]);
            }
        }

        return null;
    }

    /**
     * A message is "automated" while a step of any automation sends it: it stays a draft that
     * cannot be sent to a whole audience, or deleted, by mistake. Call it after automations change.
     */
    public static function markMessages(): void
    {
        $used = self::query()->get()->flatMap(fn (Automation $automation): array => $automation->messageIds())->unique()->values()->all();

        Message::query()->where('is_automated', true)->whereNotIn('id', $used)->update(['is_automated' => false]);
        Message::query()->where('is_automated', false)->whereIn('id', $used)->update(['is_automated' => true]);
    }

    /**
     * How many people entered, are inside, finished and left before the end.
     *
     * @return array{entered: int, inside: int, finished: int, left: int}
     */
    public function people(): array
    {
        $counts = $this->runs()->selectRaw('status, count(*) as people')->groupBy('status')->pluck('people', 'status');

        return [
            'entered' => (int) $counts->sum(),
            'inside' => (int) ($counts[AutomationRun::RUNNING] ?? 0),
            'finished' => (int) ($counts[AutomationRun::DONE] ?? 0),
            'left' => (int) ($counts[AutomationRun::EXITED] ?? 0),
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('automations')->logOnly(['name', 'status', 'trigger', 'trigger_tag_id', 'trigger_event', 'trigger_inactive_days', 'trigger_inactive_emails', 'steps'])->logOnlyDirty()->dontLogEmptyChanges();
    }
}
