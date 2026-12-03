<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One saved state of a template or of a draft message. Versions are never changed after the fact,
 * except for their name and for the few minutes in which one person's saves fold into one version.
 *
 * @property string $subject_type
 * @property string $subject_id
 * @property int $number
 * @property string|null $name
 * @property array<string, mixed> $snapshot
 * @property int|null $user_id
 * @property string|null $author_label
 * @property bool $is_sent
 * @property int|null $restored_from
 */
class ContentVersion extends Model
{
    protected $fillable = ['subject_type', 'subject_id', 'number', 'name', 'snapshot', 'user_id', 'author_label', 'is_sent', 'restored_from'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'snapshot' => 'array',
            'is_sent' => 'boolean',
            'number' => 'integer',
            'restored_from' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
