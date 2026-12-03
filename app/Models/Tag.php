<?php

namespace App\Models;

use Database\Factories\TagFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Tag extends Model
{
    /** @use HasFactory<TagFactory> */
    use HasFactory;

    use HasUuids;
    use LogsActivity;

    protected $fillable = [
        'name',
        'is_testing',
        'is_public',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_testing' => 'boolean',
            'is_public' => 'boolean',
        ];
    }

    /**
     * The tags people see and choose for themselves, on the sign-up form and in their preferences.
     *
     * @return Collection<int, Tag>
     */
    public static function publicTopics(): Collection
    {
        return static::query()->where('is_public', true)->where('is_testing', false)->orderBy('name')->get();
    }

    /**
     * @return BelongsToMany<Subscriber, $this>
     */
    public function subscribers(): BelongsToMany
    {
        return $this->belongsToMany(Subscriber::class)->withTimestamps();
    }

    /**
     * @return BelongsToMany<Message, $this>
     */
    public function messages(): BelongsToMany
    {
        return $this->belongsToMany(Message::class);
    }

    /**
     * @return BelongsToMany<Message, $this>
     */
    public function excludedFromMessages(): BelongsToMany
    {
        return $this->belongsToMany(Message::class, 'message_excluded_tag');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'is_testing'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('tags');
    }
}
