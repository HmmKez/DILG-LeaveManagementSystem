<?php

namespace App\Http\Controllers\Concerns;

use App\Exceptions\LeaveActionException;
use App\Models\Leave;
use App\Services\LeaveDayCounter;
use App\Services\LeaveRequestService;
use App\Support\PrivateFiles;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * "My requests" actions on a person's OWN leave requests, shared by the
 * Employee, HR and Admin controllers (each role files its own leave).
 *
 * Every action authorizes against LeavePolicy (flaw S3) and changes balances
 * only through LeaveRequestService (flaws B1, B3, B4).
 *
 * The using controller provides viewPrefix(): 'employee', 'hr' or 'admin'.
 */
trait ManagesOwnLeaveRequests
{
    abstract protected function viewPrefix(): string;

    public function editLeave(Leave $leave)
    {
        $this->authorize('update', $leave);

        return view($this->viewPrefix().'.edit', compact('leave'));
    }

    public function updateLeave(Request $request, Leave $leave, LeaveDayCounter $counter, LeaveRequestService $service): RedirectResponse
    {
        $this->authorize('update', $leave);

        $request->validate(array_merge([
            'leave_type' => 'required|string',
            'start_date' => ['required', 'date', $this->advanceFilingRule($request)],
            'end_date' => 'required|date|after_or_equal:start_date',
            'half_day' => 'sometimes|boolean',
            'reason' => 'nullable|string',
            'leave_files.*' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:2048',
            'commutation' => 'required|boolean',
            'leave_details' => 'nullable|array',
            'abroad_details' => 'nullable|string',
        ], $this->leaveTypeRules($request->leave_type)));

        // Days are counted on the server with the same rules as filing
        // (the old edit counted calendar days, including weekends).
        $start = Carbon::parse($request->start_date);
        $end = Carbon::parse($request->end_date);
        $halfDay = $request->boolean('half_day', (float) $leave->days_applied === 0.5);
        $days = $halfDay
            ? $counter->halfDay($request->leave_type, $start, $end)
            : $counter->count($request->leave_type, $start, $end);

        if ($days === null) {
            return back()->withInput()->withErrors([
                'start_date' => 'Your selected dates only include weekends/holidays which are not counted for this leave type.',
            ]);
        }

        // Keep existing attachments and add any new ones (edits used to drop them).
        $files = $leave->attachmentPaths();
        foreach ((array) $request->file('leave_files', []) as $file) {
            $files[] = PrivateFiles::store($file, 'leave_files');
        }

        $details = $this->leaveDetailsFrom($request);

        try {
            $service->update($leave, [
                'leave_type' => $request->leave_type,
                'leave_details' => $details ? json_encode($details) : $leave->leave_details,
                'start_date' => $request->start_date,
                'end_date' => $request->end_date,
                'days_applied' => $days,
                'commutation' => $request->commutation,
                'reason' => $request->reason,
                'leave_files' => json_encode($files),
            ]);
        } catch (LeaveActionException $e) {
            return back()->withInput()->withErrors(['end_date' => $e->getMessage()]);
        }

        notify()->success('Leave request updated successfully!');

        return back()->with('success', 'Leave request updated successfully.');
    }

    public function cancel(Leave $leave, LeaveRequestService $service): RedirectResponse
    {
        $this->authorize('cancel', $leave);

        return $this->runLeaveAction(fn () => $service->cancel($leave), $leave->leave_type === 'Mandatory Leave' ? 'Mandatory Leave request cancelled.' : 'Leave request has been cancelled and balance restored.');
    }

    public function restore(Leave $leave, LeaveRequestService $service): RedirectResponse
    {
        $this->authorize('restore', $leave);

        return $this->runLeaveAction(fn () => $service->restore($leave), $leave->leave_type === 'Mandatory Leave' ? 'Mandatory Leave request restored.' : 'Leave request has been restored and balance deducted.');
    }

    /** "Delete" withdraws a pending request and returns its days; the record is kept. */
    public function deleteLeave(Leave $leave, LeaveRequestService $service): RedirectResponse
    {
        $this->authorize('delete', $leave);

        return $this->runLeaveAction(fn () => $service->withdraw($leave), $leave->leave_type === 'Mandatory Leave' ? 'Mandatory Leave request withdrawn.' : 'Leave request withdrawn and balance restored.');
    }

    protected function runLeaveAction(callable $action, string $success): RedirectResponse
    {
        try {
            $action();
        } catch (LeaveActionException $e) {
            notify()->warning($e->getMessage());

            return back()->with('error', $e->getMessage());
        }

        notify()->success($success);

        return back()->with('success', $success);
    }

    private function advanceFilingRule(Request $request): \Closure
    {
        $advanceDays = [
            'Vacation Leave' => 5,
            'Special Privilege Leave' => 7,
            'Solo Parent Leave' => 5,
            'Special Leave Benefits for Women Leave' => 5,
        ];

        return function ($attribute, $value, $fail) use ($request, $advanceDays) {
            $required = $advanceDays[$request->leave_type] ?? 0;

            if ($required > 0 && Carbon::parse($value)->lt(now()->addDays($required))) {
                $fail("You must request {$request->leave_type} at least {$required} days in advance.");
            }
        };
    }

    private function leaveTypeRules(?string $type): array
    {
        return match ($type) {
            'Vacation Leave', 'Special Privilege Leave' => [
                'within_philippines' => 'required_without:abroad_details|string|nullable',
                'abroad_details' => 'required_without:within_philippines|string|nullable',
            ],
            'Sick Leave' => [
                'in_hospital_details' => 'required_without:out_patient_details|string|nullable',
                'out_patient_details' => 'required_without:in_hospital_details|string|nullable',
            ],
            'Study Leave' => [
                'completion_masters' => 'required_without:bar_review|boolean|nullable',
                'bar_review' => 'required_without:completion_masters|boolean|nullable',
            ],
            'Other Purposes' => [
                'monetization' => 'required_without:terminal_leave|boolean|nullable',
                'terminal_leave' => 'required_without:monetization|boolean|nullable',
            ],
            'Others' => ['others_details' => 'required|string|nullable'],
            default => [],
        };
    }

    /** Same detail fields as filing builds; empty when the form sent none. */
    private function leaveDetailsFrom(Request $request): array
    {
        $details = [];

        if ($request->filled('within_philippines')) {
            $details['Within the Philippines'] = $request->within_philippines;
        }
        if ($request->filled('abroad_details')) {
            $details['Abroad'] = $request->abroad_details;
        }
        if ($request->filled('in_hospital_details')) {
            $details['In Hospital'] = $request->in_hospital_details;
        }
        if ($request->filled('out_patient_details')) {
            $details['Out Patient'] = $request->out_patient_details;
        }
        if ($request->boolean('completion_masters')) {
            $details[] = "Completion of Master's Degree";
        }
        if ($request->boolean('bar_review')) {
            $details[] = 'BAR Review';
        }
        if ($request->boolean('monetization')) {
            $details[] = 'Monetization of Leave Credits';
        }
        if ($request->boolean('terminal_leave')) {
            $details[] = 'Terminal Leave';
        }
        if ($request->filled('others_details')) {
            $details[] = 'Other Details';
            $details[] = $request->others_details;
        }

        return $details;
    }
}
