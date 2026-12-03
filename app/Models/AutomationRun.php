<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One person's place in one automation.
 *
 * @property int $id
 * @property int $automation_id
 * @property string $subscriber_id
 * @property ?int $subscriber_event_id
 * @property int $step
 * @property string $status
 * @property ?Carbon $next_run_at
 */
class AutomationRun extends Model
{
    public const string RUNNING = 'running';

    public const string DONE = 'done';

    /** The person left the list, or the automation, before the end. */
    public const string EXITED = 'exited';

    protected $fillable = ['automation_id', 'subscriber_id', 'subscriber_event_id', 'step', 'status', 'next_run_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['next_run_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Automation, $this>
     */
    public function automation(): BelongsTo
    {
        return $this->belongsTo(Automation::class);
    }

    /**
     * @return BelongsTo<Subscriber, $this>
     */
    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class);
    }

    /**
     * The event that let the person in, when the automation starts with one.
     *
     * @return BelongsTo<SubscriberEvent, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(SubscriberEvent::class, 'subscriber_event_id');
    }
}
