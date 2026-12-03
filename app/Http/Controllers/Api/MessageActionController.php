<?php

namespace App\Http\Controllers\Api;

use App\Audit\Audit;
use App\Enums\MessageStatus;
use App\Http\Controllers\Controller;
use App\Jobs\SendNewsletterEmail;
use App\Models\Campaign;
use App\Models\ContentVersion;
use App\Models\Message;
use App\Models\MessageSend;
use App\Services\MessageCompletionService;
use App\Services\Reports\MessageReport;
use App\Support\MessageChecklist;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * What can be asked of one message beyond reading and writing it: its report, the checklist before
 * sending, its version history, and pausing, resuming or stopping it while it goes out.
 */
class MessageActionController extends Controller
{
    #[OA\Get(path: '/api/v1/campaigns/{campaign}/messages/{message}/report', operationId: 'messagesReport', summary: 'Report of a message', description: 'The same numbers the interface and the downloads show: summary, funnel, first 48 hours, links, mail programs, devices, domains, unsubscribe reasons.', tags: ['Messages'], parameters: [new OA\Parameter(name: 'campaign', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')), new OA\Parameter(name: 'message', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], responses: [new OA\Response(response: 200, description: 'The report')])]
    public function report(Request $request, Campaign $campaign, Message $message, MessageReport $reports): JsonResponse
    {
        $this->authorize('view', $message);
        abort_unless($request->user()->can('reports.view'), 403);

        return response()->json($reports->build($message));
    }

    #[OA\Get(path: '/api/v1/campaigns/{campaign}/messages/{message}/checklist', operationId: 'messagesChecklist', summary: 'What is worth a look before sending', description: 'Each item has a level: `ok`, `warning` (advice) or `problem` (stops the sending).', tags: ['Messages'], parameters: [new OA\Parameter(name: 'campaign', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')), new OA\Parameter(name: 'message', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], responses: [new OA\Response(response: 200, description: 'The checklist')])]
    public function checklist(Campaign $campaign, Message $message): JsonResponse
    {
        $this->authorize('view', $message);

        $items = MessageChecklist::for($message);

        return response()->json(['blocked' => MessageChecklist::blocks($items), 'items' => $items]);
    }

    #[OA\Get(path: '/api/v1/campaigns/{campaign}/messages/{message}/versions', operationId: 'messagesVersions', summary: 'Version history of a message', tags: ['Messages'], parameters: [new OA\Parameter(name: 'campaign', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')), new OA\Parameter(name: 'message', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], responses: [new OA\Response(response: 200, description: 'Versions, newest first')])]
    public function versions(Request $request, Campaign $campaign, Message $message): JsonResponse
    {
        $this->authorize('view', $message);
        abort_unless($request->user()->can('messages.update'), 403);

        return response()->json(['data' => $message->versions()->with('user:id,name')->get()->map(fn (ContentVersion $version): array => [
            'number' => $version->number,
            'name' => $version->name,
            'author' => $version->user?->name,
            'is_sent' => $version->is_sent,
            'restored_from' => $version->restored_from,
            'created_at' => $version->created_at?->toIso8601String(),
            'content' => $version->snapshot,
        ])]);
    }

    #[OA\Post(path: '/api/v1/campaigns/{campaign}/messages/{message}/versions/{number}/restore', operationId: 'messagesVersionsRestore', summary: 'Bring a version back', description: 'Only for a message that can still be edited. The restore is itself a new version: nothing is overwritten.', tags: ['Messages'], parameters: [new OA\Parameter(name: 'campaign', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')), new OA\Parameter(name: 'message', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')), new OA\Parameter(name: 'number', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Restored'), new OA\Response(response: 403, description: 'The message has left: it cannot be changed')])]
    public function restore(Request $request, Campaign $campaign, Message $message, int $number): JsonResponse
    {
        $this->authorize('update', $message);

        $version = $message->versions()->where('number', $number)->firstOrFail();
        $restored = $message->restoreVersion($version, $request->user());

        Audit::action('messages.version-restored', $message, ['version' => $number, 'through' => 'api']);

        return response()->json(['restored' => $number, 'version' => $restored?->number]);
    }

    #[OA\Post(path: '/api/v1/campaigns/{campaign}/messages/{message}/pause', operationId: 'messagesPause', summary: 'Pause a message that is going out', tags: ['Messages'], parameters: [new OA\Parameter(name: 'campaign', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')), new OA\Parameter(name: 'message', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], responses: [new OA\Response(response: 200, description: 'Paused'), new OA\Response(response: 409, description: 'The message is not being sent')])]
    public function pause(Campaign $campaign, Message $message): JsonResponse
    {
        $this->authorize('control', $message);

        $paused = Message::query()->whereKey($message->id)->where('status', MessageStatus::Sending)->update(['status' => MessageStatus::Paused, 'paused_at' => now()]);
        abort_if($paused === 0, 409, __('Only a message that is being sent can be paused.'));

        Audit::action('messages.paused', $message, ['through' => 'api']);

        return response()->json(['status' => MessageStatus::Paused->value, 'pending' => $this->pending($message)->count()]);
    }

    #[OA\Post(path: '/api/v1/campaigns/{campaign}/messages/{message}/resume', operationId: 'messagesResume', summary: 'Resume a paused message', tags: ['Messages'], parameters: [new OA\Parameter(name: 'campaign', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')), new OA\Parameter(name: 'message', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], responses: [new OA\Response(response: 200, description: 'Resumed'), new OA\Response(response: 409, description: 'The message is not paused')])]
    public function resume(Campaign $campaign, Message $message, MessageCompletionService $completion): JsonResponse
    {
        $this->authorize('control', $message);

        $resumed = Message::query()->whereKey($message->id)->where('status', MessageStatus::Paused)->update(['status' => MessageStatus::Sending, 'paused_at' => null]);
        abort_if($resumed === 0, 409, __('This message is not paused.'));

        $pending = $this->pending($message)->pluck('id');
        $pending->each(fn (string $id) => SendNewsletterEmail::dispatch($id));
        $completion->completeIfFinished($message->refresh());

        Audit::action('messages.resumed', $message, ['through' => 'api', 'pending' => $pending->count()]);

        return response()->json(['status' => $message->refresh()->status->value, 'pending' => $pending->count()]);
    }

    /**
     * @return HasMany<MessageSend, Message>
     */
    private function pending(Message $message): HasMany
    {
        return $message->sends()->whereNull('sent_at')->whereNull('failed_at');
    }
}
