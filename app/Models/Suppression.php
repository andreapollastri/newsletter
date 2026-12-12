<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An address that must not be added or imported again. Only a keyed hash of it is kept.
 *
 * @property string $email_hash
 * @property string $reason
 */
class Suppression extends Model
{
    public const string ERASED = 'erased';

    public const string COMPLAINT = 'complaint';

    public const string MANUAL = 'manual';

    public const array REASONS = [self::ERASED, self::COMPLAINT, self::MANUAL];

    protected $fillable = ['email_hash', 'reason', 'note', 'added_by'];

    /**
     * @return BelongsTo<User, $this>
     */
    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by');
    }
}
