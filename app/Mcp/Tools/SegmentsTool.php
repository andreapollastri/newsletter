<?php

namespace App\Mcp\Tools;

use App\Mcp\McpScope;
use App\Mcp\Tools\Concerns\AnswersForTheTokenOwner;
use App\Models\Segment;
use App\Models\Subscriber;
use App\Support\SegmentRules;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('segments')]
#[Title('Segments')]
#[Description('Segments are saved rules that pick subscribers. action "list" returns the segments with their rules and how many subscribers each matches now; "fields" returns everything a rule can be about (status, tags, dates, activity, custom fields) with the operators of each kind; "preview" counts who a set of rules would match without saving; "create" saves a new segment (needs the permission to manage segments). Rules are a tree: {"match": "all"|"any", "rules": [{"field", "operator", "value"}, or a nested {"match", "rules"}]}. Tag conditions take the tag UUID as value. Counts only: no addresses.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class SegmentsTool extends Tool
{
    use AnswersForTheTokenOwner;

    public function handle(Request $request, McpScope $scope): Response|ResponseFactory
    {
        if (! $scope->can('segments.view')) {
            return $this->refuse('This token belongs to someone who cannot read segments.');
        }

        $action = (string) ($request->get('action') ?? 'list');

        try {
            return match ($action) {
                'list' => $this->answer(['segments' => Segment::query()->orderBy('name')->get()->map(fn (Segment $segment): array => ['id' => $segment->id, 'name' => $segment->name, 'description' => $segment->description, 'rules' => $segment->rules, 'subscribers' => $segment->subscribers()->count()])->all()]),
                'fields' => $this->answer(['fields' => SegmentRules::catalogue(), 'operators' => SegmentRules::OPERATORS]),
                'preview' => $this->answer($this->count(SegmentRules::normalise($request->get('rules')))),
                'create' => $this->create($request, $scope),
                default => $this->refuse('action must be one of: list, fields, preview, create.'),
            };
        } catch (ValidationException $e) {
            return $this->refuse(collect($e->errors())->flatten()->implode(' '));
        }
    }

    private function create(Request $request, McpScope $scope): Response|ResponseFactory
    {
        $name = trim((string) $request->get('name'));

        if ($scope->readOnly()) {
            return $this->refuse('This token only reads: creating a segment takes a token with the MCP permission.');
        }

        if (! $scope->can('segments.manage')) {
            return $this->refuse('This token belongs to someone who cannot create segments.');
        }

        if ($name === '' || mb_strlen($name) > 255 || Segment::query()->where('name', $name)->exists()) {
            return $this->refuse('Give the segment a name that no other segment has.');
        }

        $segment = Segment::create(['name' => $name, 'description' => $request->get('description'), 'rules' => SegmentRules::normalise($request->get('rules'))]);

        return $this->answer(['id' => $segment->id, 'name' => $segment->name] + $this->count($segment->rules));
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
