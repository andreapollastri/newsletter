<?php

namespace App\Mcp\Tools;

use App\Enums\MessageStatus;
use App\Mcp\McpScope;
use App\Mcp\Tools\Concerns\AnswersForTheTokenOwner;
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
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('update-message')]
#[Title('Rewrite a draft')]
#[Description('Changes a message that is still a draft: its subject, preheader, HTML, tags and segment — only what you pass is changed. The content before the change stays in the versions of the message, where a person can bring it back. A message that is ready, going out or sent is not touched from here, and neither status nor schedule can be changed: sending stays with a person. Read the message first with get-message.')]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class UpdateMessageTool extends Tool
{
    use AnswersForTheTokenOwner;

    public function shouldRegister(McpScope $scope): bool
    {
        return $scope->canWrite('messages.update');
    }

    public function handle(Request $request, McpScope $scope): Response|ResponseFactory
    {
        if (! $scope->canWrite('messages.update')) {
            return $this->refuse('This token cannot change messages.');
        }

        $message = $scope->message($request->get('message_id'));

        if ($message->status !== MessageStatus::Draft || $message->is_automated || ! $scope->user()->can('update', $message)) {
            return $this->refuse($message->is_automated
                ? 'An automation sends this message: change it from the application.'
                : "This message is {$message->status->value}: only drafts are changed from here.");
        }

        $validated = $request->validate([
            'subject' => ['sometimes', 'string', 'max:255'],
            'preheader' => ['sometimes', 'nullable', 'string', 'max:255'],
            'html_content' => ['sometimes', 'string', 'max:500000'],
            'template_id' => ['sometimes', 'uuid', 'exists:templates,id'],
            'tag_ids' => ['sometimes', 'array'],
            'tag_ids.*' => ['uuid', 'exists:tags,id'],
            'excluded_tag_ids' => ['sometimes', 'array'],
            'excluded_tag_ids.*' => ['uuid', 'exists:tags,id'],
            'segment_id' => ['sometimes', 'nullable', 'integer', 'exists:segments,id'],
        ]);

        if ($validated === []) {
            return $this->refuse('Pass at least one thing to change: subject, preheader, html_content, template_id, tag_ids, excluded_tag_ids or segment_id.');
        }

        $tagIds = array_key_exists('tag_ids', $validated) ? array_values($validated['tag_ids']) : $message->tags()->pluck('tags.id')->all();
        $excludedTagIds = array_key_exists('excluded_tag_ids', $validated) ? array_values($validated['excluded_tag_ids']) : $message->excludedTags()->pluck('tags.id')->all();
        $this->checkAudience($tagIds, $excludedTagIds);

        // What was there is kept as a version of its own before it changes — never folded into the
        // one that follows, so that a rewrite by an AI client can always be undone.
        $message->recordVersion($scope->user(), fold: false);

        $attributes = array_intersect_key($validated, array_flip(['subject', 'preheader', 'html_content', 'template_id', 'segment_id']));

        // HTML written here replaces what was written in blocks: the two cannot say different things.
        if (array_key_exists('html_content', $attributes)) {
            $attributes['blocks'] = null;
        }

        $message->update($attributes);
        $message->tags()->sync($tagIds);
        $message->excludedTags()->sync($excludedTagIds);
        $message->refresh()->unsetRelation('tags')->unsetRelation('excludedTags')->recordVersion($scope->user(), fold: false);

        return $this->answer([
            'message' => [
                'id' => $message->id,
                'subject' => $message->subject,
                'preheader' => $message->preheader,
                'status' => $message->status->value,
                'audience' => $message->audienceLabels(),
                'version' => $message->latestVersion()?->number,
            ],
            'changed' => array_keys($validated),
            'next' => 'Nothing was sent. Run message-report on this id for the pre-send checklist.',
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'message_id' => $schema->string()->format('uuid')->description('UUID of the draft, from list-messages.')->required(),
            'subject' => $schema->string()->description('New subject line.'),
            'preheader' => $schema->string()->description('New preheader: the line shown after the subject.'),
            'html_content' => $schema->string()->description('New HTML of the message, whole: it replaces what is there.'),
            'template_id' => $schema->string()->format('uuid')->description('Another template, from list-templates.'),
            'tag_ids' => $schema->array()->items($schema->string()->format('uuid'))->description('The tags to include, all of them: the list replaces the current one.'),
            'excluded_tag_ids' => $schema->array()->items($schema->string()->format('uuid'))->description('The tags to exclude, all of them: the list replaces the current one.'),
            'segment_id' => $schema->integer()->description('A segment to send to.'),
        ];
    }
}
