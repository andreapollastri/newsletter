<?php

namespace App\Models;

use App\Enums\MessageStatus;
use App\Enums\SubscriberStatus;
use App\Models\Concerns\HasContentVersions;
use App\Support\SegmentRules;
use Database\Factories\MessageFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Message extends Model
{
    use HasContentVersions;

    /** @use HasFactory<MessageFactory> */
    use HasFactory;

    use HasUuids;
    use LogsActivity;

    protected $fillable = [
        'campaign_id',
        'template_id',
        'subject',
        'html_content',
        'status',
        'scheduled_at',
        'sent_at',
        'segment_id',
        'preheader',
        'sender_identity_id',
        'text_content',
        'paused_at',
        'cancelled_at',
        'ab_test',
        'is_automated',
        'blocks',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => MessageStatus::class,
            'scheduled_at' => 'datetime',
            'sent_at' => 'datetime',
            'paused_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'ab_test' => 'array',
            'is_automated' => 'boolean',
            'blocks' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Campaign, $this>
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    /**
     * @return BelongsTo<Template, $this>
     */
    public function template(): BelongsTo
    {
        return $this->belongsTo(Template::class);
    }

    /**
     * @return BelongsTo<Segment, $this>
     */
    public function segment(): BelongsTo
    {
        return $this->belongsTo(Segment::class);
    }

    /**
     * Who the message is sent as; none means the address of the mail configuration.
     *
     * @return BelongsTo<SenderIdentity, $this>
     */
    public function senderIdentity(): BelongsTo
    {
        return $this->belongsTo(SenderIdentity::class);
    }

    /**
     * Whether an A/B test is running: its test group is being served or watched, no winner yet.
     */
    public function isTestingVariants(): bool
    {
        return is_array($this->ab_test) && ($this->ab_test['started_at'] ?? null) !== null && ($this->ab_test['winner'] ?? null) === null;
    }

    /**
     * The subject a variant of the A/B test carries; the message's own for A and for no test.
     */
    public function variantSubject(?string $variant): string
    {
        return (string) (collect($this->ab_test['variants'] ?? [])->firstWhere('key', $variant)['subject'] ?? $this->subject);
    }

    /**
     * @return HasMany<MessageSend, $this>
     */
    public function sends(): HasMany
    {
        return $this->hasMany(MessageSend::class);
    }

    /**
     * @return HasManyThrough<Bounce, MessageSend, $this>
     */
    public function bounces(): HasManyThrough
    {
        return $this->hasManyThrough(Bounce::class, MessageSend::class);
    }

    /**
     * Boot the model.
     * Note: MessageSend records are automatically deleted via cascadeOnDelete in the migration.
     * Any jobs in the queue will check if MessageSend exists before processing.
     */
    protected static function booted(): void
    {
        // MessageSend deletion is handled by database cascade
        // Jobs will gracefully skip if MessageSend no longer exists

        // A message an automation sends, one person at a time, stays a draft: sent to a whole
        // audience, or deleted, it would break the sequence people are going through.
        static::saving(function (Message $message): void {
            if ($message->is_automated && $message->status !== MessageStatus::Draft) {
                throw ValidationException::withMessages(['status' => __('An automation sends this message, one person at a time: it cannot also be sent to a whole audience.')]);
            }
        });

        static::deleting(function (Message $message): void {
            if ($message->is_automated) {
                throw ValidationException::withMessages(['message' => __('An automation sends this message: take it out of the automation before deleting it.')]);
            }
        });

        // The version that goes out is marked, so the history shows what people actually received.
        static::updated(function (Message $message): void {
            if ($message->wasChanged('status') && in_array($message->status, [MessageStatus::Sending, MessageStatus::Sent], true)) {
                $message->markSentVersion();
            }
        });
    }

    public function versionType(): string
    {
        return 'message';
    }

    /**
     * @return array{excluded_tag_ids: list<string>, html_content: string, subject: string, tag_ids: list<string>, template_id: ?string}
     */
    public function versionSnapshot(): array
    {
        return [
            'blocks' => $this->blocks,
            'excluded_tag_ids' => $this->excludedTags()->pluck('tags.id')->sort()->values()->all(),
            'html_content' => (string) $this->html_content,
            'preheader' => $this->preheader,
            'segment_id' => $this->segment_id,
            'sender_identity_id' => $this->sender_identity_id,
            'subject' => (string) $this->subject,
            'tag_ids' => $this->tags()->pluck('tags.id')->sort()->values()->all(),
            'template_id' => $this->template_id,
            'text_content' => $this->text_content,
        ];
    }

    /**
     * Tags and templates deleted since the version was saved are left out: the rest is brought back.
     *
     * @param  array<string, mixed>  $snapshot
     */
    public function applyVersionSnapshot(array $snapshot): void
    {
        $attributes = array_filter([
            'subject' => $snapshot['subject'] ?? null,
            'html_content' => $snapshot['html_content'] ?? null,
        ], is_string(...));

        if (is_string($snapshot['template_id'] ?? null) && Template::query()->whereKey($snapshot['template_id'])->exists()) {
            $attributes['template_id'] = $snapshot['template_id'];
        }

        foreach (['preheader', 'text_content'] as $optional) {
            if (array_key_exists($optional, $snapshot)) {
                $attributes[$optional] = is_string($snapshot[$optional]) ? $snapshot[$optional] : null;
            }
        }

        // A version saved in blocks brings them back; one written as rich text leaves the editor in that mode.
        $attributes['blocks'] = is_array($snapshot['blocks'] ?? null) ? $snapshot['blocks'] : null;

        if (array_key_exists('sender_identity_id', $snapshot)) {
            $attributes['sender_identity_id'] = $snapshot['sender_identity_id'] !== null && SenderIdentity::query()->whereKey($snapshot['sender_identity_id'])->exists() ? $snapshot['sender_identity_id'] : null;
        }

        if (array_key_exists('segment_id', $snapshot)) {
            $attributes['segment_id'] = $snapshot['segment_id'] !== null && Segment::query()->whereKey($snapshot['segment_id'])->exists() ? $snapshot['segment_id'] : null;
        }

        $this->forceFill($attributes)->save();

        $existing = fn (mixed $ids): array => Tag::query()->whereIn('id', array_filter((array) $ids, is_string(...)))->pluck('id')->all();
        $this->tags()->sync($existing($snapshot['tag_ids'] ?? []));
        $this->excludedTags()->sync($existing($snapshot['excluded_tag_ids'] ?? []));
        $this->unsetRelation('tags')->unsetRelation('excludedTags');
    }

    /**
     * Versions are written while the message is a draft; when it stops being one, the state it leaves
     * with is recorded too.
     */
    public function recordDraftVersion(?User $author = null, bool $leavingDraft = false): ?ContentVersion
    {
        return $this->status === MessageStatus::Draft || $leavingDraft ? $this->recordVersion($author) : null;
    }

    public function markSentVersion(): void
    {
        // Edits made while the message was ready are not versions: what goes out is recorded now.
        $latest = $this->recordVersion(fold: false) ?? $this->latestVersion();

        if ($latest === null || $latest->is_sent) {
            return;
        }

        $this->versions()->where('is_sent', true)->update(['is_sent' => false]);
        $latest->forceFill(['is_sent' => true])->save();
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class);
    }

    /**
     * Tags whose subscribers must not receive this message.
     *
     * @return BelongsToMany<Tag, $this>
     */
    public function excludedTags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'message_excluded_tag');
    }

    /**
     * Confirmed subscribers who should receive this message.
     *
     * Include tags match any selected tag (OR). Excluded tags remove anyone
     * who has at least one of those tags, including when include tags are empty.
     *
     * @return Builder<Subscriber>
     */
    public function targetSubscribers(): Builder
    {
        $this->loadMissing(['tags', 'excludedTags']);

        return static::audienceQuery(
            $this->tags->modelKeys(),
            $this->excludedTags->modelKeys(),
            $this->segment,
        );
    }

    /**
     * Confirmed subscribers matching an include/exclude tag selection (same rules as targetSubscribers()).
     *
     * Used before a message is saved, e.g. to preview the audience size while editing.
     *
     * @param  array<int, string>  $includedTagIds
     * @param  array<int, string>  $excludedTagIds
     * @return Builder<Subscriber>
     */
    public static function audienceQuery(array $includedTagIds, array $excludedTagIds = [], ?Segment $segment = null): Builder
    {
        // People who asked for a pause are left out until it ends.
        $query = Subscriber::query()
            ->where('status', SubscriberStatus::Confirmed)
            ->where(fn (Builder $q) => $q->whereNull('paused_until')->orWhere('paused_until', '<=', now()));

        // A segment narrows the audience; tags then include and exclude within it.
        if ($segment !== null) {
            SegmentRules::apply($query, $segment->rules);
        }

        if ($includedTagIds !== []) {
            $query->whereHas('tags', fn (Builder $q) => $q->whereIn('tags.id', $includedTagIds));
        }

        if ($excludedTagIds !== []) {
            $query->whereDoesntHave('tags', fn (Builder $q) => $q->whereIn('tags.id', $excludedTagIds));
        }

        return $query;
    }

    /**
     * Labels for the audience column (include tags plus "not {tag}" exclusions).
     *
     * @return list<string>
     */
    public function audienceLabels(): array
    {
        $this->loadMissing(['tags', 'excludedTags', 'segment']);

        $segment = collect($this->segment === null ? [] : [__('Segment: :name', ['name' => $this->segment->name])]);
        $included = $this->tags->pluck('name');
        $excluded = $this->excludedTagLabels();

        if ($segment->isEmpty() && $included->isEmpty() && $excluded->isEmpty()) {
            return [__('All subscribers')];
        }

        return $segment->concat($included)->concat($excluded)->values()->all();
    }

    /**
     * @return Collection<int, string>
     */
    public function excludedTagLabels(): Collection
    {
        $this->loadMissing('excludedTags');

        return $this->excludedTags
            ->pluck('name')
            ->map(fn (string $name): string => __('not :tag', ['tag' => $name]))
            ->values();
    }

    /**
     * @param  list<string>|array<int, string>  $includedIds
     * @param  list<string>|array<int, string>  $excludedIds
     */
    public static function tagsOverlap(array $includedIds, array $excludedIds): bool
    {
        return array_intersect(
            array_map(strval(...), $includedIds),
            array_map(strval(...), $excludedIds),
        ) !== [];
    }

    /**
     * Exclude select aggregate aliases from replication (they are not database columns).
     *
     * @param  array<string>|null  $except
     */
    public function replicate(?array $except = null): static
    {
        $copy = parent::replicate(array_merge($except ?? [], [
            'emails_sent_count',
            'opens_sum',
            // What happened to the original did not happen to its copy.
            'is_automated',
            'paused_at',
            'cancelled_at',
        ]));

        if (is_array($copy->ab_test)) {
            $copy->ab_test = ['winner' => null, 'started_at' => null, 'decided_at' => null] + array_diff_key($copy->ab_test, ['decided_by' => true]);
        }

        return $copy;
    }

    /**
     * Messages whose audience is defined only by "testing" tags (at least one tag, all testing).
     * These sends are excluded from dashboard statistics and removed from send history after completion.
     */
    public function hasTestingAudienceOnly(): bool
    {
        if ($this->relationLoaded('tags')) {
            return $this->tags->isNotEmpty()
                && $this->tags->every(fn (Tag $t): bool => $t->is_testing);
        }

        return $this->tags()->exists()
            && ! $this->tags()->where('is_testing', false)->exists();
    }

    /**
     * Limit to messages that count toward newsletter statistics (excludes testing-tag-only audiences).
     *
     * @param  Builder<Message>  $query
     * @return Builder<Message>
     */
    public function scopeForStatistics(Builder $query): Builder
    {
        return $query->where(function (Builder $q): void {
            $q->whereDoesntHave('tags')
                ->orWhereHas('tags', fn (Builder $tq) => $tq->where('is_testing', false));
        });
    }

    /**
     * Hide sent messages whose audience consists entirely of testing tags.
     * Non-sent testing messages remain visible for management.
     *
     * @param  Builder<Message>  $query
     * @return Builder<Message>
     */
    public function scopeExcludeSentTestingOnly(Builder $query): Builder
    {
        return $query->where(function (Builder $q): void {
            $q->where('status', '!=', MessageStatus::Sent)
                ->orWhereDoesntHave('tags')
                ->orWhereHas('tags', fn (Builder $tq) => $tq->where('is_testing', false));
        });
    }

    /**
     * After a testing-audience send completes, remove per-recipient rows so history and subscriber timelines stay clean.
     */
    public function purgeSendsForTestingAudience(): void
    {
        if (! $this->hasTestingAudienceOnly()) {
            return;
        }

        DB::transaction(function (): void {
            $sendIds = $this->sends()->pluck('id');
            if ($sendIds->isEmpty()) {
                return;
            }

            Bounce::whereIn('message_send_id', $sendIds)->delete();
            $this->sends()->delete();
        });
    }

    /**
     * Estimate time to drain pending sends using `config('newsletter.rate_limits')`
     * (same values as `NEWSLETTER_RATE_LIMIT_PER_MINUTE`, `_PER_HOUR`, `_PER_DAY`).
     * Takes the maximum of per-window durations when multiple caps are enabled.
     */
    public function getEstimatedSendTime(): ?string
    {
        if ($this->status !== MessageStatus::Sending) {
            return null;
        }

        // Count pending sends
        $pendingSends = $this->sends()
            ->whereNull('sent_at')
            ->whereNull('failed_at')
            ->count();

        if ($pendingSends === 0) {
            return __('Completing...');
        }

        /** @var array{per_minute: int, per_hour: int, per_day: int} $limits */
        $limits = config('newsletter.rate_limits', [
            'per_minute' => 0,
            'per_hour' => 0,
            'per_day' => 0,
        ]);

        $perMinute = (int) ($limits['per_minute'] ?? 0);
        $perHour = (int) ($limits['per_hour'] ?? 0);
        $perDay = (int) ($limits['per_day'] ?? 0);

        // If no limits, send is immediate
        if ($perMinute === 0 && $perHour === 0 && $perDay === 0) {
            return __('Estimated send time: immediate');
        }

        // Minutes needed if each limit applied alone (same knobs as EmailRateLimiter / .env).
        $minutesNeeded = [];

        if ($perMinute > 0) {
            $minutesNeeded[] = (int) ceil($pendingSends / $perMinute);
        }

        if ($perHour > 0) {
            $minutesNeeded[] = (int) ceil(($pendingSends * 60) / $perHour);
        }

        if ($perDay > 0) {
            $minutesNeeded[] = (int) ceil(($pendingSends * 1440) / $perDay);
        }

        // Most restrictive window dominates total duration.
        $totalMinutes = max($minutesNeeded);

        return __('Estimated send time: :time', [
            'time' => $this->formatEstimatedTime($totalMinutes),
        ]);
    }

    /**
     * Format estimated time in a human-readable way.
     */
    protected function formatEstimatedTime(float $minutes): string
    {
        if ($minutes < 1) {
            return __('immediate');
        }

        if ($minutes < 60) {
            $mins = (int) ceil($minutes);

            return trans_choice('{1} :count minute|[2,*] :count minutes', $mins, ['count' => $mins]);
        }

        if ($minutes < 1440) {
            $hours = (int) ceil($minutes / 60);

            return trans_choice('{1} :count hour|[2,*] :count hours', $hours, ['count' => $hours]);
        }

        $days = (int) ceil($minutes / 1440);

        return trans_choice('{1} :count day|[2,*] :count days', $days, ['count' => $days]);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['subject', 'status', 'scheduled_at', 'campaign_id', 'template_id'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('messages');
    }
}
