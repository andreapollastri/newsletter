<?php

namespace App\Http\Controllers\Web;

use App\Audit\Audit;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Settings;
use App\Support\Timezones;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SettingsController extends Controller
{
    public function edit(Request $request): Response
    {
        abort_unless($request->user()->can('settings.manage'), 403);

        return Inertia::render('settings/index', [
            'settings' => [
                'organisation_name' => (string) (Settings::get('organisation.name') ?: config('app.name')),
                'organisation_timezone' => Timezones::organisation(),
                'require_two_factor' => Settings::bool('security.require_two_factor'),
                'audit_retention_days' => (int) Settings::get('audit.retention_days', config('activitylog.clean_after_days')),
            ],
            'timezones' => Timezones::identifiers(),
            'withoutSecondFactor' => User::query()->whereNull('suspended_at')->get()->reject(fn (User $user): bool => $user->hasSecondFactor())->count(),
            'upgraded' => Settings::get('installation.origin') === '2.x',
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403);

        $data = $request->validate([
            'organisation_name' => ['required', 'string', 'max:120'],
            'organisation_timezone' => ['required', 'string', 'timezone:all'],
            'require_two_factor' => ['boolean'],
            'audit_retention_days' => ['required', 'integer', 'min:30', 'max:3650'],
        ]);

        $before = [
            'organisation.name' => Settings::get('organisation.name'),
            'organisation.timezone' => Settings::get('organisation.timezone'),
            'security.require_two_factor' => Settings::bool('security.require_two_factor'),
            'audit.retention_days' => Settings::get('audit.retention_days'),
        ];
        $after = [
            'organisation.name' => $data['organisation_name'],
            'organisation.timezone' => $data['organisation_timezone'],
            'security.require_two_factor' => (bool) ($data['require_two_factor'] ?? false),
            'audit.retention_days' => (int) $data['audit_retention_days'],
        ];

        Settings::setMany($after);

        $changed = array_keys(array_filter($after, fn ($value, $key) => $before[$key] !== $value, ARRAY_FILTER_USE_BOTH));
        if ($changed !== []) {
            Audit::action('settings.updated', null, [
                'old' => array_intersect_key($before, array_flip($changed)),
                'new' => array_intersect_key($after, array_flip($changed)),
            ]);
        }

        return back()->with('success', __('Settings saved.'));
    }

    /**
     * What the automatic upgrade from 2.x changed, for the people who did not run it by hand.
     */
    public function upgrade(Request $request): Response
    {
        abort_unless($request->user()->can('settings.manage'), 403);
        abort_unless(Settings::get('installation.origin') === '2.x', 404);

        return Inertia::render('settings/upgrade', [
            'upgradedAt' => Settings::get('installation.version_3_at'),
            'timezone' => Settings::get('upgrade.timezone'),
            'organisationTimezone' => Timezones::organisation(),
            'roles' => Settings::get('upgrade.roles', []),
            'twoFactor' => Settings::get('upgrade.two_factor', ['moved' => [], 'setup_required' => []]),
            'queue' => Settings::get('sending.queue'),
        ]);
    }
}
