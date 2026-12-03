<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Automation;
use App\Services\AutomationRunner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

/**
 * Automations: sequences of emails, waits and tags that people go through on their own.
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
            new OA\Property(property: 'trigger', type: 'string', enum: ['subscribed', 'tag_added']),
            new OA\Property(property: 'trigger_tag_id', type: 'string', format: 'uuid', nullable: true, description: 'Required when trigger is tag_added.'),
            new OA\Property(property: 'steps', type: 'array', description: '{type: send, message_id} · {type: wait, amount, unit: hours|days} · {type: tag, action: add|remove, tag_id}', items: new OA\Items(type: 'object')),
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

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Automation $automation = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('automations', 'name')->ignore($automation?->id)],
            'trigger' => ['required', Rule::in(Automation::TRIGGERS)],
            'trigger_tag_id' => ['nullable', 'required_if:trigger,tag_added', 'uuid', Rule::exists('tags', 'id')],
            'steps' => ['required', 'array'],
        ]);

        return [
            'name' => $data['name'],
            'trigger' => $data['trigger'],
            'trigger_tag_id' => $data['trigger'] === 'tag_added' ? $data['trigger_tag_id'] : null,
            'steps' => AutomationRunner::normalise($data['steps']),
        ];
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
            'steps' => $automation->steps,
            'people' => $automation->people(),
            'activated_at' => $automation->activated_at?->toIso8601String(),
            'created_at' => $automation->created_at?->toIso8601String(),
            'updated_at' => $automation->updated_at?->toIso8601String(),
        ];
    }
}
