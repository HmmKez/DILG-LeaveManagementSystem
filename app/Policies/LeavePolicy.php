<?php

namespace App\Policies;

use App\Models\Leave;
use App\Models\User;

/**
 * Who may do what to a leave request (flaws S3, C8).
 *
 * - The owner can view their own request and act on it.
 * - HR, Admin and the Supervisor can view any request (they review them).
 * - Only the owner can edit, withdraw, cancel or restore, never on someone else's behalf.
 * - Medical/wellness attachments are visible to the owner and HR only.
 */
class LeavePolicy
{
    public function view(User $user, Leave $leave): bool
    {
        return $this->owns($user, $leave) || $user->isReviewer();
    }

    /** Editing is allowed only before any approver has acted. */
    public function update(User $user, Leave $leave): bool
    {
        return $this->owns($user, $leave) && $leave->isAwaitingFirstAction();
    }

    /** "Delete" is a withdrawal of a request no one has acted on yet. */
    public function delete(User $user, Leave $leave): bool
    {
        return $this->update($user, $leave);
    }

    public function cancel(User $user, Leave $leave): bool
    {
        return $this->owns($user, $leave);
    }

    public function restore(User $user, Leave $leave): bool
    {
        return $this->owns($user, $leave);
    }

    public function viewAttachments(User $user, Leave $leave): bool
    {
        if ($this->owns($user, $leave) || $user->role === 'hr') {
            return true;
        }

        return $leave->hasConfidentialAttachments() ? false : $user->isReviewer();
    }

    private function owns(User $user, Leave $leave): bool
    {
        return (int) $leave->user_id === (int) $user->id;
    }
}
