<?php

namespace App\Http\Controllers\Web;

use App\Audit\Audit;
use App\Console\Commands\Newsletter\PrunePersonalData;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Organisation;
use App\Support\Settings;
use App\Support\Timezones;
use App\Support\Tracking;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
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
                'public_sign_up' => Organisation::signUpOpen(),
                'audit_retention_days' => (int) Settings::get('audit.retention_days', config('activitylog.clean_after_days')),
                'organisation_address' => Organisation::address(),
                'organisation_privacy_url' => (string) Settings::get('organisation.privacy_url', ''),
                'organisation_privacy_contact' => Organisation::privacyContact(),
                'privacy_tracking' => (string) Settings::get('privacy.tracking', 'full'),
                'retention_tracking_days' => (int) Settings::get(PrunePersonalData::RULES['tracking'], 0),
                'retention_bounce_days' => (int) Settings::get(PrunePersonalData::RULES['bounces'], 0),
                'retention_pending_days' => (int) Settings::get(PrunePersonalData::RULES['pending'], 0),
            ],
            'trackingForcedOff' => ! config('newsletter.tracking.enabled', true),
            'subscribeUrl' => route('subscribe.form'),
            'embedUrl' => route('subscribe.embedded'),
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
            'public_sign_up' => ['sometimes', 'boolean'],
            'audit_retention_days' => ['required', 'integer', 'min:30', 'max:3650'],
            'organisation_address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'organisation_privacy_url' => ['sometimes', 'nullable', 'url:http,https', 'max:255'],
            'organisation_privacy_contact' => ['sometimes', 'nullable', 'string', 'max:255'],
            'privacy_tracking' => ['sometimes', Rule::in(Tracking::MODES)],
            'retention_tracking_days' => ['sometimes', 'integer', 'min:0', 'max:3650'],
            'retention_bounce_days' => ['sometimes', 'integer', 'min:0', 'max:3650'],
            'retention_pending_days' => ['sometimes', 'integer', 'min:0', 'max:3650'],
        ]);

        $after = [
            'organisation.name' => $data['organisation_name'],
            'organisation.timezone' => $data['organisation_timezone'],
            'security.require_two_factor' => (bool) ($data['require_two_factor'] ?? false),
            'audit.retention_days' => (int) $data['audit_retention_days'],
        ];

        // What a form that does not know about a setting leaves out stays as it is.
        foreach (['organisation_address' => 'organisation.address', 'organisation_privacy_url' => 'organisation.privacy_url', 'organisation_privacy_contact' => 'organisation.privacy_contact'] as $input => $key) {
            if (array_key_exists($input, $data)) {
                $after[$key] = trim((string) $data[$input]);
            }
        }

        if (array_key_exists('public_sign_up', $data)) {
            $after['subscribe.public'] = (bool) $data['public_sign_up'];
        }

        if (isset($data['privacy_tracking'])) {
            $after['privacy.tracking'] = $data['privacy_tracking'];
        }

        foreach (['retention_tracking_days' => 'tracking', 'retention_bounce_days' => 'bounces', 'retention_pending_days' => 'pending'] as $input => $rule) {
            if (isset($data[$input])) {
                $after[PrunePersonalData::RULES[$rule]] = (int) $data[$input];
            }
        }

        $before = array_map(fn (string $key): mixed => Settings::get($key), array_combine(array_keys($after), array_keys($after)));
        $before['security.require_two_factor'] = Settings::bool('security.require_two_factor');
        if (array_key_exists('subscribe.public', $after)) {
            $before['subscribe.public'] = Organisation::signUpOpen();
        }

        Settings::setMany($after);

        // Compared loosely on purpose: a setting never saved is null, and "nothing" must not count as a change.
        $changed = array_keys(array_filter($after, fn ($value, $key) => $before[$key] != $value, ARRAY_FILTER_USE_BOTH));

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
