<?php

namespace App\Http\Middleware;

use App\Support\Settings;
use App\Support\Timezones;
use App\Support\UserLocale;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Data every page receives.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'app' => [
                'name' => Settings::get('organisation.name') ?: config('app.name'),
                'version' => self::installedVersion(),
            ],
            'auth' => [
                'user' => $user === null ? null : [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'locale' => $user->preferredLocale(),
                    'timezone' => $user->timezone,
                    'role' => $user->roleName(),
                    'two_factor_enabled' => $user->hasEnabledTwoFactorAuthentication(),
                ],
                'permissions' => $user === null ? [] : $user->getAllPermissions()->pluck('name')->values()->all(),
            ],
            'locale' => app()->getLocale(),
            'locales' => UserLocale::ALLOWED,
            'timezone' => Timezones::organisation(),
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'warning' => fn () => $request->session()->get('warning'),
                'shared_link' => fn () => $request->session()->get('shared_link'),
            ],
            'unreadNotifications' => fn () => $user?->unreadNotifications()->count() ?? 0,
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }

    private static function installedVersion(): string
    {
        $file = base_path('VERSION');

        return is_file($file) ? trim((string) file_get_contents($file)) : '';
    }
}
