<?php

namespace App\Http\Controllers\Api;

use App\Enums\MessageStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreMessageRequest;
use App\Http\Requests\Api\UpdateMessageRequest;
use App\Http\Resources\MessageResource;
use App\Models\Campaign;
use App\Models\Message;
use App\Models\Template;
use App\Services\AbTest;
use App\Support\EmailBlocks;
use App\Support\EmailTheme;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use OpenApi\Attributes as OA;

class MessageController extends Controller
{
    #[OA\Get(
        path: '/api/campaigns/{campaign}/messages',
        operationId: 'messagesIndex',
        summary: 'List messages in a campaign',
        tags: ['Messages'],
        parameters: [
            new OA\Parameter(name: 'campaign', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'OK'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Campaign not found'),
        ]
    )]
    public function index(Campaign $campaign): AnonymousResourceCollection
    {
        $this->authorize('view', $campaign);

        $messages = $campaign->messages()
            ->with(['tags', 'excludedTags'])
            ->orderByDesc('created_at')
            ->get();

        return MessageResource::collection($messages);
    }

    #[OA\Post(
        path: '/api/campaigns/{campaign}/messages',
        operationId: 'messagesStore',
        summary: 'Create message',
        tags: ['Messages'],
        parameters: [
            new OA\Parameter(name: 'campaign', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['template_id', 'subject', 'html_content', 'status'],
                properties: [
                    new OA\Property(property: 'template_id', type: 'string', format: 'uuid'),
                    new OA\Property(property: 'subject', type: 'string'),
                    new OA\Property(property: 'html_content', type: 'string'),
                    new OA\Property(property: 'status', type: 'string', enum: ['draft', 'ready']),
                    new OA\Property(property: 'blocks', type: 'array', nullable: true, description: 'v1. The message as blocks (heading, text, image, button, divider, spacer, columns, hero, card, quote, stats, coupon, html): the server draws html_content from them, in the colours of the template.', items: new OA\Items(type: 'object')),
                    new OA\Property(property: 'preheader', type: 'string', nullable: true, description: 'v1'),
                    new OA\Property(property: 'text_content', type: 'string', nullable: true, description: 'v1. Plain-text part; written from the HTML when empty.'),
                    new OA\Property(property: 'segment_id', type: 'integer', nullable: true, description: 'v1'),
                    new OA\Property(property: 'sender_identity_id', type: 'integer', nullable: true, description: 'v1. A verified sender.'),
                    new OA\Property(property: 'ab_test', type: 'object', nullable: true, description: 'v1. {enabled, variants: [{subject}], sample_percent, metric: opens|clicks, hours, automatic}'),
                    new OA\Property(property: 'scheduled_at', type: 'string', format: 'date-time', nullable: true),
                    new OA\Property(
                        property: 'tag_ids',
                        type: 'array',
                        items: new OA\Items(type: 'string', format: 'uuid'),
                        nullable: true
                    ),
                    new OA\Property(
                        property: 'excluded_tag_ids',
                        type: 'array',
                        items: new OA\Items(type: 'string', format: 'uuid'),
                        nullable: true
                    ),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Created'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]
    public function store(StoreMessageRequest $request, Campaign $campaign): JsonResponse
    {
        $this->authorize('view', $campaign);

        $data = $this->content($request->validated());
        $tagIds = $data['tag_ids'] ?? [];
        $excludedTagIds = $data['excluded_tag_ids'] ?? [];
        unset($data['tag_ids'], $data['excluded_tag_ids']);

        $message = $campaign->messages()->create($data);
        $message->tags()->sync($tagIds);
        $message->excludedTags()->sync($excludedTagIds);
        $message->recordDraftVersion($request->user(), leavingDraft: true);
        $message->load(['tags', 'excludedTags']);

        return (new MessageResource($message))
            ->response()
            ->setStatusCode(201);
    }

    #[OA\Get(
        path: '/api/campaigns/{campaign}/messages/{message}',
        operationId: 'messagesShow',
        summary: 'Get message',
        tags: ['Messages'],
        parameters: [
            new OA\Parameter(name: 'campaign', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'message', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'OK'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Not found'),
        ]
    )]
    public function show(Campaign $campaign, Message $message): MessageResource
    {
        $this->authorize('view', $campaign);
        $this->authorize('view', $message);

        $message->load(['tags', 'excludedTags']);

        return new MessageResource($message);
    }

    #[OA\Put(
        path: '/api/campaigns/{campaign}/messages/{message}',
        operationId: 'messagesUpdate',
        summary: 'Update message',
        tags: ['Messages'],
        parameters: [
            new OA\Parameter(name: 'campaign', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'message', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'template_id', type: 'string', format: 'uuid'),
                    new OA\Property(property: 'subject', type: 'string'),
                    new OA\Property(property: 'html_content', type: 'string'),
                    new OA\Property(property: 'status', type: 'string', enum: ['draft', 'ready']),
                    new OA\Property(property: 'blocks', type: 'array', nullable: true, description: 'v1. The message as blocks (heading, text, image, button, divider, spacer, columns, hero, card, quote, stats, coupon, html): the server draws html_content from them, in the colours of the template.', items: new OA\Items(type: 'object')),
                    new OA\Property(property: 'preheader', type: 'string', nullable: true, description: 'v1'),
                    new OA\Property(property: 'text_content', type: 'string', nullable: true, description: 'v1. Plain-text part; written from the HTML when empty.'),
                    new OA\Property(property: 'segment_id', type: 'integer', nullable: true, description: 'v1'),
                    new OA\Property(property: 'sender_identity_id', type: 'integer', nullable: true, description: 'v1. A verified sender.'),
                    new OA\Property(property: 'ab_test', type: 'object', nullable: true, description: 'v1. {enabled, variants: [{subject}], sample_percent, metric: opens|clicks, hours, automatic}'),
                    new OA\Property(property: 'scheduled_at', type: 'string', format: 'date-time', nullable: true),
                    new OA\Property(
                        property: 'tag_ids',
                        type: 'array',
                        items: new OA\Items(type: 'string', format: 'uuid'),
                        nullable: true
                    ),
                    new OA\Property(
                        property: 'excluded_tag_ids',
                        type: 'array',
                        items: new OA\Items(type: 'string', format: 'uuid'),
                        nullable: true
                    ),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'OK'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Not found'),
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]
    public function update(UpdateMessageRequest $request, Campaign $campaign, Message $message): MessageResource
    {
        $this->authorize('view', $campaign);
        $this->authorize('update', $message);

        $data = $this->content($request->validated(), $message);
        $wasDraft = $message->status === MessageStatus::Draft;
        $tagIds = null;
        $excludedTagIds = null;
        if (array_key_exists('tag_ids', $data)) {
            $tagIds = $data['tag_ids'];
            unset($data['tag_ids']);
        }
        if (array_key_exists('excluded_tag_ids', $data)) {
            $excludedTagIds = $data['excluded_tag_ids'];
            unset($data['excluded_tag_ids']);
        }

        if ($data !== []) {
            $message->update($data);
        }

        if ($tagIds !== null) {
            $message->tags()->sync($tagIds);
        }

        if ($excludedTagIds !== null) {
            $message->excludedTags()->sync($excludedTagIds);
        }

        $message->recordDraftVersion($request->user(), leavingDraft: $wasDraft);

        return new MessageResource($message->fresh(['tags', 'excludedTags']));
    }

    #[OA\Delete(
        path: '/api/campaigns/{campaign}/messages/{message}',
        operationId: 'messagesDestroy',
        summary: 'Delete message',
        tags: ['Messages'],
        parameters: [
            new OA\Parameter(name: 'campaign', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'message', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 204, description: 'No content'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Not found'),
        ]
    )]
    public function destroy(Campaign $campaign, Message $message): JsonResponse
    {
        $this->authorize('view', $campaign);
        $this->authorize('delete', $message);

        $message->delete();

        return response()->json(null, 204);
    }

    /**
     * Blocks become the HTML that is stored and sent; HTML given on its own replaces blocks that
     * were there; an A/B test is checked and put in the shape that is stored.
     *
     * Blocks take the colours and fonts of the template: the one given, or the message's own.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function content(array $data, ?Message $message = null): array
    {
        if (isset($data['blocks'])) {
            $templateId = $data['template_id'] ?? $message?->template_id;
            $data['blocks'] = EmailBlocks::normalise($data['blocks']);
            $data['html_content'] = EmailBlocks::render($data['blocks'], EmailTheme::forTemplate($templateId === null ? null : Template::query()->find($templateId)));
        } elseif (array_key_exists('html_content', $data) || array_key_exists('blocks', $data)) {
            $data['blocks'] = null;
        }

        if (array_key_exists('html_content', $data) && $data['html_content'] === null) {
            unset($data['html_content']);
        }

        if (array_key_exists('ab_test', $data)) {
            $data['ab_test'] = AbTest::normalise($data['ab_test']);
        }

        return $data;
    }
}
