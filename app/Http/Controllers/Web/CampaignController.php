<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\Message;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class CampaignController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Campaign::class);

        $search = trim((string) $request->query('search'));

        return Inertia::render('campaigns/index', [
            'filters' => ['search' => $search],
            'campaigns' => Campaign::query()
                ->with('user:id,name')
                ->withCount('messages')
                ->when($search !== '', fn ($query) => $query->where(fn ($inner) => $inner
                    ->whereLike('name', "%{$search}%")
                    ->orWhereLike('description', "%{$search}%")))
                ->latest()
                ->paginate(20)
                ->withQueryString()
                ->through(fn (Campaign $campaign): array => [
                    'id' => $campaign->id,
                    'name' => $campaign->name,
                    'slug' => $campaign->slug,
                    'description' => $campaign->description,
                    'owner' => $campaign->user?->name,
                    'messages_count' => $campaign->messages_count,
                    'created_at' => $campaign->created_at?->toIso8601String(),
                ]),
        ]);
    }

    public function show(Request $request, Campaign $campaign): Response
    {
        $this->authorize('view', $campaign);

        $user = $request->user();

        return Inertia::render('campaigns/show', [
            'campaign' => [
                'id' => $campaign->id,
                'name' => $campaign->name,
                'slug' => $campaign->slug,
                'description' => $campaign->description,
                'owner' => $campaign->user?->name,
                'created_at' => $campaign->created_at?->toIso8601String(),
            ],
            'messages' => $campaign->messages()
                ->with(['tags:id,name', 'excludedTags:id,name'])
                ->latest()
                ->get()
                ->filter(fn (Message $message): bool => $user->can('view', $message))
                ->map(fn (Message $message): array => MessageController::row($message, $user))
                ->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Campaign::class);

        $campaign = Campaign::create($this->validated($request) + ['user_id' => $request->user()->id]);

        return redirect()->route('campaigns.show', $campaign)->with('success', __('Campaign created.'));
    }

    public function update(Request $request, Campaign $campaign): RedirectResponse
    {
        $this->authorize('update', $campaign);

        $campaign->update($this->validated($request, $campaign));

        return back()->with('success', __('Campaign saved.'));
    }

    public function destroy(Campaign $campaign): RedirectResponse
    {
        $this->authorize('delete', $campaign);

        if ($campaign->messages()->where('is_automated', true)->exists()) {
            return back()->with('error', __('An automation sends a message of this campaign: take it out of the automation first.'));
        }

        $campaign->delete();

        return redirect()->route('campaigns.index')->with('success', __('Campaign deleted.'));
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Campaign $campaign = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255', 'alpha_dash', Rule::unique('campaigns', 'slug')->ignore($campaign)],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);
    }
}
