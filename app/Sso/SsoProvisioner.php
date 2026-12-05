<?php

namespace App\Sso;

use App\Audit\Audit;
use App\Models\SsoIdentity;
use App\Models\SsoProvider;
use App\Models\User;
use App\Support\Permissions;
use App\Support\UserLocale;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * Decides which account a verified sign-in belongs to.
 *
 * The provider's `sub` is the key. The email is used once, to find the account the first time, and
 * only when the provider vouches for it.
 */
final class SsoProvisioner
{
    /**
     * @param  array<string, mixed>  $claims  verified ID token claims, completed with UserInfo
     */
    public function resolve(SsoProvider $provider, array $claims): User
    {
        $subject = (string) $claims['sub'];
        $email = $this->email($provider, $claims);

        if ($email !== null && ! $provider->allowsEmail($email)) {
            throw SsoException::because('domain-not-allowed', __('This email address is not allowed to sign in here.'));
        }

        return DB::transaction(function () use ($provider, $claims, $subject, $email): User {
            $identity = SsoIdentity::query()->where('provider', $provider->slug)->where('subject', $subject)->first();
            $user = $identity?->user ?? $this->linkOrCreate($provider, $claims, $subject, $email);

            if ($user->isSuspended()) {
                throw SsoException::because('suspended', __('This account is suspended.'));
            }

            SsoIdentity::query()->updateOrCreate(
                ['provider' => $provider->slug, 'subject' => $subject],
                ['user_id' => $user->id, 'email' => $email, 'last_login_at' => now()],
            );

            // Signing in through the provider is the acceptance of a pending invitation.
            if ($user->hasPendingInvitation()) {
                $user->forceFill(['invitation_token' => null, 'email_verified_at' => $user->email_verified_at ?? now()])->saveQuietly();
            }

            if ($provider->sync_roles) {
                $this->followProviderRole($provider, $claims, $user);
            }

            return $user;
        });
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function linkOrCreate(SsoProvider $provider, array $claims, string $subject, ?string $email): User
    {
        if ($email === null) {
            throw SsoException::because('no-verified-email', __('The provider did not confirm your email address, so your account cannot be found.'));
        }

        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();

        if ($user !== null) {
            Audit::access('auth.sso-linked', $user, ['provider' => $provider->slug]);

            return $user;
        }

        if (! $provider->create_users) {
            throw SsoException::because('no-account', __('There is no account for this email address. Ask an administrator for an invitation.'));
        }

        $role = $this->mappedRole($provider, $claims) ?? $this->existingRole($provider->default_role) ?? Permissions::EDITOR;

        $user = new User([
            'name' => $this->name($claims, $email),
            'email' => $email,
            'locale' => $this->locale($claims),
        ]);
        // Nobody knows this password: the account is used through the provider, or after a reset.
        $user->password = Str::password(40);
        $user->email_verified_at = now();
        $user->save();
        $user->assignSingleRole($role);

        Audit::action('users.created-by-sso', $user, ['provider' => $provider->slug, 'role' => $role], $user);

        return $user;
    }

    /**
     * The address the provider vouches for, lower-cased, or null.
     *
     * @param  array<string, mixed>  $claims
     */
    private function email(SsoProvider $provider, array $claims): ?string
    {
        $email = $claims[$provider->email_claim ?: 'email'] ?? null;

        if (! is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        $verified = filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return $verified || $provider->trust_email ? Str::lower($email) : null;
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function name(array $claims, string $email): string
    {
        foreach (['name', 'preferred_username', 'nickname'] as $claim) {
            if (is_string($claims[$claim] ?? null) && trim($claims[$claim]) !== '') {
                return Str::limit(trim($claims[$claim]), 250, '');
            }
        }

        return Str::headline(Str::before($email, '@'));
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function locale(array $claims): string
    {
        $locale = Str::lower(substr((string) ($claims['locale'] ?? ''), 0, 2));

        return UserLocale::isAllowed($locale) ? $locale : UserLocale::default();
    }

    /**
     * The first rule of the provider's map that matches a value of the role claim.
     *
     * @param  array<string, mixed>  $claims
     */
    private function mappedRole(SsoProvider $provider, array $claims): ?string
    {
        if (blank($provider->role_claim) || blank($provider->role_map)) {
            return null;
        }

        $values = array_map(strval(...), array_filter((array) (array_key_exists($provider->role_claim, $claims) ? $claims[$provider->role_claim] : data_get($claims, $provider->role_claim, [])), is_scalar(...)));

        foreach ($provider->role_map as $rule) {
            if (in_array((string) ($rule['value'] ?? ''), $values, true)) {
                return $this->existingRole($rule['role'] ?? null);
            }
        }

        return null;
    }

    private function existingRole(?string $name): ?string
    {
        return filled($name) && Role::query()->where('name', $name)->where('guard_name', Permissions::GUARD)->exists() ? $name : null;
    }

    /**
     * Keeps the role in step with the provider at every sign-in, when the provider is set up to do so.
     * The last Administrator is never demoted this way.
     *
     * @param  array<string, mixed>  $claims
     */
    private function followProviderRole(SsoProvider $provider, array $claims, User $user): void
    {
        $role = $this->mappedRole($provider, $claims);
        $current = $user->roleName();

        if ($role === null || $role === $current) {
            return;
        }

        $isLastAdministrator = $current === Permissions::ADMINISTRATOR
            && User::role(Permissions::ADMINISTRATOR)->whereNull('suspended_at')->count() <= 1;

        if ($isLastAdministrator) {
            return;
        }

        $user->assignSingleRole($role);

        Audit::action('users.role-changed', $user, ['from' => $current, 'to' => $role, 'provider' => $provider->slug], $user);
    }
}
