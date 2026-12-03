<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The value of one custom field for one subscriber.
 *
 * @property string|null $value
 */
class SubscriberFieldValue extends Model
{
    protected $fillable = ['subscriber_id', 'custom_field_id', 'value', 'value_number', 'value_date'];

    /**
     * @return BelongsTo<CustomField, $this>
     */
    public function field(): BelongsTo
    {
        return $this->belongsTo(CustomField::class, 'custom_field_id');
    }

    /**
     * The columns that hold a parsed value of the given field.
     *
     * @return array{value: string, value_number: int|float|null, value_date: ?string}
     */
    public static function columnsFor(CustomField $field, mixed $value): array
    {
        return [
            'value' => match (true) {
                is_bool($value) => $value ? '1' : '0',
                is_array($value) => json_encode(array_values($value), JSON_UNESCAPED_UNICODE),
                default => (string) $value,
            },
            'value_number' => match ($field->type) {
                'number' => $value,
                'boolean' => $value ? 1 : 0,
                default => null,
            },
            'value_date' => $field->type === 'date' ? $value : null,
        ];
    }

    /**
     * The stored text back as a value of the field's type.
     */
    public function typed(): mixed
    {
        return match ($this->field->type) {
            'number' => $this->value === null ? null : $this->value + 0,
            'boolean' => $this->value === '1',
            'choices' => json_decode((string) $this->value, true) ?: [],
            default => $this->value,
        };
    }
}
