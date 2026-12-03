<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Something the organisation wants to know about its subscribers besides name and address.
 *
 * @property string $key
 * @property string $label
 * @property string $type
 * @property list<string>|null $options
 */
class CustomField extends Model
{
    use LogsActivity;

    public const array TYPES = ['text', 'number', 'date', 'boolean', 'choice', 'choices'];

    protected $fillable = ['key', 'label', 'type', 'options', 'position'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['options' => 'array', 'position' => 'integer'];
    }

    /**
     * @return HasMany<SubscriberFieldValue, $this>
     */
    public function values(): HasMany
    {
        return $this->hasMany(SubscriberFieldValue::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['key', 'label', 'type', 'options'])->logOnlyDirty()->dontLogEmptyChanges()->useLogName('fields');
    }

    /**
     * Turns what a person typed, a file contained or the API received into the value kept for this
     * field. Empty becomes `null`.
     *
     * @return string|float|int|bool|list<string>|null
     *
     * @throws InvalidArgumentException when the value does not fit the type of the field
     */
    public function parse(mixed $raw): mixed
    {
        if (is_string($raw)) {
            $raw = trim($raw);
        }

        if ($raw === null || $raw === '' || $raw === []) {
            return null;
        }

        return match ($this->type) {
            'text' => is_scalar($raw) ? mb_substr((string) $raw, 0, 2000) : $this->reject(),
            'number' => $this->parseNumber($raw),
            'date' => $this->parseDate($raw),
            'boolean' => $this->parseBoolean($raw),
            'choice' => is_scalar($raw) && in_array((string) $raw, $this->options ?? [], true) ? (string) $raw : $this->reject(),
            'choices' => $this->parseChoices($raw),
            default => $this->reject(),
        };
    }

    private function reject(): never
    {
        throw new InvalidArgumentException("The value does not fit the field [{$this->key}].");
    }

    private function parseNumber(mixed $raw): int|float
    {
        $text = is_string($raw) ? str_replace(',', '.', $raw) : $raw;

        return is_numeric($text) ? $text + 0 : $this->reject();
    }

    private function parseDate(mixed $raw): string
    {
        $day = is_string($raw) ? substr($raw, 0, 10) : '';

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
            $this->reject();
        }

        [$year, $month, $date] = array_map(intval(...), explode('-', $day));

        return checkdate($month, $date, $year) ? $day : $this->reject();
    }

    private function parseBoolean(mixed $raw): bool
    {
        if (is_bool($raw)) {
            return $raw;
        }

        $text = mb_strtolower(is_scalar($raw) ? (string) $raw : '');

        return match (true) {
            in_array($text, ['1', 'true', 'yes', 'y', 'si', 'sì', 'oui', 'ja', 'sim', 'x'], true) => true,
            in_array($text, ['0', 'false', 'no', 'n', 'non', 'nein', 'não', 'nao'], true) => false,
            default => $this->reject(),
        };
    }

    /**
     * Several choices arrive as a list, or as text separated by `|` (in a file).
     *
     * @return list<string>|null
     */
    private function parseChoices(mixed $raw): ?array
    {
        $values = is_array($raw) ? $raw : array_map(trim(...), explode('|', is_scalar($raw) ? (string) $raw : ''));
        $values = array_values(array_unique(array_filter($values, fn (mixed $value): bool => is_string($value) && $value !== '')));

        if (array_diff($values, $this->options ?? []) !== []) {
            $this->reject();
        }

        return $values === [] ? null : $values;
    }
}
