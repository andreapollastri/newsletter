<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A read-only link to a report for someone without an account. The link carries a token of which
 * only the hash is kept; it stops working when it expires or is revoked.
 *
 * @property int $id
 * @property string $kind
 * @property ?string $message_id
 * @property ?string $campaign_id
 * @property ?int $days
 * @property Carbon $expires_at
 * @property ?Carbon $revoked_at
 */
class ReportShare extends Model
{
    public const string MESSAGE = 'message';

    public const string OVERVIEW = 'overview';

    protected $fillable = ['token_hash', 'kind', 'message_id', 'campaign_id', 'days', 'expires_at', 'revoked_at', 'created_by', 'views', 'last_viewed_at'];

    protected $hidden = ['token_hash'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'revoked_at' => 'datetime', 'last_viewed_at' => 'datetime'];
    }

    public static function findByToken(string $token): ?self
    {
        return static::query()->where('token_hash', hash('sha256', $token))->first();
    }

    public function isUsable(): bool
    {
        return $this->revoked_at === null && $this->expires_at->isFuture();
    }

    /**
     * @return BelongsTo<Message, $this>
     */
    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
