<?php

namespace App\Support;

use App\Enums\SubscriberStatus;
use App\Models\CustomField;
use App\Models\Message;
use App\Models\Subscriber;
use App\Models\Tag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The rules of a segment: a tree of conditions joined by "all of" or "any of".
 *
 * Rules are data written by people, so nothing in them reaches the database as written: fields and
 * operators come from the catalogue below, values are checked against the type of their field, and
 * the query is built with bindings.
 */
final class SegmentRules
{
    public const int MAX_DEPTH = 3;

    public const int MAX_CONDITIONS = 50;

    /** Operators by kind of field. */
    public const array OPERATORS = [
        'text' => ['contains', 'not_contains', 'is', 'is_not', 'starts_with', 'ends_with', 'is_empty', 'is_not_empty'],
        'status' => ['is', 'is_not'],
        'tag' => ['has', 'has_not'],
        'date' => ['before', 'after', 'in_last_days', 'not_in_last_days', 'is_empty', 'is_not_empty'],
        'number' => ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'is_empty', 'is_not_empty'],
        'boolean' => ['is_true', 'is_false'],
        'choice' => ['is', 'is_not', 'is_empty', 'is_not_empty'],
        'choices' => ['includes', 'excludes', 'is_empty', 'is_not_empty'],
        'activity' => ['in_last_days', 'not_in_last_days'],
        'message' => ['did', 'did_not'],
    ];

    private const array WITHOUT_VALUE = ['is_empty', 'is_not_empty', 'is_true', 'is_false'];

    private const array CONSENT_SOURCES = ['form', 'admin', 'import', 'api', 'legacy'];

    /**
     * Everything a rule can be about, for the rule builder and for validation.
     *
     * @return list<array{field: string, label: string, kind: string, group: string, options?: list<string>}>
     */
    public static function catalogue(): array
    {
        $fields = [
            ['field' => 'email', 'label' => 'Email', 'kind' => 'text', 'group' => 'Subscriber'],
            ['field' => 'name', 'label' => 'Name', 'kind' => 'text', 'group' => 'Subscriber'],
            ['field' => 'status', 'label' => 'Status', 'kind' => 'status', 'group' => 'Subscriber', 'options' => array_column(SubscriberStatus::cases(), 'value')],
            ['field' => 'tag', 'label' => 'Tag', 'kind' => 'tag', 'group' => 'Subscriber'],
            ['field' => 'subscribed_at', 'label' => 'Added', 'kind' => 'date', 'group' => 'Subscriber'],
            ['field' => 'confirmed_at', 'label' => 'Confirmed', 'kind' => 'date', 'group' => 'Subscriber'],
            ['field' => 'consent_source', 'label' => 'Consent given through', 'kind' => 'choice', 'group' => 'Subscriber', 'options' => self::CONSENT_SOURCES],
            ['field' => 'bounced', 'label' => 'Has bounced', 'kind' => 'boolean', 'group' => 'Activity'],
            ['field' => 'received', 'label' => 'Received a message', 'kind' => 'activity', 'group' => 'Activity'],
            ['field' => 'opened', 'label' => 'Opened a message', 'kind' => 'activity', 'group' => 'Activity'],
            ['field' => 'clicked', 'label' => 'Clicked a link', 'kind' => 'activity', 'group' => 'Activity'],
            ['field' => 'received_message', 'label' => 'Received the message', 'kind' => 'message', 'group' => 'Activity'],
            ['field' => 'opened_message', 'label' => 'Opened the message', 'kind' => 'message', 'group' => 'Activity'],
            ['field' => 'clicked_message', 'label' => 'Clicked in the message', 'kind' => 'message', 'group' => 'Activity'],
        ];

        foreach (CustomField::query()->orderBy('position')->orderBy('id')->get() as $field) {
            $fields[] = array_filter([
                'field' => "field:{$field->key}",
                'label' => $field->label,
                'kind' => $field->type,
                'group' => 'Custom fields',
                'options' => in_array($field->type, ['choice', 'choices'], true) ? array_values($field->options ?? []) : null,
            ], fn (mixed $value): bool => $value !== null);
        }

        return $fields;
    }

    /**
     * Checks a tree of rules and returns it in its stored form.
     *
     * @return array{match: string, rules: list<array<string, mixed>>}
     *
     * @throws ValidationException
     */
    public static function normalise(mixed $rules, string $attribute = 'rules'): array
    {
        $catalogue = collect(self::catalogue())->keyBy('field')->all();
        $count = 0;

        $fail = fn (string $message): never => throw ValidationException::withMessages([$attribute => $message]);

        $walk = function (mixed $node, int $depth) use (&$walk, &$count, $catalogue, $fail): array {
            if (! is_array($node)) {
                $fail(__('The rules of the segment are not valid.'));
            }

            if (array_key_exists('rules', $node)) {
                if ($depth > self::MAX_DEPTH || ! is_array($node['rules'])) {
                    $fail(__('The rules of the segment are nested too deeply.'));
                }

                return [
                    'match' => ($node['match'] ?? 'all') === 'any' ? 'any' : 'all',
                    'rules' => array_values(array_map(fn (mixed $child): array => $walk($child, $depth + 1), $node['rules'])),
                ];
            }

            if (++$count > self::MAX_CONDITIONS) {
                $fail(__('A segment can have at most :count conditions.', ['count' => self::MAX_CONDITIONS]));
            }

            $definition = $catalogue[$node['field'] ?? ''] ?? $fail(__('A rule is about something that does not exist (any more).'));
            $operator = $node['operator'] ?? null;

            if (! in_array($operator, self::OPERATORS[$definition['kind']], true)) {
                $fail(__('A rule has no valid condition.'));
            }

            return [
                'field' => $definition['field'],
                'operator' => $operator,
                'value' => in_array($operator, self::WITHOUT_VALUE, true) ? null : self::value($definition, $operator, $node['value'] ?? null, $fail),
            ];
        };

        $root = $walk(is_array($rules) && array_key_exists('rules', $rules) ? $rules : ['match' => 'all', 'rules' => []], 1);

        return $root;
    }

    /**
     * @param  array{field: string, kind: string, options?: list<string>}  $definition
     */
    private static function value(array $definition, string $operator, mixed $value, callable $fail): mixed
    {
        $missing = __('A rule is missing its value.');

        if (in_array($operator, ['in_last_days', 'not_in_last_days'], true)) {
            return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3650]]) ?: $fail(__('The number of days must be between 1 and 3650.'));
        }

        return match ($definition['kind']) {
            'text' => is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, 255) : $fail($missing),
            'status', 'choice', 'choices' => is_string($value) && in_array($value, $definition['options'] ?? [], true) ? $value : $fail($missing),
            // Checked to be an id before asking the database: PostgreSQL refuses anything else for a uuid column.
            'tag' => Str::isUuid($value) && Tag::query()->whereKey($value)->exists() ? $value : $fail(__('A rule uses a tag that does not exist (any more).')),
            'message' => Str::isUuid($value) && Message::query()->whereKey($value)->exists() ? $value : $fail(__('A rule uses a message that does not exist (any more).')),
            'date' => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) !== false ? $value : $fail($missing),
            'number' => is_numeric($value) ? $value + 0 : $fail($missing),
            default => $fail($missing),
        };
    }

    /**
     * Narrows a query of subscribers to those who match the rules. An empty tree matches everybody.
     *
     * @param  Builder<Subscriber>  $query
     * @param  array<string, mixed>  $rules
     * @return Builder<Subscriber>
     */
    public static function apply(Builder $query, array $rules): Builder
    {
        $fields = CustomField::query()->get()->keyBy('key');

        return $query->where(fn (Builder $group) => self::group($group, $rules, $fields->all()));
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, CustomField>  $fields
     */
    private static function group(Builder $query, array $node, array $fields): void
    {
        $any = ($node['match'] ?? 'all') === 'any';

        foreach ($node['rules'] ?? [] as $child) {
            $query->where(function (Builder $inner) use ($child, $fields): void {
                if (array_key_exists('rules', $child)) {
                    self::group($inner, $child, $fields);
                } else {
                    self::condition($inner, (string) $child['field'], (string) $child['operator'], $child['value'] ?? null, $fields);
                }
            }, boolean: $any ? 'or' : 'and');
        }
    }

    /**
     * @param  array<string, CustomField>  $fields
     */
    private static function condition(Builder $query, string $field, string $operator, mixed $value, array $fields): void
    {
        if (str_starts_with($field, 'field:')) {
            $custom = $fields[substr($field, 6)] ?? null;

            // A field deleted after the segment was saved matches nobody rather than everybody.
            $custom === null ? $query->whereRaw('1 = 0') : self::custom($query, $custom, $operator, $value);

            return;
        }

        match ($field) {
            'email', 'name' => self::text($query, $field, $operator, (string) $value),
            'status' => $query->where('status', $operator === 'is' ? '=' : '!=', $value),
            'tag' => $operator === 'has'
                ? $query->whereHas('tags', fn (Builder $tags) => $tags->where('tags.id', $value))
                : $query->whereDoesntHave('tags', fn (Builder $tags) => $tags->where('tags.id', $value)),
            'subscribed_at' => self::date($query, 'created_at', $operator, $value),
            'confirmed_at' => self::date($query, 'confirmed_at', $operator, $value),
            'consent_source' => self::has($query, in_array($operator, ['is', 'is_not_empty'], true), 'consents', fn (Builder $consents) => $consents
                ->whereNotNull('granted_at')->whereNull('revoked_at')
                ->when($value !== null, fn (Builder $inner) => $inner->where('source', $value))),
            'bounced' => $query->where(fn (Builder $inner) => $operator === 'is_true'
                ? $inner->where('status', SubscriberStatus::Bounced)->orWhereExists(fn ($bounces) => $bounces->from('bounces')->whereColumn('bounces.email', 'subscribers.email'))
                : $inner->where('status', '!=', SubscriberStatus::Bounced)->whereNotExists(fn ($bounces) => $bounces->from('bounces')->whereColumn('bounces.email', 'subscribers.email'))),
            'received' => self::has($query, $operator === 'in_last_days', 'messageSends', fn (Builder $sends) => $sends->where('sent_at', '>=', self::daysAgo($value))),
            'opened' => self::has($query, $operator === 'in_last_days', 'messageSends', fn (Builder $sends) => $sends->whereHas('opens', fn (Builder $opens) => $opens->where('opened_at', '>=', self::daysAgo($value)))),
            'clicked' => self::has($query, $operator === 'in_last_days', 'messageSends', fn (Builder $sends) => $sends->whereHas('clicks', fn (Builder $clicks) => $clicks->where('clicked_at', '>=', self::daysAgo($value)))),
            'received_message' => self::has($query, $operator === 'did', 'messageSends', fn (Builder $sends) => $sends->where('message_id', $value)->whereNotNull('sent_at')),
            'opened_message' => self::has($query, $operator === 'did', 'messageSends', fn (Builder $sends) => $sends->where('message_id', $value)->where('opens_count', '>', 0)),
            'clicked_message' => self::has($query, $operator === 'did', 'messageSends', fn (Builder $sends) => $sends->where('message_id', $value)->where('clicks_count', '>', 0)),
            default => $query->whereRaw('1 = 0'),
        };
    }

    private static function has(Builder $query, bool $positive, string $relation, callable $constraint): void
    {
        $positive ? $query->whereHas($relation, $constraint) : $query->whereDoesntHave($relation, $constraint);
    }

    private static function text(Builder $query, string $column, string $operator, string $value): void
    {
        $escaped = self::escape($value);

        match ($operator) {
            'contains' => $query->whereLike($column, "%{$escaped}%"),
            'not_contains' => $query->where(fn (Builder $inner) => $inner->whereNull($column)->orWhereNotLike($column, "%{$escaped}%")),
            'is' => $query->whereLike($column, $escaped),
            'is_not' => $query->where(fn (Builder $inner) => $inner->whereNull($column)->orWhereNotLike($column, $escaped)),
            'starts_with' => $query->whereLike($column, "{$escaped}%"),
            'ends_with' => $query->whereLike($column, "%{$escaped}"),
            'is_empty' => $query->where(fn (Builder $inner) => $inner->whereNull($column)->orWhere($column, '')),
            'is_not_empty' => $query->whereNotNull($column)->where($column, '!=', ''),
        };
    }

    private static function date(Builder $query, string $column, string $operator, mixed $value): void
    {
        // A day is a day of the organisation: its start is brought to UTC, where dates are stored.
        $dayStart = fn (string $day): Carbon => Carbon::parse($day, Timezones::organisation())->startOfDay()->utc();

        match ($operator) {
            'before' => $query->where($column, '<', $dayStart((string) $value)),
            'after' => $query->where($column, '>=', $dayStart((string) $value)->addDay()),
            'in_last_days' => $query->where($column, '>=', self::daysAgo($value)),
            'not_in_last_days' => $query->where(fn (Builder $inner) => $inner->whereNull($column)->orWhere($column, '<', self::daysAgo($value))),
            'is_empty' => $query->whereNull($column),
            'is_not_empty' => $query->whereNotNull($column),
        };
    }

    /**
     * Makes `%` and `_` in a value mean themselves. SQLite has no escape character for LIKE unless one
     * is declared, so there they stay wildcards: a search can only find a little more, never less.
     */
    private static function escape(string $value): string
    {
        return DB::connection()->getDriverName() === 'sqlite' ? $value : addcslashes($value, '%_\\');
    }

    private static function daysAgo(mixed $days): Carbon
    {
        return Carbon::now('UTC')->subDays((int) $days);
    }

    /**
     * Conditions on a custom field. The negative ones ("is not", "does not contain"…) also match
     * subscribers who have no value for the field.
     */
    private static function custom(Builder $query, CustomField $field, string $operator, mixed $value): void
    {
        $of = fn (Builder $values) => $values->where('custom_field_id', $field->id)->whereNotNull('value');
        $escaped = self::escape((string) (is_scalar($value) ? $value : ''));
        $quoted = self::escape((string) json_encode((string) (is_scalar($value) ? $value : ''), JSON_UNESCAPED_UNICODE));

        [$positive, $constraint] = match ($operator) {
            'is_not_empty' => [true, $of],
            'is_empty' => [false, $of],
            'is_true' => [true, fn (Builder $values) => $of($values)->where('value', '1')],
            'is_false' => [false, fn (Builder $values) => $of($values)->where('value', '1')],
            'is' => [true, fn (Builder $values) => $of($values)->whereLike('value', $escaped)],
            'is_not' => [false, fn (Builder $values) => $of($values)->whereLike('value', $escaped)],
            'contains' => [true, fn (Builder $values) => $of($values)->whereLike('value', "%{$escaped}%")],
            'not_contains' => [false, fn (Builder $values) => $of($values)->whereLike('value', "%{$escaped}%")],
            'starts_with' => [true, fn (Builder $values) => $of($values)->whereLike('value', "{$escaped}%")],
            'ends_with' => [true, fn (Builder $values) => $of($values)->whereLike('value', "%{$escaped}")],
            // Several choices are stored as a JSON list: one of them is there when its quoted text is.
            'includes' => [true, fn (Builder $values) => $of($values)->whereLike('value', "%{$quoted}%")],
            'excludes' => [false, fn (Builder $values) => $of($values)->whereLike('value', "%{$quoted}%")],
            'eq' => [true, fn (Builder $values) => $of($values)->where('value_number', '=', $value)],
            'neq' => [false, fn (Builder $values) => $of($values)->where('value_number', '=', $value)],
            'gt' => [true, fn (Builder $values) => $of($values)->where('value_number', '>', $value)],
            'gte' => [true, fn (Builder $values) => $of($values)->where('value_number', '>=', $value)],
            'lt' => [true, fn (Builder $values) => $of($values)->where('value_number', '<', $value)],
            'lte' => [true, fn (Builder $values) => $of($values)->where('value_number', '<=', $value)],
            'before' => [true, fn (Builder $values) => $of($values)->where('value_date', '<', $value)],
            'after' => [true, fn (Builder $values) => $of($values)->where('value_date', '>', $value)],
            'in_last_days' => [true, fn (Builder $values) => $of($values)->whereBetween('value_date', [self::daysAgo($value)->toDateString(), Carbon::now('UTC')->toDateString()])],
            'not_in_last_days' => [false, fn (Builder $values) => $of($values)->whereBetween('value_date', [self::daysAgo($value)->toDateString(), Carbon::now('UTC')->toDateString()])],
            default => [true, fn (Builder $values) => $values->whereRaw('1 = 0')],
        };

        self::has($query, $positive, 'fieldValues', $constraint);
    }
}
