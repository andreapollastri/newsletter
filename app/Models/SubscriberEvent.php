<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Something that happened to a subscriber somewhere else — a purchase, a booking, a form filled in —
 * and that another system told us about, through the API or an incoming webhook.
 *
 * @property int $id
 * @property string $subscriber_id
 * @property string $name
 * @property ?array<string, mixed> $payload
 * @property string $source
 * @property Carbon $created_at
 */
class SubscriberEvent extends Model
{
    public const string API = 'api';

    public const string WEBHOOK = 'webhook';

    public const null UPDATED_AT = null;

    protected $fillable = ['subscriber_id', 'name', 'payload', 'source'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['payload' => 'array', 'created_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Subscriber, $this>
     */
    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class);
    }
}
