<?php

namespace App\Models;

use App\Enums\MessageStatus;
use App\Models\Concerns\HasContentVersions;
use App\Support\EmailBlocks;
use App\Support\EmailTheme;
use App\Support\TemplateDesign;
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
        'design',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'placeholders' => 'array',
            'design' => 'array',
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
            if ($template->wasRecentlyCreated || $template->wasChanged(['name', 'html_content', 'design'])) {
                $author = auth()->user();
                $template->recordVersion($author instanceof User ? $author : null);
            }

            if (! $template->wasRecentlyCreated && $template->wasChanged('design')) {
                $template->restyleMessages();
            }
        });
    }

    /**
     * Whether the template was made in the gallery and keeps a design the Design panel can change.
     */
    public function hasDesign(): bool
    {
        return is_array($this->design);
    }

    /**
     * Draws again, with the new design, the messages written in blocks that use this template and have
     * not gone out yet: their headings, buttons and quotes keep fitting the frame. Sent messages stay
     * exactly as they were received.
     */
    public function restyleMessages(): void
    {
        $theme = EmailTheme::forTemplate($this);

        $this->messages()
            ->whereNotNull('blocks')
            ->whereIn('status', [MessageStatus::Draft->value, MessageStatus::Ready->value])
            ->each(function (Message $message) use ($theme): void {
                if (is_array($message->blocks) && $message->blocks !== []) {
                    $message->forceFill(['html_content' => EmailBlocks::render($message->blocks, $theme)])->saveQuietly();
                }
            });
    }

    public function versionType(): string
    {
        return 'template';
    }

    /**
     * @return array{design: array<string, mixed>|null, html_content: string, name: string}
     */
    public function versionSnapshot(): array
    {
        return ['design' => $this->design, 'html_content' => (string) $this->html_content, 'name' => (string) $this->name];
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

        $attributes = ['html_content' => $snapshot['html_content'], 'placeholders' => array_values(array_unique($matches[1]))];

        // A version saved before templates had a design leaves the design as it is.
        if (array_key_exists('design', $snapshot)) {
            $attributes['design'] = is_array($snapshot['design']) ? TemplateDesign::normalise($snapshot['design']) : null;
        }

        // Saved quietly: the caller records the version, with the note of where it came from.
        $this->forceFill($attributes)->saveQuietly();

        if (array_key_exists('design', $attributes)) {
            $this->restyleMessages();
        }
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
