<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CustomField;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

/**
 * Custom fields of subscribers. Key and type are set once: values are stored by type.
 */
class FieldController extends Controller
{
    #[OA\Get(path: '/api/v1/fields', operationId: 'fieldsIndex', summary: 'List custom fields', tags: ['Fields'], responses: [new OA\Response(response: 200, description: 'Custom fields in display order')])]
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('subscribers.view') || $request->user()->can('fields.manage'), 403);

        return response()->json(['data' => CustomField::query()->orderBy('position')->orderBy('id')->get()->map(self::row(...))]);
    }

    #[OA\Post(
        path: '/api/v1/fields', operationId: 'fieldsStore', summary: 'Create a custom field', tags: ['Fields'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['label', 'type'], properties: [
            new OA\Property(property: 'label', type: 'string'),
            new OA\Property(property: 'key', type: 'string', description: 'Lower-case letters, digits and underscores; made from the label when left out'),
            new OA\Property(property: 'type', type: 'string', enum: ['text', 'number', 'date', 'boolean', 'choice', 'choices']),
            new OA\Property(property: 'options', type: 'array', items: new OA\Items(type: 'string'), description: 'For `choice` and `choices`'),
        ])),
        responses: [new OA\Response(response: 201, description: 'Created'), new OA\Response(response: 422, description: 'Validation problem')],
    )]
    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('fields.manage'), 403);

        $data = $request->validate([
            'label' => ['required', 'string', 'max:255'],
            'key' => ['sometimes', 'string', 'max:60', 'regex:/^[a-z][a-z0-9_]*$/', 'unique:custom_fields,key'],
            'type' => ['required', Rule::in(CustomField::TYPES)],
            'options' => [Rule::requiredIf(fn () => in_array($request->input('type'), ['choice', 'choices'], true)), 'array', 'max:100'],
            'options.*' => ['string', 'max:100', 'distinct'],
        ]);

        $key = $data['key'] ?? Str::of($data['label'])->ascii()->snake()->replaceMatches('/[^a-z0-9_]/', '')->ltrim('0123456789_')->limit(60, '')->value();
        abort_if($key === '' || CustomField::query()->where('key', $key)->exists(), 422, __('Choose a key for this field: one could not be made from its name.'));

        $field = CustomField::create([
            'key' => $key,
            'label' => $data['label'],
            'type' => $data['type'],
            'options' => in_array($data['type'], ['choice', 'choices'], true) ? array_values($data['options']) : null,
            'position' => (int) CustomField::query()->max('position') + 1,
        ]);

        return response()->json(['data' => self::row($field)], 201);
    }

    #[OA\Get(path: '/api/v1/fields/{field}', operationId: 'fieldsShow', summary: 'Get a custom field', tags: ['Fields'], parameters: [new OA\Parameter(name: 'field', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'The field')])]
    public function show(Request $request, CustomField $field): JsonResponse
    {
        abort_unless($request->user()->can('subscribers.view') || $request->user()->can('fields.manage'), 403);

        return response()->json(['data' => self::row($field)]);
    }

    #[OA\Put(
        path: '/api/v1/fields/{field}', operationId: 'fieldsUpdate', summary: 'Rename a custom field or add choices', description: 'Key and type cannot change. Choices can be added, not removed.', tags: ['Fields'],
        parameters: [new OA\Parameter(name: 'field', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'Updated')],
    )]
    public function update(Request $request, CustomField $field): JsonResponse
    {
        abort_unless($request->user()->can('fields.manage'), 403);

        $data = $request->validate([
            'label' => ['sometimes', 'string', 'max:255'],
            'options' => ['sometimes', 'array', 'max:100'],
            'options.*' => ['string', 'max:100', 'distinct'],
        ]);

        $field->fill(array_intersect_key($data, ['label' => true]));

        if (isset($data['options']) && in_array($field->type, ['choice', 'choices'], true)) {
            $field->options = array_values(array_unique([...($field->options ?? []), ...$data['options']]));
        }

        $field->save();

        return response()->json(['data' => self::row($field)]);
    }

    #[OA\Delete(path: '/api/v1/fields/{field}', operationId: 'fieldsDestroy', summary: 'Delete a custom field and its values', tags: ['Fields'], parameters: [new OA\Parameter(name: 'field', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 204, description: 'Deleted')])]
    public function destroy(Request $request, CustomField $field): JsonResponse
    {
        abort_unless($request->user()->can('fields.manage'), 403);

        $field->delete();

        return response()->json(null, 204);
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(CustomField $field): array
    {
        return ['id' => $field->id, 'key' => $field->key, 'label' => $field->label, 'type' => $field->type, 'options' => $field->options ?? [], 'merge_tag' => '{{field.'.$field->key.'}}'];
    }
}
