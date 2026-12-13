<?php

namespace App\Mcp\Tools;

use App\Mcp\McpScope;
use App\Mcp\Tools\Concerns\AnswersForTheTokenOwner;
use App\Models\Tag;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-tags')]
#[Title('List tags')]
#[Description('The tags subscribers carry, each with its id, whether it is a testing tag (a few internal addresses to try a message on, kept out of the statistics) and how many subscribers have it. Tags choose who receives a message (tag_ids, excluded_tag_ids) and are what segment rules about tags refer to. Counts only: no addresses.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class ListTagsTool extends Tool
{
    use AnswersForTheTokenOwner;

    public function handle(Request $request, McpScope $scope): Response|ResponseFactory
    {
        if (! $scope->can('subscribers.view') && ! $scope->can('tags.manage') && ! $scope->can('messages.create')) {
            return $this->refuse('This token belongs to someone who cannot see tags.');
        }

        $search = trim((string) $request->get('search'));
        $tags = Tag::query()
            ->when($search !== '', fn (Builder $query) => $query->whereLike('name', "%{$search}%"))
            ->withCount('subscribers')
            ->orderBy('name')
            ->limit(200)
            ->get();

        return $this->answer([
            'tags' => $tags->map(fn (Tag $tag): array => ['id' => $tag->id, 'name' => $tag->name, 'is_testing' => (bool) $tag->is_testing, 'subscribers' => (int) $tag->subscribers_count])->all(),
            'count' => $tags->count(),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['search' => $schema->string()->description('Only the tags whose name contains these words.')];
    }
}
