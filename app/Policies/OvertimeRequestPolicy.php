<?php

namespace App\Policies;

use App\Models\User;
use App\Models\OvertimeRequest;

class OvertimeRequestPolicy
{
    public function view(User $user, OvertimeRequest $record): bool
    {
        return $user->id === $record->user_id || in_array($user->role, ['hr', 'admin'], true);
    }

    public function update(User $user, OvertimeRequest $record): bool
    {
        return $user->id === $record->user_id;
    }

    public function delete(User $user, OvertimeRequest $record): bool
    {
        return false;
    }

    public function cancel(User $user, OvertimeRequest $record): bool
    {
        return $user->id === $record->user_id && $record->canBeCancelled();
    }

    public function restore(User $user, OvertimeRequest $record): bool
    {
        return $user->id === $record->user_id;
    }

}
