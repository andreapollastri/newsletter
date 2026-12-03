<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Automation;
use App\Models\Subscriber;
use App\Models\SubscriberEvent;
use App\Services\SubscriberEvents;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

/**
 * Events: what other systems tell the newsletter happened to a subscriber. An automation that
 * starts with an event of that name picks the person up within a minute.
 */
class EventController extends Controller
{
    #[OA\Get(
        path: '/api/v1/events', operationId: 'eventsIndex', summary: 'List the events received, newest first', tags: ['Events'],
        parameters: [
            new OA\Parameter(name: 'event', in: 'query', description: 'Only events with this name', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'email', in: 'query', description: 'Only events of the subscriber with this address', schema: new OA\Schema(type: 'string', format: 'email')),
            new OA\Parameter(name: 'subscriber_id', in: 'query', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 25)),
        ],
        responses: [new OA\Response(response: 200, description: 'A page of events')],
    )]
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('subscribers.view'), 403);

        $data = $request->validate([
            'event' => ['sometimes', 'string', 'max:60'],
            'email' => ['sometimes', 'email', 'max:255'],
            'subscriber_id' => ['sometimes', 'uuid'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $events = SubscriberEvent::query()
            ->with('subscriber:id,email')
            ->when(isset($data['event']), fn (Builder $query) => $query->where('name', strtolower($data['event'])))
            ->when(isset($data['subscriber_id']), fn (Builder $query) => $query->where('subscriber_id', $data['subscriber_id']))
            ->when(isset($data['email']), fn (Builder $query) => $query->whereIn('subscriber_id', Subscriber::query()->where('email', strtolower($data['email']))->select('id')))
            ->latest('id')
            ->paginate($data['per_page'] ?? 25);

        return response()->json([
            'data' => $events->getCollection()->map($this->describe(...))->all(),
            'meta' => ['current_page' => $events->currentPage(), 'last_page' => $events->lastPage(), 'per_page' => $events->perPage(), 'total' => $events->total()],
        ]);
    }

    #[OA\Post(
        path: '/api/v1/events', operationId: 'eventsStore', summary: 'Record an event for a subscriber',
        description: 'Say that something happened to a subscriber — `purchase`, `trial.started`, `booking_cancelled`. Automations that start with an event of that name let the person in at their next pass (within a minute), once, if they are a confirmed subscriber. The subscriber is given by `email` or `subscriber_id` and must already exist: events do not add people to the list.',
        tags: ['Events'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['event'], properties: [
            new OA\Property(property: 'event', type: 'string', maxLength: 60, example: 'purchase', description: 'Lower case; letters, digits and . _ - :'),
            new OA\Property(property: 'email', type: 'string', format: 'email'),
            new OA\Property(property: 'subscriber_id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'data', type: 'object', description: 'Anything worth keeping with the event, up to 16 KB; handed on to the webhooks the automation calls', example: ['order' => 'A-1042', 'total' => 59.9]),
        ])),
        responses: [
            new OA\Response(response: 201, description: 'Recorded; `automations` lists the active automations that start with this event'),
            new OA\Response(response: 422, description: 'The name is not valid, the data is too large, or there is no such subscriber'),
        ],
    )]
    public function store(Request $request, SubscriberEvents $events): JsonResponse
    {
        abort_unless($request->user()->can('subscribers.update'), 403);

        $data = $request->validate([
            'event' => ['required', 'string', 'max:60'],
            'email' => ['required_without:subscriber_id', 'nullable', 'email', 'max:255'],
            'subscriber_id' => ['required_without:email', 'nullable', 'uuid'],
            'data' => ['sometimes', 'nullable', 'array'],
        ]);

        if (($name = SubscriberEvents::name($data['event'])) === null) {
            throw ValidationException::withMessages(['event' => __('The name of an event starts with a letter or a digit and holds only letters, digits and . _ - : (60 at most).')]);
        }

        if (! SubscriberEvents::fits($payload = $data['data'] ?? [])) {
            throw ValidationException::withMessages(['data' => __('The data of an event is an object of at most :size KB.', ['size' => intdiv(SubscriberEvents::MAX_PAYLOAD_BYTES, 1024)])]);
        }

        $subscriber = isset($data['subscriber_id'])
            ? Subscriber::query()->find($data['subscriber_id'])
            : Subscriber::query()->where('email', strtolower($data['email']))->first();

        if ($subscriber === null) {
            throw ValidationException::withMessages([isset($data['subscriber_id']) ? 'subscriber_id' : 'email' => __('There is no subscriber with this address. Events are about people already on the list: add them first.')]);
        }

        $event = $events->record($subscriber, $name, $payload, SubscriberEvent::API);

        return response()->json([
            'data' => $this->describe($event) + [
                'automations' => Automation::query()->where('status', Automation::ACTIVE)->where('trigger', 'event')->where('trigger_event', $name)->orderBy('name')->get(['id', 'name'])
                    ->map(fn (Automation $automation): array => ['id' => $automation->id, 'name' => $automation->name])->all(),
            ],
        ], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(SubscriberEvent $event): array
    {
        return [
            'id' => $event->id,
            'event' => $event->name,
            'subscriber_id' => $event->subscriber_id,
            'email' => $event->subscriber?->email,
            'data' => (object) ($event->payload ?? []),
            'source' => $event->source,
            'received_at' => $event->created_at->toIso8601String(),
        ];
    }
}
