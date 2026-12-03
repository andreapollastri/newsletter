<?php

namespace App\Models;

use App\Support\UserLocale;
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
        'public_names',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_testing' => 'boolean',
            'is_public' => 'boolean',
            'public_names' => 'array',
        ];
    }

    protected static function booted(): void
    {
        // Whoever saves a tag — the page, the API, an import — the same holds: a testing tag is a
        // tool of who sends and is never public, and names for the public belong to a public tag.
        static::saving(function (Tag $tag): void {
            $tag->is_public = $tag->is_public && ! $tag->is_testing;

            $names = array_filter(array_map(
                fn (mixed $name): string => is_string($name) ? mb_substr(trim($name), 0, 80) : '',
                array_intersect_key($tag->public_names ?? [], array_flip(UserLocale::ALLOWED)),
            ));

            $tag->public_names = $tag->is_public && $names !== [] ? $names : null;
        });
    }

    /**
     * The public tags — the categories people see and choose for themselves: on the sign-up form,
     * on the unsubscribe page (to leave one and keep the rest) and in their preferences. In the
     * order of the names the reader sees.
     *
     * @return Collection<int, Tag>
     */
    public static function publicTopics(): Collection
    {
        return static::query()->where('is_public', true)->where('is_testing', false)->get()
            ->sortBy(fn (Tag $tag): string => mb_strtolower($tag->publicName()))->values();
    }

    /**
     * The name the public reads: the one written for their language, else the English one, else
     * the first one written, else the name of the tag.
     */
    public function publicName(?string $locale = null): string
    {
        $names = array_filter(array_map(fn (mixed $name): string => is_string($name) ? trim($name) : '', $this->public_names ?? []));

        return $names[$locale ?? app()->getLocale()] ?? $names['en'] ?? (array_values($names)[0] ?? $this->name);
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
