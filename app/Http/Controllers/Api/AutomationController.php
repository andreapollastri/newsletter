<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Automation;
use App\Models\WebhookDelivery;
use App\Services\AutomationRunner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

/**
 * Automations: sequences of emails, waits, tags and calls to other systems that people go through on
 * their own, starting when they subscribe, receive a tag, or an event arrives for them.
 */
class AutomationController extends Controller
{
    #[OA\Get(path: '/api/v1/automations', operationId: 'automationsIndex', summary: 'List automations', tags: ['Automations'], responses: [new OA\Response(response: 200, description: 'OK'), new OA\Response(response: 403, description: 'Forbidden')])]
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('automations.view'), 403);

        return response()->json(['data' => Automation::query()->orderBy('name')->get()->map($this->describe(...))]);
    }

    #[OA\Post(
        path: '/api/v1/automations', operationId: 'automationsStore', summary: 'Create an automation (as a draft)', tags: ['Automations'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['name', 'trigger', 'steps'], properties: [
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'trigger', type: 'string', enum: ['subscribed', 'tag_added', 'event', 'inactive']),
            new OA\Property(property: 'trigger_tag_id', type: 'string', format: 'uuid', nullable: true, description: 'Required when trigger is tag_added.'),
            new OA\Property(property: 'trigger_event', type: 'string', nullable: true, example: 'purchase', description: 'Required when trigger is event: the name of the event that lets people in (see POST /api/v1/events).'),
            new OA\Property(property: 'trigger_inactive_days', type: 'integer', nullable: true, example: 90, description: 'Required when trigger is inactive: days (7–730) without an open or a click. People inactive when the automation is switched on enter it too.'),
            new OA\Property(property: 'trigger_inactive_emails', type: 'integer', nullable: true, example: 3, description: 'With trigger inactive: emails (1–100) the person must have received in those days; 3 when left out.'),
            new OA\Property(property: 'webhook_email_path', type: 'string', nullable: true, example: 'customer.email', description: 'Where the email is in what is posted to the incoming webhook of the automation; "email" when left out.'),
            new OA\Property(property: 'steps', type: 'array', description: '{type: send, message_id} · {type: wait, amount, unit: hours|days} · {type: wait_for, event: open|click, message_id (an earlier email; the last one when left out), amount, unit: hours|days, then: continue|stop, otherwise: continue|stop} · {type: tag, action: add|remove, tag_id} · {type: webhook, url} · {type: unsubscribe}. At least one send, webhook or unsubscribe step; with trigger inactive a tag step is enough.', items: new OA\Items(type: 'object')),
        ])),
        responses: [new OA\Response(response: 201, description: 'Created'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('automations.manage'), 403);

        $automation = Automation::query()->create($this->validated($request) + ['status' => Automation::DRAFT, 'created_by' => $request->user()->id]);
        Automation::markMessages();

        return response()->json(['data' => $this->describe($automation)], 201);
    }

    #[OA\Get(path: '/api/v1/automations/{automation}', operationId: 'automationsShow', summary: 'An automation, with how many people are in it', tags: ['Automations'], parameters: [new OA\Parameter(name: 'automation', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'OK'), new OA\Response(response: 404, description: 'Not found')])]
    public function show(Request $request, Automation $automation): JsonResponse
    {
        abort_unless($request->user()->can('automations.view'), 403);

        return response()->json(['data' => $this->describe($automation)]);
    }

    #[OA\Put(
        path: '/api/v1/automations/{automation}', operationId: 'automationsUpdate', summary: 'Change an automation that is not on', tags: ['Automations'],
        parameters: [new OA\Parameter(name: 'automation', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(type: 'object')),
        responses: [new OA\Response(response: 200, description: 'OK'), new OA\Response(response: 409, description: 'The automation is on: pause it first'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function update(Request $request, Automation $automation): JsonResponse
    {
        abort_unless($request->user()->can('automations.manage'), 403);
        abort_if($automation->status === Automation::ACTIVE, 409, __('Pause the automation before changing it: people are going through it.'));

        $automation->update($this->validated($request, $automation));
        Automation::markMessages();

        return response()->json(['data' => $this->describe($automation)]);
    }

    #[OA\Delete(path: '/api/v1/automations/{automation}', operationId: 'automationsDestroy', summary: 'Delete an automation that is not on', tags: ['Automations'], parameters: [new OA\Parameter(name: 'automation', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 204, description: 'Deleted'), new OA\Response(response: 409, description: 'The automation is on: pause it first')])]
    public function destroy(Request $request, Automation $automation): JsonResponse
    {
        abort_unless($request->user()->can('automations.manage'), 403);
        abort_if($automation->status === Automation::ACTIVE, 409, __('Pause the automation before deleting it.'));

        $automation->delete();
        Automation::markMessages();

        return response()->json(null, 204);
    }

    #[OA\Post(path: '/api/v1/automations/{automation}/activate', operationId: 'automationsActivate', summary: 'Switch an automation on', tags: ['Automations'], parameters: [new OA\Parameter(name: 'automation', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'On'), new OA\Response(response: 409, description: 'One of its emails cannot go out yet')])]
    public function activate(Request $request, Automation $automation): JsonResponse
    {
        abort_unless($request->user()->can('automations.activate'), 403);
        abort_if(($problem = $automation->problemBeforeActivation()) !== null, 409, (string) $problem);

        $automation->update(['status' => Automation::ACTIVE, 'activated_at' => now()]);

        return response()->json(['data' => $this->describe($automation)]);
    }

    #[OA\Post(path: '/api/v1/automations/{automation}/pause', operationId: 'automationsPause', summary: 'Pause an automation: nobody enters, nobody moves on', tags: ['Automations'], parameters: [new OA\Parameter(name: 'automation', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Paused')])]
    public function pause(Request $request, Automation $automation): JsonResponse
    {
        abort_unless($request->user()->can('automations.activate'), 403);

        $automation->update(['status' => Automation::PAUSED]);

        return response()->json(['data' => $this->describe($automation)]);
    }

    #[OA\Get(
        path: '/api/v1/automations/{automation}/deliveries', operationId: 'automationsDeliveries', summary: 'The calls its webhook steps made, newest first', tags: ['Automations'],
        parameters: [new OA\Parameter(name: 'automation', in: 'path', required: true, schema: new OA\Schema(type: 'integer')), new OA\Parameter(name: 'status', in: 'query', schema: new OA\Schema(type: 'string', enum: ['pending', 'delivered', 'failed']))],
        responses: [new OA\Response(response: 200, description: 'The last 100 calls: step, address, status, what the other side answered, attempts')],
    )]
    public function deliveries(Request $request, Automation $automation): JsonResponse
    {
        abort_unless($request->user()->can('automations.view'), 403);

        $data = $request->validate(['status' => ['sometimes', Rule::in([WebhookDelivery::PENDING, WebhookDelivery::DELIVERED, WebhookDelivery::FAILED])]]);

        return response()->json(['data' => $automation->deliveries()
            ->when(isset($data['status']), fn ($query) => $query->where('status', $data['status']))
            ->latest('id')->limit(100)->get()
            ->map(fn (WebhookDelivery $delivery): array => [
                'id' => $delivery->id,
                'step' => $delivery->step + 1,
                'url' => $delivery->url,
                'subscriber_id' => $delivery->subscriber_id,
                'status' => $delivery->status,
                'response_code' => $delivery->response_code,
                'error' => $delivery->error,
                'attempts' => $delivery->attempts,
                'created_at' => $delivery->created_at?->toIso8601String(),
                'updated_at' => $delivery->updated_at?->toIso8601String(),
            ])]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Automation $automation = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('automations', 'name')->ignore($automation?->id)],
            'trigger' => ['required', Rule::in(Automation::TRIGGERS)],
            'trigger_tag_id' => ['nullable', 'required_if:trigger,tag_added', 'uuid', Rule::exists('tags', 'id')],
            'trigger_event' => ['nullable', 'required_if:trigger,event', 'string', 'max:60'],
            'trigger_inactive_days' => ['nullable', 'required_if:trigger,inactive', 'integer'],
            'trigger_inactive_emails' => ['nullable', 'integer'],
            'webhook_email_path' => ['nullable', 'string', 'max:120'],
            'steps' => ['required', 'array'],
        ]);

        return ['name' => $data['name'], 'steps' => AutomationRunner::normalise($data['steps'], $data['trigger'])] + AutomationRunner::normaliseTrigger($data);
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(Automation $automation): array
    {
        return [
            'id' => $automation->id,
            'name' => $automation->name,
            'status' => $automation->status,
            'trigger' => $automation->trigger,
            'trigger_tag_id' => $automation->trigger_tag_id,
            'trigger_event' => $automation->trigger_event,
            'trigger_inactive_days' => $automation->trigger_inactive_days,
            'trigger_inactive_emails' => $automation->trigger_inactive_emails,
            'webhook_email_path' => $automation->trigger === 'event' ? $automation->emailPath() : null,
            // Secrets, for who can change automations: the address events can be posted to without a token, and what signs outgoing calls.
            'webhook_url' => $automation->trigger === 'event' && request()->user()->can('automations.manage') ? $automation->webhookUrl() : null,
            'signing_secret' => request()->user()->can('automations.manage') ? $automation->signing_secret : null,
            'steps' => $automation->steps,
            'people' => $automation->people(),
            'activated_at' => $automation->activated_at?->toIso8601String(),
            'created_at' => $automation->created_at?->toIso8601String(),
            'updated_at' => $automation->updated_at?->toIso8601String(),
        ];
    }
}
