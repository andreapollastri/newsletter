<?php

namespace App\Mcp\Tools;

use App\Mcp\McpScope;
use App\Mcp\Tools\Concerns\AnswersForTheTokenOwner;
use App\Models\ContentVersion;
use App\Models\Tag;
use Illuminate\Contracts\JsonSchema\JsonSchema;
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

#[Name('get-message')]
#[Title('Read a message')]
#[Description('One message as it was written: subject, preheader, the HTML and the plain-text part, its campaign and template, who it goes to (tags included and excluded, segment), its status and schedule, and the versions saved so far. Use it before rewriting a draft with update-message, to answer what a message said, or to compare what was sent with its numbers (message-report). Very long HTML is cut at 20,000 characters and marked as truncated.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class GetMessageTool extends Tool
{
    use AnswersForTheTokenOwner;

    public function handle(Request $request, McpScope $scope): Response|ResponseFactory
    {
        $message = $scope->message($request->get('message_id'));
        $message->loadMissing(['campaign:id,name', 'template:id,name', 'tags:id,name,is_testing', 'excludedTags:id,name', 'segment:id,name']);

        $html = McpScope::cut($message->html_content);
        $text = McpScope::cut($message->text_content);
        $tag = fn (Tag $tag): array => ['id' => $tag->id, 'name' => $tag->name];

        return $this->answer([
            'id' => $message->id,
            'subject' => $message->subject,
            'preheader' => $message->preheader,
            'status' => $message->status->value,
            'editable' => $scope->user()->can('update', $message),
            'automated' => (bool) $message->is_automated,
            'campaign' => ['id' => $message->campaign_id, 'name' => $message->campaign?->name],
            'template' => $message->template === null ? null : ['id' => $message->template->id, 'name' => $message->template->name],
            'audience' => [
                'summary' => $message->audienceLabels(),
                'tags' => $message->tags->map($tag)->all(),
                'excluded_tags' => $message->excludedTags->map($tag)->all(),
                'segment' => $message->segment === null ? null : ['id' => $message->segment->id, 'name' => $message->segment->name],
                'testing_only' => $message->tags->isNotEmpty() && $message->tags->every(fn (Tag $tag): bool => $tag->is_testing),
            ],
            'written_in_blocks' => $message->blocks !== null,
            'html_content' => $html['text'],
            'html_truncated' => $html['truncated'],
            'html_length' => $html['length'],
            'text_content' => $text['text'] === '' ? null : $text['text'],
            'scheduled_at' => $message->scheduled_at?->toIso8601String(),
            'sent_at' => $message->sent_at?->toIso8601String(),
            'created_at' => $message->created_at?->toIso8601String(),
            'updated_at' => $message->updated_at?->toIso8601String(),
            'versions' => $message->versions()->limit(10)->get()->map(fn (ContentVersion $version): array => [
                'number' => $version->number,
                'name' => $version->name,
                'saved_by' => $version->author_label,
                'saved_at' => $version->created_at?->toIso8601String(),
                'is_what_was_sent' => (bool) $version->is_sent,
                'restored_from' => $version->restored_from,
            ])->all(),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['message_id' => $schema->string()->description('UUID of the message, from list-messages.')->format('uuid')->required()];
    }
}
