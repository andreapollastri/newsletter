<?php

namespace App\Http\Controllers\Web;

use App\Enums\SubscriberStatus;
use App\Http\Controllers\Controller;
use App\Models\Message;
use App\Models\Segment;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Support\SegmentRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Audience → Segments: groups of subscribers described by rules.
 */
class SegmentController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless($request->user()->can('segments.view'), 403);

        return Inertia::render('segments/index', [
            'segments' => Segment::query()->withCount('messages')->orderBy('name')->get()->map(fn (Segment $segment): array => [
                'id' => $segment->id,
                'name' => $segment->name,
                'description' => $segment->description,
                'conditions' => self::countConditions($segment->rules),
                'subscribers' => $segment->subscribers()->count(),
                'confirmed' => $segment->subscribers()->where('status', SubscriberStatus::Confirmed)->count(),
                'messages_count' => $segment->messages_count,
                'updated_at' => $segment->updated_at?->toIso8601String(),
            ]),
            'canManage' => $request->user()->can('segments.manage'),
            'canWrite' => $request->user()->can('create', Message::class),
            'canSeeSubscribers' => $request->user()->can('viewAny', Subscriber::class),
        ]);
    }

    public function create(Request $request): Response
    {
        $this->authorizeManagement($request);

        return Inertia::render('segments/edit', $this->options() + [
            'segment' => ['id' => null, 'name' => '', 'description' => '', 'rules' => ['match' => 'all', 'rules' => []]],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeManagement($request);

        $segment = Segment::query()->create($this->validated($request));

        return redirect()->route('segments.edit', $segment)->with('success', __('Segment created.'));
    }

    public function edit(Request $request, Segment $segment): Response
    {
        $this->authorizeManagement($request);

        return Inertia::render('segments/edit', $this->options() + [
            'segment' => ['id' => $segment->id, 'name' => $segment->name, 'description' => (string) $segment->description, 'rules' => $segment->rules],
        ]);
    }

    public function update(Request $request, Segment $segment): RedirectResponse
    {
        $this->authorizeManagement($request);

        $segment->update($this->validated($request, $segment));

        return back()->with('success', __('Segment saved.'));
    }

    public function destroy(Request $request, Segment $segment): RedirectResponse
    {
        $this->authorizeManagement($request);

        if ($segment->messages()->whereIn('status', ['ready', 'sending', 'paused'])->exists()) {
            return back()->with('error', __('A message that is ready or being sent uses this segment.'));
        }

        $segment->delete();

        return redirect()->route('segments.index')->with('success', __('Segment deleted.'));
    }

    /**
     * How many people the rules match right now, and a few of them — before the segment is saved.
     */
    public function preview(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('segments.view'), 403);

        $query = SegmentRules::apply(Subscriber::query(), SegmentRules::normalise($request->input('rules')));

        return response()->json([
            'subscribers' => (clone $query)->count(),
            'confirmed' => (clone $query)->where('status', SubscriberStatus::Confirmed)->count(),
            'sample' => $query->orderBy('email')->limit(8)->get(['id', 'email', 'name', 'status'])->map(fn (Subscriber $subscriber): array => [
                'id' => $subscriber->id,
                'email' => $subscriber->email,
                'name' => $subscriber->name,
                'status' => $subscriber->status->value,
            ]),
        ]);
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private static function countConditions(array $node): int
    {
        return array_sum(array_map(
            fn (array $child): int => array_key_exists('rules', $child) ? self::countConditions($child) : 1,
            $node['rules'] ?? [],
        ));
    }

    private function authorizeManagement(Request $request): void
    {
        abort_unless($request->user()->can('segments.manage'), 403);
    }

    /**
     * @return array<string, mixed>
     */
    private function options(): array
    {
        return [
            'catalogue' => SegmentRules::catalogue(),
            'operators' => SegmentRules::OPERATORS,
            'tags' => Tag::query()->orderBy('name')->get(['id', 'name']),
            'messages' => Message::query()->whereNotNull('sent_at')->latest('sent_at')->limit(200)->get(['id', 'subject']),
        ];
    }

    /**
     * @return array{name: string, description: ?string, rules: array<string, mixed>}
     */
    private function validated(Request $request, ?Segment $segment = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('segments', 'name')->ignore($segment)],
            'description' => ['nullable', 'string', 'max:255'],
            'rules' => ['required', 'array'],
        ]);

        return ['name' => $data['name'], 'description' => $data['description'] ?? null, 'rules' => SegmentRules::normalise($data['rules'])];
    }
}
