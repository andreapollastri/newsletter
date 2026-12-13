<?php

namespace App\Mcp\Tools;

use App\Enums\MessageStatus;
use App\Mcp\McpScope;
use App\Mcp\Tools\Concerns\AnswersForTheTokenOwner;
use App\Models\Message;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('create-newsletter-message')]
#[Title('Create a message')]
#[Description('Saves a new message in a campaign: subject, HTML, the template it is written in and who it goes to (tags to include and to exclude, or a segment). It is saved as a draft — or as "ready" when asked, if the owner of the token may send. Nothing is sent and nothing is scheduled from here: a person reviews the message and sends it from the application. Take the ids from list-campaigns, list-templates, list-tags and segments.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class CreateNewsletterMessageTool extends Tool
{
    use AnswersForTheTokenOwner;

    public function shouldRegister(McpScope $scope): bool
    {
        return $scope->canWrite('messages.create');
    }

    public function handle(Request $request, McpScope $scope): Response|ResponseFactory
    {
        if (! $scope->canWrite('messages.create')) {
            return $this->refuse('This token cannot create messages.');
        }

        $validated = $request->validate([
            'campaign_id' => ['required', 'string'],
            'template_id' => ['required', 'uuid', 'exists:templates,id'],
            'subject' => ['required', 'string', 'max:255'],
            'preheader' => ['nullable', 'string', 'max:255'],
            'html_content' => ['required', 'string', 'max:500000'],
            'status' => ['nullable', 'in:draft,ready'],
            'tag_ids' => ['nullable', 'array'],
            'tag_ids.*' => ['uuid', 'exists:tags,id'],
            'excluded_tag_ids' => ['nullable', 'array'],
            'excluded_tag_ids.*' => ['uuid', 'exists:tags,id'],
            'segment_id' => ['nullable', 'integer', 'exists:segments,id'],
        ]);

        $campaign = $scope->campaign($validated['campaign_id']);
        $tagIds = array_values($validated['tag_ids'] ?? []);
        $excludedTagIds = array_values($validated['excluded_tag_ids'] ?? []);
        $this->checkAudience($tagIds, $excludedTagIds);

        // As in the interface: without the right to send, a message stays a draft.
        $status = ($validated['status'] ?? 'draft') === 'ready' && $scope->can('messages.send') ? MessageStatus::Ready : MessageStatus::Draft;

        /** @var Message $message */
        $message = $campaign->messages()->create([
            'template_id' => $validated['template_id'],
            'subject' => $validated['subject'],
            'preheader' => filled($validated['preheader'] ?? null) ? trim($validated['preheader']) : null,
            'html_content' => $validated['html_content'],
            'segment_id' => $validated['segment_id'] ?? null,
            'status' => $status,
        ]);

        $message->tags()->sync($tagIds);
        $message->excludedTags()->sync($excludedTagIds);
        $message->recordDraftVersion($scope->user(), leavingDraft: true);
        $message->load(['tags', 'excludedTags']);

        return $this->answer([
            'message' => [
                'id' => $message->id,
                'campaign_id' => $message->campaign_id,
                'template_id' => $message->template_id,
                'subject' => $message->subject,
                'preheader' => $message->preheader,
                'status' => $message->status->value,
                'tag_ids' => $message->tags->pluck('id')->values()->all(),
                'excluded_tag_ids' => $message->excludedTags->pluck('id')->values()->all(),
                'segment_id' => $message->segment_id,
                'audience' => $message->audienceLabels(),
            ],
            'next' => 'Nothing was sent. Run message-report on this id for the pre-send checklist; a person sends or schedules the message from the application.',
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'campaign_id' => $schema->string()->format('uuid')->description('Campaign UUID, from list-campaigns.')->required(),
            'template_id' => $schema->string()->format('uuid')->description('Template UUID, from list-templates.')->required(),
            'subject' => $schema->string()->description('Email subject line.')->required(),
            'preheader' => $schema->string()->description('The line mail programs show after the subject.'),
            'html_content' => $schema->string()->description('HTML of the message: it takes the place of {{body}} in the template. Merge tags such as {{name}} are filled for each subscriber (see content-guide).')->required(),
            'status' => $schema->string()->enum(['draft', 'ready'])->description('draft (default) or ready. "ready" is kept only if the owner of the token may send; either way nothing is sent from here.'),
            'tag_ids' => $schema->array()
                ->items($schema->string()->format('uuid'))
                ->description('Tags whose subscribers receive the message. With no tag and no segment it goes to all subscribers.'),
            'excluded_tag_ids' => $schema->array()
                ->items($schema->string()->format('uuid'))
                ->description('Tags whose subscribers do not receive the message.'),
            'segment_id' => $schema->integer()->description('A segment to send to, from the segments tool.'),
        ];
    }
}
