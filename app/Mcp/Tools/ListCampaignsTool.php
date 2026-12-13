<?php

namespace App\Mcp\Tools;

use App\Mcp\McpScope;
use App\Mcp\Tools\Concerns\AnswersForTheTokenOwner;
use App\Models\Campaign;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Carbon;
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

#[Name('list-campaigns')]
#[Title('List campaigns')]
#[Description('The campaigns this token reaches — all of them for who reads reports, otherwise the ones its owner created — each with its id, name, description, how many messages it holds and when the last one went out. Start here: the other tools take a campaign id from this list.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class ListCampaignsTool extends Tool
{
    use AnswersForTheTokenOwner;

    public function handle(Request $request, McpScope $scope): Response|ResponseFactory
    {
        if (! $scope->can('campaigns.view')) {
            return $this->refuse('This token belongs to someone who cannot see campaigns.');
        }

        $campaigns = $scope->campaigns()
            ->withCount('messages')
            ->withMax('messages as last_sent_at', 'sent_at')
            ->orderBy('name')
            ->get();

        return $this->answer([
            'campaigns' => $campaigns->map(fn (Campaign $campaign): array => [
                'id' => $campaign->id,
                'name' => $campaign->name,
                'slug' => $campaign->slug,
                'description' => $campaign->description,
                'messages' => (int) $campaign->messages_count,
                'last_sent_at' => $scope->can('messages.view-sent') && $campaign->last_sent_at !== null ? Carbon::parse($campaign->last_sent_at, 'UTC')->toIso8601String() : null,
                'created_at' => $campaign->created_at?->toIso8601String(),
            ])->all(),
            'count' => $campaigns->count(),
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
