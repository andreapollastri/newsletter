<?php

namespace App\Mcp\Tools;

use App\Enums\MessageStatus;
use App\Mcp\McpScope;
use App\Mcp\Tools\Concerns\AnswersForTheTokenOwner;
use App\Models\Message;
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

#[Name('list-messages')]
#[Title('List messages')]
#[Description('The history of the messages, newest first: drafts, messages ready or scheduled, what is going out and what went out. Each one has its id, subject, campaign, status, audience, when it was scheduled or sent and — for who reads reports — how many emails left, and how many people opened and clicked. Filter by campaign, status or words of the subject. Use it to find a message before get-message, message-report or update-message, and to see what was sent and when.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class ListMessagesTool extends Tool
{
    use AnswersForTheTokenOwner;

    private const int PER_PAGE = 20;

    private const int MAX_PER_PAGE = 50;

    public function handle(Request $request, McpScope $scope): Response|ResponseFactory
    {
        if (! $scope->can('messages.view')) {
            return $this->refuse('This token belongs to someone who cannot see messages.');
        }

        $data = $request->validate([
            'campaign_id' => ['nullable', 'string'],
            'status' => ['nullable', 'in:'.implode(',', array_column(MessageStatus::cases(), 'value'))],
            'search' => ['nullable', 'string', 'max:255'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $campaign = filled($data['campaign_id'] ?? null) ? $scope->campaign($data['campaign_id']) : null;
        $withNumbers = $scope->can('reports.view');
        $limit = (int) ($data['limit'] ?? self::PER_PAGE);
        $page = (int) ($data['page'] ?? 1);

        $query = $scope->messages()
            // As in the interface: what only went to testing tags is not part of the history.
            ->excludeSentTestingOnly()
            ->when($campaign, fn (Builder $query) => $query->where('campaign_id', $campaign->id))
            ->when($data['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->when(filled($data['search'] ?? null), fn (Builder $query) => $query->whereLike('subject', '%'.trim((string) $data['search']).'%'));

        $total = (clone $query)->count();

        $messages = $query
            ->with(['campaign:id,name', 'tags:id,name', 'excludedTags:id,name', 'segment:id,name'])
            ->when($withNumbers, fn (Builder $query) => $query->withCount([
                'sends as emails_sent' => fn (Builder $sends) => $sends->whereNotNull('sent_at'),
                'sends as people_who_opened' => fn (Builder $sends) => $sends->whereNotNull('sent_at')->where('opens_count', '>', 0),
                'sends as people_who_clicked' => fn (Builder $sends) => $sends->whereNotNull('sent_at')->where('clicks_count', '>', 0),
            ]))
            // A history: by when a message went out, and by when it was written while it has not.
            ->orderByRaw('COALESCE(sent_at, created_at) DESC')
            ->orderByDesc('id')
            ->forPage($page, $limit)
            ->get();

        return $this->answer([
            'messages' => $messages->map(fn (Message $message): array => [
                'id' => $message->id,
                'subject' => $message->subject,
                'campaign' => ['id' => $message->campaign_id, 'name' => $message->campaign?->name],
                'status' => $message->status->value,
                'audience' => $message->audienceLabels(),
                'automated' => (bool) $message->is_automated,
                'scheduled_at' => $message->scheduled_at?->toIso8601String(),
                'sent_at' => $message->sent_at?->toIso8601String(),
                'updated_at' => $message->updated_at?->toIso8601String(),
            ] + ($withNumbers && $message->status->isOut() ? [
                'emails_sent' => (int) $message->emails_sent,
                'people_who_opened' => (int) $message->people_who_opened,
                'people_who_clicked' => (int) $message->people_who_clicked,
            ] : []))->all(),
            'total' => $total,
            'page' => $page,
            'more' => $total > $page * $limit,
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'campaign_id' => $schema->string()->description('Only the messages of this campaign (UUID from list-campaigns).')->format('uuid'),
            'status' => $schema->string()->description('Only the messages in this status.')->enum(array_column(MessageStatus::cases(), 'value')),
            'search' => $schema->string()->description('Words of the subject line.'),
            'limit' => $schema->integer()->description('How many to return: 20 by default, 50 at most.'),
            'page' => $schema->integer()->description('The page, from 1, when there are more.'),
        ];
    }
}
