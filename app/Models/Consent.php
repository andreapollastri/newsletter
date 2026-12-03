<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * When and how a subscriber agreed to receive email, and when they stopped.
 *
 * @property string $subscriber_id
 * @property string $source
 * @property bool $proof_captured
 */
class Consent extends Model
{
    protected $fillable = [
        'subscriber_id', 'source', 'proof_captured', 'wording', 'requested_at', 'request_ip', 'request_user_agent',
        'granted_at', 'ip_address', 'user_agent', 'recorded_by', 'revoked_at', 'revoked_source',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'proof_captured' => 'boolean',
            'requested_at' => 'datetime',
            'granted_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Subscriber, $this>
     */
    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
