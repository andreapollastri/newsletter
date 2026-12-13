<?php

namespace App\Mcp\Tools;

use App\Mcp\McpScope;
use App\Mcp\Tools\Concerns\AnswersForTheTokenOwner;
use App\Services\Reports\MessageReport;
use App\Support\MessageChecklist;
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

#[Name('message-report')]
#[Title('Report of one message')]
#[Description('The report of one message by its UUID: recipients, sent, delivered, people who opened and clicked, rates over what was delivered, bounces, complaints, unsubscribes and their reasons, first 48 hours hour by hour, links ranked, mail programs, devices and receiving domains. For a message not sent yet it returns the pre-send checklist instead (subject, preheader, sender, audience, unsubscribe link, postal address, links, images, merge tags, size). Totals only: no addresses of recipients.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class MessageReportTool extends Tool
{
    use AnswersForTheTokenOwner;

    public function handle(Request $request, MessageReport $reports, McpScope $scope): Response|ResponseFactory
    {
        $message = $scope->message($request->get('message_id'));

        if (! $message->status->isOut()) {
            $items = MessageChecklist::for($message);

            return $this->answer(['status' => $message->status->value, 'subject' => $message->subject, 'blocked' => MessageChecklist::blocks($items), 'checklist' => $items]);
        }

        if (! $scope->can('reports.view')) {
            return $this->refuse('This token belongs to someone who cannot read reports.');
        }

        return $this->answer($reports->build($message));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['message_id' => $schema->string()->description('UUID of the message, from list-messages.')->format('uuid')->required()];
    }
}
