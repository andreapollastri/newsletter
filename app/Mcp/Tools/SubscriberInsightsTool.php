<?php

namespace App\Mcp\Tools;

use App\Mcp\McpScope;
use App\Mcp\Tools\Concerns\AnswersForTheTokenOwner;
use App\Models\Subscriber;
use App\Models\Tag;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\DB;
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

#[Name('subscriber-insights')]
#[Title('Audience at a glance')]
#[Description('How big the list is and what it is made of: subscribers by status (confirmed, pending, unsubscribed, bounced…) and the fifteen tags with the most subscribers. For planning who to write to. Counts only: no names and no addresses.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class SubscriberInsightsTool extends Tool
{
    use AnswersForTheTokenOwner;

    public function handle(Request $request, McpScope $scope): Response|ResponseFactory
    {
        if (! $scope->can('subscribers.view')) {
            return $this->refuse('This token belongs to someone who cannot see subscribers.');
        }

        $byStatus = Subscriber::query()
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total): int => (int) $total)
            ->all();

        $topTags = Tag::query()
            ->withCount('subscribers')
            ->orderByDesc('subscribers_count')
            ->limit(15)
            ->get();

        return $this->answer([
            'total_subscribers' => array_sum($byStatus),
            'subscribers_by_status' => (object) $byStatus,
            'top_tags' => $topTags->map(fn (Tag $tag): array => ['id' => $tag->id, 'name' => $tag->name, 'is_testing' => (bool) $tag->is_testing, 'subscribers' => (int) $tag->subscribers_count])->all(),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
