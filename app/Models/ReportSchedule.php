<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The overview report sent by email as a PDF, every week or every month, to the addresses chosen.
 *
 * @property int $id
 * @property string $frequency
 * @property list<string> $recipients
 * @property string $locale
 * @property ?Carbon $last_sent_at
 */
class ReportSchedule extends Model
{
    public const array FREQUENCIES = ['weekly', 'monthly'];

    protected $fillable = ['frequency', 'recipients', 'locale', 'created_by', 'last_sent_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['recipients' => 'array', 'last_sent_at' => 'datetime'];
    }

    /** The days a report of this frequency looks back on. */
    public function days(): int
    {
        return $this->frequency === 'weekly' ? 7 : 30;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
