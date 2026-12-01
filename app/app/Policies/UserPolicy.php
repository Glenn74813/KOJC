<?php

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('users.manage');
    }

    public function update(User $actor, User $target): bool
    {
        // Only a Super Admin may edit another Super Admin.
        return $actor->can('users.manage') && (! $target->hasRole('Super Admin') || $actor->hasRole('Super Admin'));
    }
}
