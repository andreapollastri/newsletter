<?php

namespace App\Http\Controllers\Web;

use App\Audit\Audit;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\UserInvitation;
use App\Support\Permissions;
use App\Support\Settings;
use App\Support\Timezones;
use App\Support\UserLocale;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Role;

class UserController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorize('viewAny', User::class);

        $search = trim((string) $request->query('search'));
        $requireSecondFactor = Settings::bool('security.require_two_factor');

        return Inertia::render('users/index', [
            'requireSecondFactor' => $requireSecondFactor,
            'filters' => ['search' => $search],
            'roles' => Role::query()->orderBy('name')->pluck('name'),
            'users' => User::query()
                ->with('roles:id,name')
                ->withCount('passkeys')
                ->when($search !== '', fn ($query) => $query->where(fn ($inner) => $inner
                    ->whereLike('name', "%{$search}%")->orWhereLike('email', "%{$search}%")))
                ->orderBy('name')
                ->paginate(25)
                ->withQueryString()
                ->through(fn (User $user): array => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->roleName(),
                    'locale' => $user->preferredLocale(),
                    'timezone' => $user->timezone,
                    'two_factor' => $user->hasEnabledTwoFactorAuthentication(),
                    'passkeys' => $user->passkeys_count,
                    'email_codes' => $user->usesEmailCodes(),
                    'second_factor_required' => (bool) $user->two_factor_setup_required || ($requireSecondFactor && ! $user->hasEnabledTwoFactorAuthentication() && ! $user->usesEmailCodes() && $user->passkeys_count === 0),
                    'invited' => $user->hasPendingInvitation(),
                    'suspended_at' => $user->suspended_at?->toIso8601String(),
                    'last_login_at' => $user->last_login_at?->toIso8601String(),
                    'is_self' => $user->id === $request->user()->id,
                ]),
        ]);
    }

    /**
     * People are invited: they choose their own password from a signed link that expires.
     */
    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', User::class);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'role' => ['required', 'string', Rule::exists('roles', 'name')],
            'locale' => ['nullable', Rule::in(UserLocale::ALLOWED)],
        ]);

        $user = new User(['name' => $data['name'], 'email' => $data['email'], 'locale' => $data['locale'] ?? app()->getLocale()]);
        $user->password = Str::password(40);
        $user->save();
        $user->assignSingleRole($data['role']);

        $this->invite($user);

        Audit::action('users.invited', $user, ['role' => $data['role']]);

        return back()->with('success', __('Invitation sent to :email.', ['email' => $user->email]));
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $this->authorize('update', $user);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user)],
            'role' => ['required', 'string', Rule::exists('roles', 'name')],
            'locale' => ['required', Rule::in(UserLocale::ALLOWED)],
            'timezone' => ['nullable', 'string', fn (string $attribute, mixed $value, \Closure $fail) => $value === Timezones::BROWSER || Timezones::isValid($value) ?: $fail(__('Choose a valid time zone.'))],
        ]);

        $previousRole = $user->roleName();

        if ($previousRole === Permissions::ADMINISTRATOR && $data['role'] !== Permissions::ADMINISTRATOR && $this->isLastAdministrator($user)) {
            return back()->withErrors(['role' => __('At least one Administrator must remain.')]);
        }

        $user->update(['name' => $data['name'], 'email' => $data['email'], 'locale' => $data['locale'], 'timezone' => $data['timezone'] ?? null]);

        if ($previousRole !== $data['role']) {
            $user->assignSingleRole($data['role']);
            Audit::action('users.role-changed', $user, ['from' => $previousRole, 'to' => $data['role']]);
        }

        return back()->with('success', __('User saved.'));
    }

    public function suspend(User $user): RedirectResponse
    {
        $this->authorize('delete', $user);

        if ($this->isLastAdministrator($user)) {
            return back()->with('error', __('At least one Administrator must remain.'));
        }

        $user->forceFill(['suspended_at' => now(), 'remember_token' => Str::random(60)])->save();
        $user->tokens()->delete();

        Audit::action('users.suspended', $user);

        return back()->with('success', __('Account suspended.'));
    }

    /**
     * For somebody who lost the phone or the mailbox: takes away every second factor — authenticator
     * app with its recovery codes, codes by email, passkeys — so that the password is enough to get
     * back in. Where the organisation requires a second factor, a new one is set up right after.
     */
    public function resetSecondFactor(Request $request, User $user): RedirectResponse
    {
        $this->authorize('update', $user);
        abort_if($user->is($request->user()), 422, __('Use Account → Security for your own account.'));

        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'email_two_factor_at' => null,
            'two_factor_setup_required' => false,
        ])->save();
        $passkeys = $user->passkeys()->count();
        $user->passkeys()->delete();

        Audit::action('users.second-factor-reset', $user, ['passkeys_removed' => $passkeys]);

        return back()->with('success', __('Second factor removed: :name now signs in with the password alone.', ['name' => $user->name]));
    }

    public function resume(User $user): RedirectResponse
    {
        $this->authorize('update', $user);

        $user->forceFill(['suspended_at' => null])->save();

        Audit::action('users.resumed', $user);

        return back()->with('success', __('Account reactivated.'));
    }

    public function resendInvitation(User $user): RedirectResponse
    {
        $this->authorize('update', $user);

        abort_unless($user->hasPendingInvitation(), 422);

        $this->invite($user);

        return back()->with('success', __('Invitation sent to :email.', ['email' => $user->email]));
    }

    public function destroy(User $user): RedirectResponse
    {
        $this->authorize('delete', $user);

        if ($this->isLastAdministrator($user)) {
            return back()->with('error', __('At least one Administrator must remain.'));
        }

        if ($user->campaigns()->exists()) {
            return back()->with('error', __('This person owns campaigns: suspend the account instead, or move the campaigns first.'));
        }

        $user->tokens()->delete();
        $user->delete();

        // What happened stays in the audit log; who it was does not (GDPR, art. 17).
        Audit::action('users.deleted', null, ['account' => Audit::forget($user)]);

        return back()->with('success', __('User deleted.'));
    }

    private function invite(User $user): void
    {
        $token = Str::random(48);

        $user->forceFill(['invitation_token' => hash('sha256', $token), 'invited_at' => now()])->saveQuietly();
        $user->notify(new UserInvitation($token));
    }

    private function isLastAdministrator(User $user): bool
    {
        return $user->isAdministrator()
            && User::role(Permissions::ADMINISTRATOR)->whereNull('suspended_at')->whereKeyNot($user->id)->doesntExist();
    }
}
