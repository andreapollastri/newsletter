<?php

namespace App\Enums;

use App\Support\Permissions;

enum UserRole: string
{
    case Editor = 'editor';
    case Manager = 'manager';
    case Administrator = 'administrator';

    /**
     * The 3.0 role that carries the permissions this 2.x role had.
     */
    public function systemRole(): string
    {
        return match ($this) {
            self::Editor => Permissions::EDITOR,
            self::Manager => Permissions::MANAGER,
            self::Administrator => Permissions::ADMINISTRATOR,
        };
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::Editor => __('Editor'),
            self::Manager => __('Manager'),
            self::Administrator => __('Administrator'),
        };
    }
}
