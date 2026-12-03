<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Segment;
use App\Models\Subscriber;
use App\Support\SegmentRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

/**
 * Segments: saved rules that pick subscribers. The rules are the tree the interface builds:
 * `{"match": "all"|"any", "rules": [{"field", "operator", "value"} | {"match", "rules"}]}`.
 */
class SegmentController extends Controller
{
    #[OA\Get(path: '/api/v1/segments', operationId: 'segmentsIndex', summary: 'List segments', tags: ['Segments'], responses: [new OA\Response(response: 200, description: 'Segments with the number of subscribers each matches now')])]
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('segments.view'), 403);

        return response()->json(['data' => Segment::query()->orderBy('name')->get()->map(fn (Segment $segment): array => self::row($segment))]);
    }

    #[OA\Get(path: '/api/v1/segments/fields', operationId: 'segmentsFields', summary: 'What a rule can be about', description: 'Every field a rule can use, its kind, and the operators of each kind.', tags: ['Segments'], responses: [new OA\Response(response: 200, description: 'Catalogue of fields and operators')])]
    public function catalogue(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('segments.view'), 403);

        return response()->json(['fields' => SegmentRules::catalogue(), 'operators' => SegmentRules::OPERATORS]);
    }

    #[OA\Post(
        path: '/api/v1/segments/preview', operationId: 'segmentsPreview', summary: 'Count who a set of rules matches', tags: ['Segments'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['rules'], properties: [new OA\Property(property: 'rules', type: 'object')])),
        responses: [new OA\Response(response: 200, description: 'Subscribers matched, and how many of them can receive messages'), new OA\Response(response: 422, description: 'Rules not valid')],
    )]
    public function preview(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('segments.view'), 403);

        $rules = SegmentRules::normalise($request->input('rules'));
        $query = SegmentRules::apply(Subscriber::query(), $rules);

        return response()->json(['matching' => (clone $query)->count(), 'confirmed' => (clone $query)->where('status', 'confirmed')->count()]);
    }

    #[OA\Post(
        path: '/api/v1/segments', operationId: 'segmentsStore', summary: 'Create a segment', tags: ['Segments'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['name', 'rules'], properties: [
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'description', type: 'string', nullable: true),
            new OA\Property(property: 'rules', type: 'object'),
        ])),
        responses: [new OA\Response(response: 201, description: 'Created'), new OA\Response(response: 422, description: 'Validation problem')],
    )]
    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('segments.manage'), 403);

        $segment = Segment::create($this->validated($request));

        return response()->json(['data' => self::row($segment)], 201);
    }

    #[OA\Get(path: '/api/v1/segments/{segment}', operationId: 'segmentsShow', summary: 'Get a segment', tags: ['Segments'], parameters: [new OA\Parameter(name: 'segment', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'The segment')])]
    public function show(Request $request, Segment $segment): JsonResponse
    {
        abort_unless($request->user()->can('segments.view'), 403);

        return response()->json(['data' => self::row($segment)]);
    }

    #[OA\Put(path: '/api/v1/segments/{segment}', operationId: 'segmentsUpdate', summary: 'Update a segment', tags: ['Segments'], parameters: [new OA\Parameter(name: 'segment', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Updated')])]
    public function update(Request $request, Segment $segment): JsonResponse
    {
        abort_unless($request->user()->can('segments.manage'), 403);

        $segment->update($this->validated($request, $segment));

        return response()->json(['data' => self::row($segment)]);
    }

    #[OA\Delete(path: '/api/v1/segments/{segment}', operationId: 'segmentsDestroy', summary: 'Delete a segment', description: 'Refused while a message waiting to go out uses it.', tags: ['Segments'], parameters: [new OA\Parameter(name: 'segment', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 204, description: 'Deleted'), new OA\Response(response: 409, description: 'In use')])]
    public function destroy(Request $request, Segment $segment): JsonResponse
    {
        abort_unless($request->user()->can('segments.manage'), 403);
        abort_if($segment->messages()->whereIn('status', ['ready', 'sending', 'paused'])->exists(), 409, __('A message waiting to go out uses this segment.'));

        $segment->delete();

        return response()->json(null, 204);
    }

    /**
     * @return array{name: string, description: ?string, rules: array<string, mixed>}
     */
    private function validated(Request $request, ?Segment $segment = null): array
    {
        $data = $request->validate([
            'name' => [$segment ? 'sometimes' : 'required', 'string', 'max:255', Rule::unique('segments', 'name')->ignore($segment)],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        return $data + ($segment === null || $request->has('rules') ? ['rules' => SegmentRules::normalise($request->input('rules'))] : []);
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(Segment $segment): array
    {
        return [
            'id' => $segment->id,
            'name' => $segment->name,
            'description' => $segment->description,
            'rules' => $segment->rules,
            'subscribers_count' => $segment->subscribers()->count(),
            'updated_at' => $segment->updated_at?->toIso8601String(),
        ];
    }
}
