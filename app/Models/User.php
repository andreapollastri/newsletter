<?php

namespace App\Models;

use App\Enums\UserRole;
use App\Support\Permissions;
use App\Support\UserLocale;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements HasLocalePreference, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, LogsActivity, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'locale',
        'timezone',
        'password',
        'role',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'invitation_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'two_factor_confirmed_at' => 'datetime',
            'two_factor_setup_required' => 'boolean',
            'email_two_factor_at' => 'datetime',
            'last_login_at' => 'datetime',
            'suspended_at' => 'datetime',
            'invited_at' => 'datetime',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'email', 'locale', 'timezone', 'suspended_at'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('users');
    }

    /**
     * @return HasMany<Campaign, $this>
     */
    public function campaigns(): HasMany
    {
        return $this->hasMany(Campaign::class);
    }

    public function isEditor(): bool
    {
        return $this->hasRole(Permissions::EDITOR);
    }

    public function isManager(): bool
    {
        return $this->hasRole(Permissions::MANAGER);
    }

    public function isAdministrator(): bool
    {
        return $this->hasRole(Permissions::ADMINISTRATOR);
    }

    /**
     * Whether the user works across every campaign (2.x: Manager or Administrator) rather than only on
     * the ones they own.
     */
    public function canAccessManagementFeatures(): bool
    {
        return $this->can('reports.view');
    }

    public function canManageUsers(): bool
    {
        return $this->can('users.manage');
    }

    public function canManageApiTokens(): bool
    {
        return $this->can('tokens.all') || $this->can('tokens.own');
    }

    public function canAccessCampaign(Campaign $campaign): bool
    {
        if ($this->canAccessManagementFeatures()) {
            return true;
        }

        return $campaign->user_id === $this->id;
    }

    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    public function hasPendingInvitation(): bool
    {
        return $this->invitation_token !== null;
    }

    /**
     * A second factor that Fortify will ask for at sign-in, or a passkey that replaces the password.
     */
    public function hasSecondFactor(): bool
    {
        return $this->hasEnabledTwoFactorAuthentication() || $this->usesEmailCodes() || $this->passkeys()->exists();
    }

    /**
     * Codes by email as second factor: asked for after the password when there is no authenticator app.
     */
    public function usesEmailCodes(): bool
    {
        return $this->email_two_factor_at !== null;
    }

    /**
     * The name of the role shown in the interface (a user holds one role).
     */
    public function roleName(): ?string
    {
        return $this->roles->first()?->name;
    }

    /**
     * Gives the user exactly one role and keeps the legacy `role` column in step for system roles.
     */
    public function assignSingleRole(string $roleName): void
    {
        $legacy = match ($roleName) {
            Permissions::ADMINISTRATOR => UserRole::Administrator,
            Permissions::MANAGER => UserRole::Manager,
            default => UserRole::Editor,
        };

        if ($this->role !== $legacy) {
            $this->forceFill(['role' => $legacy])->saveQuietly();
        }

        $this->syncRoles([$roleName]);
    }

    protected static function booted(): void
    {
        static::creating(function (User $user): void {
            if (! UserLocale::isAllowed($user->locale ?? null)) {
                $user->locale = UserLocale::negotiateFromRequest(request());
            }

            if ($user->role === null) {
                $user->role = static::query()->exists() ? UserRole::Editor : UserRole::Administrator;
            }
        });

        static::saved(function (User $user): void {
            if (($user->wasRecentlyCreated || $user->wasChanged('role')) && $user->role !== null) {
                $user->syncRoles([$user->role->systemRole()]);
            }
        });
    }

    public function preferredLocale(): string
    {
        $locale = $this->locale ?? config('app.locale', UserLocale::default());

        return UserLocale::isAllowed($locale) ? $locale : UserLocale::default();
    }
}
