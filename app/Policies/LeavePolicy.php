<?php

namespace App\Policies;

use App\Models\User;
use App\Models\Leave;

class LeavePolicy
{
    public function view(User $user, Leave $record): bool
    {
        return $user->id === $record->user_id || in_array($user->role, ['hr', 'admin'], true);
    }

    public function update(User $user, Leave $record): bool
    {
        return $user->id === $record->user_id;
    }

    public function delete(User $user, Leave $record): bool
    {
        return false;
    }

    public function cancel(User $user, Leave $record): bool
    {
        return $user->id === $record->user_id && $record->canBeCancelled();
    }

    public function restore(User $user, Leave $record): bool
    {
        return $user->id === $record->user_id;
    }

}
