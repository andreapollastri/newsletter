<?php

namespace App\Models;

use App\Support\SegmentRules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A group of subscribers described by rules, worked out again every time it is used.
 *
 * @property string $name
 * @property array<string, mixed> $rules
 */
class Segment extends Model
{
    use LogsActivity;

    protected $fillable = ['name', 'description', 'rules'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['rules' => 'array'];
    }

    /**
     * @return HasMany<Message, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /**
     * The subscribers that match the rules right now.
     *
     * @return Builder<Subscriber>
     */
    public function subscribers(): Builder
    {
        return SegmentRules::apply(Subscriber::query(), $this->rules);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['name', 'description', 'rules'])->logOnlyDirty()->dontLogEmptyChanges()->useLogName('segments');
    }
}
