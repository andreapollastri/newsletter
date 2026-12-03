<?php

namespace App\Http\Controllers\Api;

use App\Enums\SubscriberStatus;
use App\Http\Controllers\Controller;
use App\Models\Subscriber;
use App\Models\Suppression;
use App\Services\SubscriberPrivacy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

/**
 * The suppression list holds a keyed hash of each address, so it can be asked about an address but
 * never read back.
 */
class SuppressionController extends Controller
{
    public function __construct(private readonly SubscriberPrivacy $privacy) {}

    #[OA\Get(
        path: '/api/v1/suppression', operationId: 'suppressionCheck', summary: 'Ask whether an address is suppressed', tags: ['Suppression'],
        parameters: [new OA\Parameter(name: 'email', in: 'query', required: true, schema: new OA\Schema(type: 'string', format: 'email'))],
        responses: [new OA\Response(response: 200, description: '`{"suppressed": true|false}` and the size of the list')],
    )]
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('suppression.manage'), 403);

        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);

        return response()->json(['suppressed' => $this->privacy->isSuppressed($data['email']), 'total' => Suppression::query()->count()]);
    }

    #[OA\Post(
        path: '/api/v1/suppression', operationId: 'suppressionStore', summary: 'Suppress an address', description: 'The address can no longer be added or imported; if it is a subscriber, they are unsubscribed.', tags: ['Suppression'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['email'], properties: [
            new OA\Property(property: 'email', type: 'string', format: 'email'),
            new OA\Property(property: 'reason', type: 'string', enum: ['manual', 'complaint']),
            new OA\Property(property: 'note', type: 'string', nullable: true),
        ])),
        responses: [new OA\Response(response: 201, description: 'Suppressed')],
    )]
    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('suppression.manage'), 403);

        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'reason' => ['sometimes', Rule::in([Suppression::MANUAL, Suppression::COMPLAINT])],
            'note' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $this->privacy->suppress($data['email'], $data['reason'] ?? Suppression::MANUAL, $request->user(), $data['note'] ?? null);

        SubscriberPrivacy::from('api', fn () => Subscriber::query()->where('email', strtolower($data['email']))->where('status', '!=', SubscriberStatus::Unsubscribed)->get()
            ->each(fn (Subscriber $subscriber) => $subscriber->update(['status' => SubscriberStatus::Unsubscribed, 'unsubscribed_at' => now()])));

        return response()->json(['suppressed' => true], 201);
    }
}
