<?php

namespace App\Policies;

use App\Models\OvertimeRequest;
use App\Models\User;

/** Who may do what to a CTO request (flaw S3). Mirrors LeavePolicy. */
class OvertimeRequestPolicy
{
    public function view(User $user, OvertimeRequest $cto): bool
    {
        return $this->owns($user, $cto) || $user->isReviewer();
    }

    public function update(User $user, OvertimeRequest $cto): bool
    {
        return $this->owns($user, $cto) && $cto->isAwaitingFirstAction();
    }

    public function delete(User $user, OvertimeRequest $cto): bool
    {
        return $this->update($user, $cto);
    }

    public function cancel(User $user, OvertimeRequest $cto): bool
    {
        return $this->owns($user, $cto);
    }

    public function restore(User $user, OvertimeRequest $cto): bool
    {
        return $this->owns($user, $cto);
    }

    private function owns(User $user, OvertimeRequest $cto): bool
    {
        return (int) $cto->user_id === (int) $user->id;
    }
}
