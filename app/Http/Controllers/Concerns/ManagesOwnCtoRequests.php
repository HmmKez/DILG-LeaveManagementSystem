<?php

namespace App\Http\Controllers\Concerns;

use App\Exceptions\LeaveActionException;
use App\Models\OvertimeRequest;
use App\Services\LeaveRequestService;
use App\Support\PrivateFiles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * "My CTO requests" actions on a person's OWN CTO requests, shared by the
 * Employee, HR, Admin and OvertimeRequest controllers. Authorizes against
 * OvertimeRequestPolicy and changes COC hours only through
 * LeaveRequestService (flaws S3, B2).
 */
trait ManagesOwnCtoRequests
{
    public function storeCTO(Request $request, LeaveRequestService $service): RedirectResponse
    {
        $validated = $request->validate([
            'inclusive_dates' => 'required|string',
            'cto_type' => 'nullable|in:none,halfday_morning,halfday_afternoon,wholeday',
            'signature' => $request->user()->signature_path
                ? 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120'
                : 'required|file|mimes:jpg,jpeg,png,pdf|max:5120',
        ]);
        $dates = explode(', ', $validated['inclusive_dates']);
        foreach ($dates as $date) {
            if (strtotime($date) === false) {
                return back()->withInput()->withErrors(['inclusive_dates' => 'Invalid date format detected']);
            }
        }

        $type = $validated['cto_type'] ?? null;
        $hoursPerDay = match ($type) {
            'halfday_morning', 'halfday_afternoon' => 4,
            'wholeday' => 8,
            default => 0,
        };
        $signature = $request->hasFile('signature') ? PrivateFiles::store($request->file('signature'), 'signatures') : null;
        try {
            $service->fileCto($request->user(), [
                'date_filed' => now(),
                'working_hours_applied' => count($dates) * $hoursPerDay,
                'signature' => $signature,
                'inclusive_dates' => $validated['inclusive_dates'],
                'admin_status' => 'pending',
                'hr_status' => 'pending',
                'cto_type' => $type,
            ]);
        } catch (LeaveActionException $e) {
            PrivateFiles::delete($signature);
            return back()->withInput()->withErrors(['cto_type' => $e->getMessage()]);
        }
        notify()->success('Overtime request submitted successfully! Pending admin review.');
        return back();
    }

    public function cancelCTO(OvertimeRequest $cto, LeaveRequestService $service): RedirectResponse
    {
        $this->authorize('cancel', $cto);

        return $this->runCtoAction(fn () => $service->cancelCto($cto), 'CTO request has been cancelled and balance restored.');
    }

    public function restoreCTO(OvertimeRequest $cto, LeaveRequestService $service): RedirectResponse
    {
        $this->authorize('restore', $cto);

        return $this->runCtoAction(fn () => $service->restoreCto($cto), 'CTO request has been restored and balance deducted.');
    }

    public function updateCTO(Request $request, OvertimeRequest $cto, LeaveRequestService $service): RedirectResponse
    {
        $this->authorize('update', $cto);

        $request->validate([
            'inclusive_dates' => 'required|string',
            'working_hours_applied' => 'required|integer|min:4|multiple_of:4',
        ]);

        return $this->runCtoAction(fn () => $service->updateCto($cto, [
            'inclusive_dates' => $request->inclusive_dates,
            'working_hours_applied' => (int) $request->working_hours_applied,
        ]), 'Overtime request updated successfully.');
    }

    /** "Delete" withdraws a pending CTO and returns its hours; the record is kept. */
    public function deleteCTO(OvertimeRequest $cto, LeaveRequestService $service): RedirectResponse
    {
        $this->authorize('delete', $cto);

        return $this->runCtoAction(fn () => $service->withdrawCto($cto), 'CTO request withdrawn and balance restored.');
    }

    protected function runCtoAction(callable $action, string $success): RedirectResponse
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
}
