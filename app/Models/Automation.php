<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A sequence each person goes through on their own: emails, waits, tags.
 *
 * @property int $id
 * @property string $name
 * @property string $status
 * @property string $trigger
 * @property ?string $trigger_tag_id
 * @property list<array<string, mixed>> $steps
 * @property ?Carbon $activated_at
 */
class Automation extends Model
{
    use LogsActivity;

    public const string DRAFT = 'draft';

    public const string ACTIVE = 'active';

    public const string PAUSED = 'paused';

    /** What starts a run: a confirmed subscription, or a tag given to somebody. */
    public const array TRIGGERS = ['subscribed', 'tag_added'];

    protected $fillable = ['name', 'status', 'trigger', 'trigger_tag_id', 'steps', 'activated_at', 'created_by'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['steps' => 'array', 'activated_at' => 'datetime'];
    }

    /**
     * @return HasMany<AutomationRun, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(AutomationRun::class);
    }

    /**
     * @return BelongsTo<Tag, $this>
     */
    public function triggerTag(): BelongsTo
    {
        return $this->belongsTo(Tag::class, 'trigger_tag_id');
    }

    /**
     * The messages its steps send.
     *
     * @return list<string>
     */
    public function messageIds(): array
    {
        return array_values(array_filter(array_column(array_filter($this->steps ?? [], fn (array $step): bool => $step['type'] === 'send'), 'message_id')));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('automations')->logOnly(['name', 'status', 'trigger', 'trigger_tag_id', 'steps'])->logOnlyDirty()->dontLogEmptyChanges();
    }
}
