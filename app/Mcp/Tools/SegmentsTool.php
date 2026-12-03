<?php

namespace App\Mcp\Tools;

use App\Models\Segment;
use App\Models\Subscriber;
use App\Support\SegmentRules;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Segments are saved rules that pick subscribers. action "list" returns the segments with their rules and how many subscribers each matches now; "fields" returns everything a rule can be about (status, tags, dates, activity, custom fields) with the operators of each kind; "preview" counts who a set of rules would match without saving; "create" saves a new segment (needs the permission to manage segments). Rules are a tree: {"match": "all"|"any", "rules": [{"field", "operator", "value"}, or a nested {"match", "rules"}]}. Tag conditions take the tag UUID as value. Counts only: no addresses.')]
class SegmentsTool extends Tool
{
    public function handle(Request $request): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->can('segments.view')) {
            return Response::error('This token belongs to someone who cannot read segments.');
        }

        $action = (string) ($request->get('action') ?? 'list');

        try {
            return match ($action) {
                'list' => Response::json(['segments' => Segment::query()->orderBy('name')->get()->map(fn (Segment $segment): array => ['id' => $segment->id, 'name' => $segment->name, 'description' => $segment->description, 'rules' => $segment->rules, 'subscribers' => $segment->subscribers()->count()])]),
                'fields' => Response::json(['fields' => SegmentRules::catalogue(), 'operators' => SegmentRules::OPERATORS]),
                'preview' => Response::json($this->count(SegmentRules::normalise($request->get('rules')))),
                'create' => $this->create($request, $user->can('segments.manage')),
                default => Response::error('action must be one of: list, fields, preview, create.'),
            };
        } catch (ValidationException $e) {
            return Response::error(collect($e->errors())->flatten()->implode(' '));
        }
    }

    private function create(Request $request, bool $allowed): Response
    {
        $name = trim((string) $request->get('name'));

        if (! $allowed) {
            return Response::error('This token belongs to someone who cannot create segments.');
        }

        if ($name === '' || mb_strlen($name) > 255 || Segment::query()->where('name', $name)->exists()) {
            return Response::error('Give the segment a name that no other segment has.');
        }

        $segment = Segment::create(['name' => $name, 'description' => $request->get('description'), 'rules' => SegmentRules::normalise($request->get('rules'))]);

        return Response::json(['id' => $segment->id, 'name' => $segment->name] + $this->count($segment->rules));
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array{matching: int, confirmed: int}
     */
    private function count(array $rules): array
    {
        $query = SegmentRules::apply(Subscriber::query(), $rules);

        return ['matching' => (clone $query)->count(), 'confirmed' => (clone $query)->where('status', 'confirmed')->count()];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->description('list (default), fields, preview or create.')->enum(['list', 'fields', 'preview', 'create']),
            'rules' => $schema->object()->description('The rule tree, for preview and create.'),
            'name' => $schema->string()->description('Name of the new segment, for create.'),
            'description' => $schema->string()->description('Optional description, for create.'),
        ];
    }
}
