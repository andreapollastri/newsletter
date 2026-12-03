<?php

namespace App\Http\Controllers\Web;

use App\Audit\Audit;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Content → Media: the pictures uploaded for messages and templates.
 *
 * They are the files of one folder of the public disk — the same folder version 2 uploaded to, so
 * what was uploaded before is already here. A picture in an email must be reachable by anyone who
 * opens it: nothing here is private.
 */
class MediaController extends Controller
{
    public const string FOLDER = 'newsletter-images';

    private const array EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    public function index(Request $request): Response|JsonResponse
    {
        $this->authorizeUse($request);

        $files = $this->files();

        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['files' => $files]);
        }

        return Inertia::render('media/index', [
            'files' => $files,
            'canDelete' => $request->user()->can('templates.manage'),
        ]);
    }

    /**
     * Keeps a readable name — it is what people look for in the library — with a random tail, so
     * two "logo.png" do not overwrite each other. The extension comes from the content, not the name.
     */
    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorizeUse($request);

        $request->validate(['image' => ['required', 'image', 'mimes:jpg,jpeg,png,gif,webp', 'max:5120']]);

        $image = $request->file('image');
        $stem = Str::limit(Str::slug(pathinfo($image->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'image', 60, '');
        $path = $image->storeAs(self::FOLDER, $stem.'-'.Str::lower(Str::random(8)).'.'.$image->extension(), 'public');

        $file = $this->describe($path);

        return $request->wantsJson() ? response()->json($file) : back()->with('success', __('Picture uploaded.'));
    }

    public function destroy(Request $request, string $name): RedirectResponse
    {
        abort_unless($request->user()->can('templates.manage'), 403);
        abort_unless(preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name) === 1 && Storage::disk('public')->exists(self::FOLDER.'/'.$name), 404);

        Storage::disk('public')->delete(self::FOLDER.'/'.$name);
        Audit::action('media.deleted', null, ['file' => $name]);

        return back()->with('success', __('Picture deleted.'));
    }

    /**
     * @return list<array{name: string, url: string, size: int, modified_at: string}>
     */
    private function files(): array
    {
        return collect(Storage::disk('public')->files(self::FOLDER))
            ->filter(fn (string $path): bool => in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::EXTENSIONS, true))
            ->map($this->describe(...))
            ->sortByDesc('modified_at')
            ->values()
            ->all();
    }

    /**
     * @return array{name: string, url: string, size: int, modified_at: string}
     */
    private function describe(string $path): array
    {
        $disk = Storage::disk('public');

        return [
            'name' => basename($path),
            'url' => $disk->url($path),
            'size' => (int) $disk->size($path),
            'modified_at' => Carbon::createFromTimestamp($disk->lastModified($path))->toIso8601String(),
        ];
    }

    private function authorizeUse(Request $request): void
    {
        abort_unless($request->user()->can('messages.create') || $request->user()->can('messages.update') || $request->user()->can('templates.manage'), 403);
    }
}
