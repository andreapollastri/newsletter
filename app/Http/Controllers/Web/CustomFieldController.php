<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\CustomField;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Audience → Custom fields: what the organisation keeps about subscribers besides name and address.
 */
class CustomFieldController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorizeManagement($request);

        return Inertia::render('fields/index', [
            'fields' => CustomField::query()->withCount(['values' => fn ($values) => $values->whereNotNull('value')])->orderBy('position')->orderBy('id')->get()
                ->map(fn (CustomField $field): array => self::row($field) + ['values_count' => $field->values_count]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeManagement($request);

        $data = $this->validated($request);

        CustomField::query()->create($data + [
            'key' => $this->uniqueKey($request->string('key')->toString() ?: $data['label']),
            'position' => (int) CustomField::query()->max('position') + 1,
        ]);

        return back()->with('success', __('Field created.'));
    }

    /**
     * The key and the type of a field stay as they were created: values and merge tags depend on them.
     */
    public function update(Request $request, CustomField $field): RedirectResponse
    {
        $this->authorizeManagement($request);

        $data = $this->validated($request, $field);

        // An option that subscribers already have cannot disappear from under them.
        if (in_array($field->type, ['choice', 'choices'], true)) {
            $removed = array_diff($field->options ?? [], $data['options'] ?? []);
            foreach ($removed as $option) {
                $pattern = $field->type === 'choice' ? $option : '%'.json_encode($option, JSON_UNESCAPED_UNICODE).'%';
                if ($field->values()->whereLike('value', $pattern)->exists()) {
                    return back()->withErrors(['options' => __('":option" is in use: remove it from subscribers first.', ['option' => $option])]);
                }
            }
        }

        $field->update(['label' => $data['label'], 'options' => $data['options']]);

        return back()->with('success', __('Field saved.'));
    }

    public function destroy(Request $request, CustomField $field): RedirectResponse
    {
        $this->authorizeManagement($request);

        $field->delete();

        return back()->with('success', __('Field deleted, with its values.'));
    }

    /**
     * @return array{id: int, key: string, label: string, type: string, options: list<string>}
     */
    public static function row(CustomField $field): array
    {
        return ['id' => $field->id, 'key' => $field->key, 'label' => $field->label, 'type' => $field->type, 'options' => array_values($field->options ?? [])];
    }

    private function authorizeManagement(Request $request): void
    {
        abort_unless($request->user()->can('fields.manage'), 403);
    }

    /**
     * @return array{label: string, type: string, options: ?list<string>}
     */
    private function validated(Request $request, ?CustomField $field = null): array
    {
        $type = $field?->type ?? $request->input('type');
        $needsOptions = in_array($type, ['choice', 'choices'], true);

        $data = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'key' => ['nullable', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_]*$/', Rule::unique('custom_fields', 'key')->ignore($field)],
            'type' => [$field === null ? 'required' : 'nullable', Rule::in(CustomField::TYPES)],
            'options' => [$needsOptions ? 'required' : 'nullable', 'array', 'max:100'],
            'options.*' => ['required', 'string', 'max:120', 'distinct', 'not_regex:/[|"]/'],
        ], [
            'key.regex' => __('Lower-case letters, numbers and underscores, starting with a letter.'),
            'options.*.not_regex' => __('Options cannot contain | or ".'),
        ]);

        return [
            'label' => $data['label'],
            'type' => (string) $type,
            'options' => $needsOptions ? array_values(array_map(trim(...), $data['options'])) : null,
        ];
    }

    private function uniqueKey(string $source): string
    {
        $base = Str::limit(Str::slug($source, '_') ?: 'field', 56, '');
        if (! preg_match('/^[a-z]/', $base)) {
            $base = "f_{$base}";
        }

        $key = $base;
        for ($suffix = 2; CustomField::query()->where('key', $key)->exists(); $suffix++) {
            $key = "{$base}_{$suffix}";
        }

        return $key;
    }
}
