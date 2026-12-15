<?php

namespace App\Http\Controllers\Web;

use App\Audit\Audit;
use App\Auth\EmailCodes;
use App\Http\Controllers\Controller;
use App\Models\SsoIdentity;
use App\Models\SsoProvider;
use App\Models\User;
use App\Support\Settings;
use App\Support\Timezones;
use App\Support\UserLocale;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Passkeys\Actions\DeletePasskey;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Passkeys;

class AccountController extends Controller
{
    public function profile(Request $request): Response
    {
        return Inertia::render('account/profile', [
            'timezones' => Timezones::identifiers(),
            'organisationTimezone' => Timezones::organisation(),
        ]);
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user)],
            'locale' => ['required', Rule::in(UserLocale::ALLOWED)],
            'timezone' => ['nullable', 'string', fn (string $attribute, mixed $value, \Closure $fail) => $value === Timezones::BROWSER || Timezones::isValid($value) ?: $fail(__('Choose a valid time zone.'))],
        ]);

        $user->update($data);

        return back()->with('success', __('Profile saved.'));
    }

    public function security(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('account/security', [
            'twoFactor' => [
                'enabled' => $user->hasEnabledTwoFactorAuthentication(),
                'pending' => $user->two_factor_secret !== null && $user->two_factor_confirmed_at === null,
                'required' => (bool) $user->two_factor_setup_required || (Settings::bool('security.require_two_factor') && ! $user->hasSecondFactor()),
            ],
            'emailCodes' => [
                'enabled' => $user->usesEmailCodes(),
                'pending' => app(EmailCodes::class)->isPending($request->session(), 'setup'),
                'email' => $user->email,
            ],
            'passkeys' => $user->passkeys()->latest()->get()->map(fn (Passkey $passkey): array => [
                'id' => $passkey->id,
                'name' => $passkey->name,
                'credential_id' => $passkey->credential_id,
                'last_used_at' => $passkey->last_used_at?->toIso8601String(),
                'created_at' => $passkey->created_at?->toIso8601String(),
            ]),
            'passkeyAccount' => $this->passkeyAccount($user),
            'secondFactorRequired' => Settings::bool('security.require_two_factor'),
            'sessions' => $this->sessions($request),
            'identities' => $this->identities($user),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]);
    }

    /**
     * Codes by email are switched on once a code sent to the mailbox has come back: it proves the
     * address receives them.
     */
    public function sendEmailCode(Request $request, EmailCodes $codes): RedirectResponse
    {
        if (($problem = $codes->send($request->user(), $request->session(), 'setup')) !== null) {
            return back()->with('error', $problem);
        }

        return back()->with('success', __('We sent a code to :email.', ['email' => $request->user()->email]));
    }

    public function enableEmailCodes(Request $request, EmailCodes $codes): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:12']]);
        $user = $request->user();

        if (! $codes->check($user, $request->session(), 'setup', $data['code'])) {
            throw ValidationException::withMessages(['code' => __('The code is not right.')]);
        }

        $user->forceFill(['email_two_factor_at' => now(), 'two_factor_setup_required' => false])->save();
        Audit::access('auth.email-codes-enabled', $user);

        return back()->with('success', __('Codes by email are on: you will be asked for one after your password.'));
    }

    public function disableEmailCodes(Request $request): RedirectResponse
    {
        $request->user()->forceFill(['email_two_factor_at' => null])->save();
        Audit::access('auth.email-codes-disabled', $request->user());

        return back()->with('success', __('Codes by email are off.'));
    }

    /**
     * Removes one of the person's own passkeys. With "Require a second factor" on, removing the last
     * second factor is allowed: the person is then held on Account → Security until they set up another.
     */
    public function destroyPasskey(Request $request, Passkey $passkey, DeletePasskey $deletePasskey): RedirectResponse
    {
        $user = $request->user();

        abort_unless((int) $passkey->user_id === (int) $user->getKey(), 404);

        $deletePasskey($user, $passkey);

        return back()->with('success', __('Passkey ":name" removed.', ['name' => $passkey->name]));
    }

    /**
     * What the browser needs to tell the password manager which passkeys of this account still work
     * (WebAuthn Signal API): a passkey removed here then stops being offered on the device too.
     *
     * @return array{rp_id: string, user_id: string, name: string, display_name: string}
     */
    private function passkeyAccount(User $user): array
    {
        return [
            'rp_id' => Passkeys::relyingPartyId(),
            'user_id' => rtrim(strtr(base64_encode($user->getPasskeyUserHandle()), '+/', '-_'), '='),
            'name' => $user->getPasskeyUsername(),
            'display_name' => $user->getPasskeyDisplayName(),
        ];
    }

    /**
     * Unties the account from a provider: the next sign-in through it is matched by email again.
     */
    public function destroyIdentity(Request $request, SsoIdentity $identity): RedirectResponse
    {
        abort_unless($identity->user_id === $request->user()->id, 404);

        $identity->delete();

        Audit::access('auth.sso-unlinked', $request->user(), ['provider' => $identity->provider]);

        return back()->with('success', __('Sign-in removed.'));
    }

    /**
     * @return list<array{id: int, provider: string, email: ?string, last_login_at: ?string}>
     */
    private function identities(User $user): array
    {
        $names = SsoProvider::query()->pluck('name', 'slug');
        $environment = SsoProvider::fromEnvironment();

        return SsoIdentity::query()->where('user_id', $user->id)->orderBy('provider')->get()
            ->map(fn (SsoIdentity $identity): array => [
                'id' => $identity->id,
                'provider' => $environment?->slug === $identity->provider ? $environment->name : ($names[$identity->provider] ?? $identity->provider),
                'email' => $identity->email,
                'last_login_at' => $identity->last_login_at?->toIso8601String(),
            ])->all();
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
        ]);

        $request->user()->update(['password' => $data['password']]);

        Audit::access('auth.password-changed', $request->user());

        return back()->with('success', __('Password updated.'));
    }

    public function logoutOtherSessions(Request $request): RedirectResponse
    {
        $data = $request->validate(['password' => ['required', 'current_password']]);

        Auth::logoutOtherDevices($data['password']);

        if (config('session.driver') === 'database') {
            DB::table((string) config('session.table', 'sessions'))
                ->where('user_id', $request->user()->id)
                ->where('id', '!=', $request->session()->getId())
                ->delete();
        }

        Audit::access('auth.other-sessions-ended', $request->user());

        return back()->with('success', __('Other sessions signed out.'));
    }

    /**
     * Only the database session driver knows about the other sessions of a person.
     *
     * @return list<array{current: bool, ip: ?string, agent: ?string, last_active_at: string}>|null
     */
    private function sessions(Request $request): ?array
    {
        if (config('session.driver') !== 'database') {
            return null;
        }

        return DB::table((string) config('session.table', 'sessions'))
            ->where('user_id', $request->user()->id)
            ->orderByDesc('last_activity')
            ->limit(20)
            ->get()
            ->map(fn (object $session): array => [
                'current' => $session->id === $request->session()->getId(),
                'ip' => $session->ip_address,
                'agent' => $session->user_agent,
                'last_active_at' => gmdate('Y-m-d\TH:i:s\Z', (int) $session->last_activity),
            ])
            ->all();
    }
}
