<?php

namespace App\Models;

use App\Enums\SubscriberStatus;
use App\Services\SubscriberPrivacy;
use Database\Factories\SubscriberFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\URL;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Subscriber extends Model
{
    /** @use HasFactory<SubscriberFactory> */
    use HasFactory;

    use HasUuids;
    use LogsActivity;
    use SoftDeletes;

    protected $fillable = [
        'email',
        'name',
        'status',
        'confirmation_token',
        'confirmed_at',
        'unsubscribed_at',
        'unsubscribed_from_message_id',
        'locale',
        'paused_until',
        'unsubscribe_reason',
        'unsubscribe_comment',
        'do_not_track',
        'data_transfer_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SubscriberStatus::class,
            'confirmed_at' => 'datetime',
            'unsubscribed_at' => 'datetime',
            'erased_at' => 'datetime',
            'paused_until' => 'datetime',
            'do_not_track' => 'boolean',
        ];
    }

    /**
     * The page where the person chooses what to receive. The link is signed: knowing somebody's id is
     * not enough to change their choices.
     */
    public function preferencesUrl(): string
    {
        return url(URL::signedRoute('preferences.show', ['subscriber' => $this->id], absolute: false));
    }

    /**
     * The reasons offered to who leaves, in the reader's language.
     *
     * @return array<string, string>
     */
    public static function unsubscribeReasons(): array
    {
        return [
            'not_interested' => __('I am no longer interested'),
            'too_many' => __('I receive too many emails'),
            'not_relevant' => __('The content is not what I expected'),
            'never_subscribed' => __('I never signed up'),
            'other' => __('Another reason'),
        ];
    }

    public function isPaused(): bool
    {
        return $this->paused_until !== null && $this->paused_until->isFuture();
    }

    /**
     * @return BelongsToMany<Tag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->withTimestamps();
    }

    /**
     * @return HasMany<MessageSend, $this>
     */
    public function messageSends(): HasMany
    {
        return $this->hasMany(MessageSend::class);
    }

    /**
     * @return BelongsTo<Message, $this>
     */
    public function unsubscribedFromMessage(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'unsubscribed_from_message_id');
    }

    /**
     * @return HasMany<Consent, $this>
     */
    public function consents(): HasMany
    {
        return $this->hasMany(Consent::class);
    }

    /**
     * @return HasMany<SubscriberFieldValue, $this>
     */
    public function fieldValues(): HasMany
    {
        return $this->hasMany(SubscriberFieldValue::class);
    }

    /**
     * The values of the custom fields, by key, in their own type.
     *
     * @return array<string, mixed>
     */
    public function fields(): array
    {
        $this->loadMissing('fieldValues.field');

        return $this->fieldValues
            ->filter(fn (SubscriberFieldValue $value): bool => $value->field !== null && $value->value !== null)
            ->sortBy(fn (SubscriberFieldValue $value): array => [$value->field->position, $value->field->id])
            ->mapWithKeys(fn (SubscriberFieldValue $value): array => [$value->field->key => $value->typed()])
            ->all();
    }

    /**
     * Sets the custom fields given by key; the others are left as they are. An empty value clears
     * the field.
     *
     * @param  array<string, mixed>  $values  as typed, read from a file or received by the API
     *
     * @throws \InvalidArgumentException when a value does not fit its field
     */
    public function setFields(array $values): void
    {
        $definitions = CustomField::query()->whereIn('key', array_keys($values))->get()->keyBy('key');

        foreach ($values as $key => $raw) {
            $field = $definitions[$key] ?? null;
            if ($field === null) {
                continue;
            }

            $parsed = $field->parse($raw);

            if ($parsed === null) {
                $this->fieldValues()->where('custom_field_id', $field->id)->delete();
            } else {
                $this->fieldValues()->updateOrCreate(['custom_field_id' => $field->id], SubscriberFieldValue::columnsFor($field, $parsed));
            }
        }

        $this->unsetRelation('fieldValues');
    }

    protected static function booted(): void
    {
        // Whoever changes the status — the public pages, a person, an import, the API — the record of
        // consent follows.
        static::saved(fn (Subscriber $subscriber) => app(SubscriberPrivacy::class)->follow($subscriber));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['email', 'name', 'status'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('subscribers');
    }
}
