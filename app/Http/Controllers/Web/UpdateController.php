<?php

namespace App\Http\Controllers\Web;

use App\Audit\Audit;
use App\Http\Controllers\Controller;
use App\Updates\UpdateFailed;
use App\Updates\Updater;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class UpdateController extends Controller
{
    public function __construct(private readonly Updater $updater) {}

    public function index(Request $request): Response
    {
        $this->authorizeAccess($request);

        return Inertia::render('updates/index', $this->state());
    }

    public function status(Request $request): JsonResponse
    {
        $this->authorizeAccess($request);

        return response()->json([
            'busy' => $this->updater->running() || $this->updater->requested(),
            'running' => $this->updater->running(),
            'message' => $this->updater->state()['message'] ?? null,
        ]);
    }

    public function check(Request $request): RedirectResponse
    {
        $this->authorizeAccess($request);

        try {
            $this->updater->check();
        } catch (UpdateFailed $e) {
            return back()->with('error', __('The repository is not reachable.').' '.$e->getMessage());
        }

        $available = $this->updater->available();

        return back()->with('success', $available
            ? __(':build is available.', ['build' => $available])
            : __('Newsletter is on the newest build of its channel.'));
    }

    public function apply(Request $request): RedirectResponse
    {
        $this->authorizeAccess($request);

        $force = $request->boolean('force');

        if (! $this->updater->managed() || $this->updater->running() || $this->updater->requested()) {
            return back()->with('error', __('An update cannot be started right now.'));
        }

        $this->updater->request($force, $request->user()->email);

        Audit::action('updates.requested', null, ['force' => $force, 'target' => $this->updater->available()]);

        return back()->with('success', __('The update starts within a minute…'));
    }

    public function channel(Request $request): RedirectResponse
    {
        $this->authorizeAccess($request);

        $data = $request->validate(['channel' => ['required', Rule::in(['stable', 'beta'])]]);

        $this->updater->setChannel($data['channel']);

        Audit::action('updates.channel-changed', null, ['channel' => $data['channel']]);

        return back()->with('success', $data['channel'] === 'beta'
            ? __('Newsletter now follows the main branch.')
            : __('Newsletter now follows the stable releases.'));
    }

    public function automatic(Request $request): RedirectResponse
    {
        $this->authorizeAccess($request);

        $on = $request->boolean('automatic');
        $this->updater->setAutomatic($on);

        Audit::action('updates.automatic-changed', null, ['automatic' => $on]);

        return back()->with('success', $on ? __('Automatic updates are on.') : __('Automatic updates are off.'));
    }

    /**
     * @return array<string, mixed>
     */
    private function state(): array
    {
        $state = $this->updater->state();
        $managed = $this->updater->managed();
        // The installed build as the last check named it, and the newest build of the channel it saw.
        $installed = (string) ($state['current'] ?? rescue(fn () => $this->updater->installed(), '', false));
        $available = $this->updater->available();
        $newest = $state[$this->updater->channel() === 'beta' ? 'main' : 'latest'] ?? null;

        return [
            'enabled' => (bool) config('updates.enabled'),
            'managed' => $managed,
            'layout' => $this->updater->layout(),
            'schedulerRunning' => $this->updater->schedulerRunning(),
            'version' => $this->updater->version(),
            'installed' => $installed,
            'installedUrl' => $installed !== '' ? $this->updater->releaseUrl($installed) : null,
            'available' => $available,
            'newest' => $newest,
            'newestUrl' => $newest ? $this->updater->releaseUrl((string) $newest) : null,
            'waiting' => $this->updater->waiting(),
            'checkedAt' => $state['checked_at'] ?? null,
            'channel' => $this->updater->channel(),
            'automatic' => $this->updater->automatic(),
            'time' => (string) config('updates.time'),
            'busy' => $this->updater->running() || $this->updater->requested(),
            'running' => $this->updater->running(),
            'last' => [
                'status' => $state['status'] ?? null,
                'message' => $state['message'] ?? null,
                'finishedAt' => $state['finished_at'] ?? null,
                'automatic' => (bool) ($state['triggered_automatically'] ?? false),
                'log' => array_values((array) ($state['log'] ?? [])),
            ],
        ];
    }

    private function authorizeAccess(Request $request): void
    {
        abort_unless($request->user()->can('updates.manage'), 403);
    }
}
