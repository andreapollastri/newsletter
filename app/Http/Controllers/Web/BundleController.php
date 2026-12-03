<?php

namespace App\Http\Controllers\Web;

use App\Audit\Audit;
use App\Http\Controllers\Controller;
use App\Services\ConfigurationBundle;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Settings → Move the set-up: export tags, fields, segments, templates and campaigns as one file, or
 * bring such a file in after looking at what it would do.
 */
class BundleController extends Controller
{
    private const string DISK = 'local';

    public function __construct(private readonly ConfigurationBundle $bundle) {}

    public function index(Request $request): Response
    {
        $this->allowed($request);

        return Inertia::render('settings/transfer', [
            'parts' => ConfigurationBundle::PARTS,
            'pending' => $request->session()->get('bundle.plan'),
            'result' => $request->session()->get('bundle_result'),
        ]);
    }

    public function export(Request $request): BinaryFileResponse
    {
        $this->allowed($request);

        $data = $request->validate(['parts' => ['required', 'array', 'min:1'], 'parts.*' => [Rule::in(ConfigurationBundle::PARTS)]]);

        Audit::action('data.bundle-exported', null, ['parts' => $data['parts']]);

        return response()->download($this->bundle->export($data['parts']), 'newsletter-setup-'.now()->format('Ymd-His').'.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    /**
     * Takes the file and shows what it holds. Nothing is brought in yet.
     */
    public function upload(Request $request): RedirectResponse
    {
        $this->allowed($request);

        $request->validate(['file' => ['required', 'file', 'max:51200', 'extensions:zip']]);

        $this->forget($request);
        $path = $request->file('file')->storeAs('bundles', Str::random(40).'.zip', self::DISK);

        try {
            $plan = $this->bundle->inspect(Storage::disk(self::DISK)->path($path));
        } catch (Throwable $e) {
            Storage::disk(self::DISK)->delete($path);

            return back()->withErrors(['file' => $e instanceof \RuntimeException ? $e->getMessage() : __('This is not a bundle made by this application.')]);
        }

        $request->session()->put('bundle', ['path' => $path, 'plan' => $plan + ['file' => $request->file('file')->getClientOriginalName()]]);

        return back();
    }

    public function apply(Request $request): RedirectResponse
    {
        $this->allowed($request);

        $data = $request->validate(['existing' => ['required', Rule::in(['skip', 'update'])]]);
        $path = $request->session()->get('bundle.path');

        if (! is_string($path) || ! Storage::disk(self::DISK)->exists($path)) {
            return back()->with('error', __('Upload the bundle again.'));
        }

        try {
            $result = $this->bundle->import(Storage::disk(self::DISK)->path($path), $data['existing'] === 'update', $request->user());
        } catch (Throwable $e) {
            report($e);

            return back()->with('error', __('The bundle could not be brought in. Nothing was changed.'));
        } finally {
            $this->forget($request);
        }

        Audit::action('data.bundle-imported', null, ['existing' => $data['existing'], 'result' => $result]);

        return back()->with('success', __('The bundle was brought in.'))->with('bundle_result', $result);
    }

    public function discard(Request $request): RedirectResponse
    {
        $this->allowed($request);
        $this->forget($request);

        return back();
    }

    private function forget(Request $request): void
    {
        $path = $request->session()->pull('bundle.path');
        $request->session()->forget('bundle');

        if (is_string($path)) {
            Storage::disk(self::DISK)->delete($path);
        }
    }

    private function allowed(Request $request): void
    {
        abort_unless($request->user()->can('data.backup'), 403);
    }
}
