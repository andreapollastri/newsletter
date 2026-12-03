<?php

namespace App\Models;

use App\Models\Concerns\HasContentVersions;
use Database\Factories\TemplateFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Template extends Model
{
    use HasContentVersions;

    /** @use HasFactory<TemplateFactory> */
    use HasFactory;

    use HasUuids;
    use LogsActivity;

    protected $fillable = [
        'name',
        'html_content',
        'placeholders',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'placeholders' => 'array',
        ];
    }

    /**
     * @return HasMany<Message, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    protected static function booted(): void
    {
        // Templates have no parts saved separately: every way of saving one goes through here.
        static::saved(function (Template $template): void {
            if ($template->wasRecentlyCreated || $template->wasChanged(['name', 'html_content'])) {
                $author = auth()->user();
                $template->recordVersion($author instanceof User ? $author : null);
            }
        });
    }

    public function versionType(): string
    {
        return 'template';
    }

    /**
     * @return array{html_content: string, name: string}
     */
    public function versionSnapshot(): array
    {
        return ['html_content' => (string) $this->html_content, 'name' => (string) $this->name];
    }

    /**
     * The name is not brought back: it must stay unique, and renaming is not what a restore is for.
     *
     * @param  array<string, mixed>  $snapshot
     */
    public function applyVersionSnapshot(array $snapshot): void
    {
        if (! is_string($snapshot['html_content'] ?? null)) {
            return;
        }

        preg_match_all('/\{\{\s*([a-z_]+)\s*\}\}/', $snapshot['html_content'], $matches);

        // Saved quietly: the caller records the version, with the note of where it came from.
        $this->forceFill(['html_content' => $snapshot['html_content'], 'placeholders' => array_values(array_unique($matches[1]))])->saveQuietly();
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('templates');
    }
}
