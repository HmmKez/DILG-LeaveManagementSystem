<?php

namespace App\Services;

use App\Models\Leave;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class LeaveDateReview
{
    // Called within the review transaction after locking the application.
    public function apply(Leave $leave, Request $request, bool $final): void
    {
        $dates = $leave->reviewDates();
        $request->validate([
            'date_status' => 'sometimes|array',
            'date_status.*' => 'required|in:approved,disapproved',
            'date_reason' => 'sometimes|array',
            'date_reason.*' => 'nullable|string|max:2000',
        ]);

        $statuses = $request->input('date_status');
        $reasons = $request->input('date_reason', []);

        if ($statuses !== null && (array_diff($dates, array_keys($statuses)) || array_diff(array_keys($statuses), $dates))) {
            throw ValidationException::withMessages(['date_status' => 'Please review each requested leave date.']);
        }

        if (count($dates) <= 1) {
            return;
        }

        $previousCredits = $leave->creditDeduction();
        $decisions = [];
        foreach ($dates as $date) {
            $previous = $leave->date_decisions[$date] ?? ['status' => 'approved', 'reason' => null];
            $status = $statuses[$date] ?? $previous['status'];
            $decisions[$date] = [
                'status' => $status,
                'reason' => $status === 'disapproved' ? ($statuses === null ? $previous['reason'] : ($reasons[$date] ?? null)) : null,
            ];
        }

        $leave->requested_dates = $dates;
        $leave->date_decisions = $decisions;

        if ($final && $leave->approvedDayCount() === 0.0) {
            throw ValidationException::withMessages(['date_status' => 'Approve at least one date or use Reject Request.']);
        }

        $difference = round($leave->creditDeduction() - $previousCredits, 3);
        $user = User::lockForUpdate()->findOrFail($leave->user_id);
        foreach (Leave::balanceColumnsFor($leave->leave_type) as $column) {
            if ($difference > 0 && $user->$column < $difference) {
                throw ValidationException::withMessages(['date_status' => 'Insufficient leave balance to approve the selected dates.']);
            }
            $user->$column -= $difference;
        }
        $user->save();
    }

    public function rejectAll(Leave $leave, ?Request $request = null): void
    {
        $dates = $leave->reviewDates();
        if (count($dates) <= 1) {
            return;
        }

        $reasons = $request?->validate([
            'date_reason' => 'sometimes|array',
            'date_reason.*' => 'nullable|string|max:2000',
        ])['date_reason'] ?? [];
        $decisions = [];
        foreach ($dates as $date) {
            $decisions[$date] = [
                'status' => 'disapproved',
                'reason' => array_key_exists($date, $reasons) ? $reasons[$date] : ($leave->date_decisions[$date]['reason'] ?? null),
            ];
        }
        $leave->requested_dates = $dates;
        $leave->date_decisions = $decisions;
    }
}
