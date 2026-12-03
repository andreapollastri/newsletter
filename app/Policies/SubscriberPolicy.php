<?php

namespace App\Policies;

use App\Models\Subscriber;
use App\Models\User;

class SubscriberPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('subscribers.view');
    }

    public function view(User $user, Subscriber $subscriber): bool
    {
        return $user->can('subscribers.view');
    }

    public function create(User $user): bool
    {
        return $user->can('subscribers.create');
    }

    public function update(User $user, Subscriber $subscriber): bool
    {
        return $user->can('subscribers.update');
    }

    public function delete(User $user, Subscriber $subscriber): bool
    {
        return $user->can('subscribers.delete');
    }

    public function restore(User $user, Subscriber $subscriber): bool
    {
        return $user->can('subscribers.delete');
    }

    public function forceDelete(User $user, Subscriber $subscriber): bool
    {
        return $user->can('subscribers.delete');
    }
}
