<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One call a "call a webhook" step made, or is about to make, for one person: where to, and what
 * the other side answered.
 *
 * @property int $id
 * @property int $automation_id
 * @property ?string $subscriber_id
 * @property int $step
 * @property string $url
 * @property string $status
 * @property ?int $response_code
 * @property ?string $error
 * @property int $attempts
 * @property ?Carbon $created_at
 */
class WebhookDelivery extends Model
{
    public const string PENDING = 'pending';

    public const string DELIVERED = 'delivered';

    public const string FAILED = 'failed';

    protected $fillable = ['automation_id', 'subscriber_id', 'step', 'url', 'status', 'response_code', 'error', 'attempts'];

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
}
