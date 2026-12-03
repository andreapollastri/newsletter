<?php

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('users.manage');
    }

    public function view(User $user, User $model): bool
    {
        return $user->can('users.manage');
    }

    public function create(User $user): bool
    {
        return $user->can('users.manage');
    }

    public function update(User $user, User $model): bool
    {
        return $user->can('users.manage');
    }

    /**
     * Nobody deletes or suspends their own account.
     */
    public function delete(User $user, User $model): bool
    {
        return $user->can('users.manage') && $user->id !== $model->id;
    }

    public function restore(User $user, User $model): bool
    {
        return $user->can('users.manage');
    }

    public function forceDelete(User $user, User $model): bool
    {
        return $this->delete($user, $model);
    }
}
