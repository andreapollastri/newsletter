<?php

namespace App\Mcp\Tools;

use App\Models\Message;
use App\Services\Reports\MessageReport;
use App\Support\MessageChecklist;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('The report of one message by its UUID: recipients, sent, delivered, people who opened and clicked, rates over what was delivered, bounces, complaints, unsubscribes and their reasons, first 48 hours hour by hour, links ranked, mail programs, devices and receiving domains. For a message not sent yet it returns the pre-send checklist instead (subject, preheader, sender, audience, unsubscribe link, postal address, links, images, merge tags, size). Totals only: no addresses of recipients.')]
#[IsReadOnly]
class MessageReportTool extends Tool
{
    public function handle(Request $request, MessageReport $reports): Response
    {
        $user = $request->user();
        $id = (string) $request->get('message_id');
        $message = Str::isUuid($id) ? Message::query()->find($id) : null;

        if ($user === null || $message === null || ! $user->can('view', $message)) {
            return Response::error('There is no message with this id that this token may read.');
        }

        if (! $message->status->isOut()) {
            $items = MessageChecklist::for($message);

            return Response::json(['status' => $message->status->value, 'subject' => $message->subject, 'blocked' => MessageChecklist::blocks($items), 'checklist' => $items]);
        }

        if (! $user->can('reports.view')) {
            return Response::error('This token belongs to someone who cannot read reports.');
        }

        return Response::json($reports->build($message));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['message_id' => $schema->string()->description('UUID of the message.')->format('uuid')->required()];
    }
}
