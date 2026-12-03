<?php

namespace App\Support;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The catalogue of permissions and the system roles built on it.
 *
 * Editor, Manager and Administrator reproduce the fixed roles of 2.x exactly; Analyst is new.
 * System roles are re-synchronised by `sync()` (called from migrations), custom roles are left alone.
 */
final class Permissions
{
    public const string GUARD = 'web';

    public const string EDITOR = 'Editor';

    public const string MANAGER = 'Manager';

    public const string ADMINISTRATOR = 'Administrator';

    public const string ANALYST = 'Analyst';

    /**
     * Permissions grouped by area: `area.action`.
     *
     * @var array<string, list<string>>
     */
    public const array CATALOGUE = [
        'dashboard' => ['view'],
        'subscribers' => ['view', 'create', 'update', 'delete', 'import', 'export', 'erase'],
        'tags' => ['manage'],
        'fields' => ['manage'],
        'segments' => ['view', 'manage'],
        'campaigns' => ['view', 'create', 'update', 'delete'],
        'messages' => ['view', 'view-sent', 'create', 'update', 'delete', 'send'],
        'templates' => ['view', 'manage'],
        'automations' => ['view', 'manage', 'activate'],
        'reports' => ['view', 'export'],
        'suppression' => ['manage'],
        'gdpr' => ['manage'],
        'users' => ['manage'],
        'roles' => ['manage'],
        'tokens' => ['own', 'all'],
        'webhooks' => ['manage'],
        'sso' => ['manage'],
        'settings' => ['manage'],
        'audit' => ['view', 'export'],
        'updates' => ['manage'],
        'data' => ['backup'],
    ];

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        $names = [];
        foreach (self::CATALOGUE as $area => $actions) {
            foreach ($actions as $action) {
                $names[] = "{$area}.{$action}";
            }
        }

        return $names;
    }

    /**
     * @return list<string>
     */
    public static function systemRoles(): array
    {
        return [self::ADMINISTRATOR, self::MANAGER, self::EDITOR, self::ANALYST];
    }

    public static function isSystemRole(string $name): bool
    {
        return in_array($name, self::systemRoles(), true);
    }

    /**
     * @return list<string>
     */
    public static function forSystemRole(string $role): array
    {
        return match ($role) {
            self::ADMINISTRATOR => self::all(),
            self::MANAGER => [
                'dashboard.view',
                'subscribers.view', 'subscribers.create', 'subscribers.update', 'subscribers.delete', 'subscribers.import', 'subscribers.export',
                'tags.manage', 'fields.manage', 'segments.view', 'segments.manage',
                'campaigns.view', 'campaigns.create', 'campaigns.update', 'campaigns.delete',
                'messages.view', 'messages.view-sent', 'messages.create', 'messages.update', 'messages.delete', 'messages.send',
                'templates.view', 'templates.manage',
                'automations.view', 'automations.manage', 'automations.activate',
                'reports.view', 'reports.export', 'suppression.manage',
            ],
            self::EDITOR => [
                'campaigns.view', 'messages.view', 'messages.create', 'messages.update', 'messages.delete',
            ],
            self::ANALYST => [
                'dashboard.view', 'subscribers.view', 'segments.view', 'campaigns.view',
                'messages.view', 'messages.view-sent', 'templates.view', 'automations.view',
                'reports.view', 'reports.export',
            ],
            default => [],
        };
    }

    /**
     * Creates missing permissions and brings the system roles in line with the catalogue. Idempotent.
     */
    public static function sync(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::all() as $name) {
            Permission::findOrCreate($name, self::GUARD);
        }

        foreach (self::systemRoles() as $name) {
            Role::findOrCreate($name, self::GUARD)->syncPermissions(self::forSystemRole($name));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
