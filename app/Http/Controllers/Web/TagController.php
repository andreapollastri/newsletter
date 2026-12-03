<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Tag;
use App\Support\UserLocale;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class TagController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Tag::class);

        $search = trim((string) $request->query('search'));

        return Inertia::render('tags/index', [
            'filters' => ['search' => $search],
            'tags' => Tag::query()
                ->when($search !== '', fn ($query) => $query->whereLike('name', "%{$search}%"))
                ->withCount('subscribers')
                ->orderBy('name')
                ->paginate(25)
                ->withQueryString()
                ->through(fn (Tag $tag): array => [
                    'id' => $tag->id,
                    'name' => $tag->name,
                    'is_testing' => $tag->is_testing,
                    'is_public' => $tag->is_public,
                    'public_names' => (object) ($tag->public_names ?? []),
                    'subscribers_count' => $tag->subscribers_count,
                    'created_at' => $tag->created_at?->toIso8601String(),
                ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Tag::class);

        Tag::create($this->validated($request));

        return back()->with('success', __('Tag created.'));
    }

    public function update(Request $request, Tag $tag): RedirectResponse
    {
        $this->authorize('update', $tag);

        $tag->update($this->validated($request, $tag));

        return back()->with('success', __('Tag saved.'));
    }

    public function destroy(Tag $tag): RedirectResponse
    {
        $this->authorize('delete', $tag);

        $tag->delete();

        return back()->with('success', __('Tag deleted.'));
    }

    /**
     * @return array{name: string, is_testing: bool, is_public: bool, public_names: ?array<string, string>}
     */
    private function validated(Request $request, ?Tag $tag = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('tags', 'name')->ignore($tag)],
            'is_testing' => ['boolean'],
            'is_public' => ['boolean'],
            'public_names' => ['nullable', 'array:'.implode(',', UserLocale::ALLOWED)],
            'public_names.*' => ['nullable', 'string', 'max:80'],
        ]);

        $testing = (bool) ($data['is_testing'] ?? false);
        // A testing tag is a tool of who sends: people never see it among the topics.
        $public = ! $testing && (bool) ($data['is_public'] ?? false);
        // The names for the public belong to a public tag: only the languages somebody wrote in are kept.
        $names = $public ? array_filter(array_map(fn (?string $name): string => trim((string) $name), $data['public_names'] ?? [])) : [];

        return ['name' => $data['name'], 'is_testing' => $testing, 'is_public' => $public, 'public_names' => $names === [] ? null : $names];
    }
}
