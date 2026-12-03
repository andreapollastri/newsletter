<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A name and an address messages can be sent from, once whoever reads that mailbox has confirmed it.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property ?string $reply_to
 * @property ?string $verification_token
 * @property ?Carbon $verified_at
 */
class SenderIdentity extends Model
{
    use LogsActivity;

    protected $fillable = ['name', 'email', 'reply_to', 'verification_token', 'verified_at'];

    protected $hidden = ['verification_token'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['verified_at' => 'datetime'];
    }

    /**
     * @param  Builder<SenderIdentity>  $query
     */
    public function scopeVerified(Builder $query): void
    {
        $query->whereNotNull('verified_at');
    }

    /**
     * @return HasMany<Message, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    public function isVerified(): bool
    {
        return $this->verified_at !== null;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('senders')->logOnly(['name', 'email', 'reply_to', 'verified_at'])->logOnlyDirty()->dontLogEmptyChanges();
    }
}
