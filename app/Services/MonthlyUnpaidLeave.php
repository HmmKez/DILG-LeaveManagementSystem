<?php

namespace App\Services;

use App\Exceptions\LeaveActionException;
use App\Models\Leave;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

class MonthlyUnpaidLeave
{
    public function __construct(private LeaveDayCounter $calendar)
    {
    }

    public function daysFor(User $employee, Carbon $month): float
    {
        $period = $month->format('Y-m');
        $total = 0.0;
        $requests = $employee->leaves()->where('status', 'approved')->where('approved_days_without_pay', '>', 0)
            ->where('start_date', '<=', $month->copy()->endOfMonth()->toDateString())
            ->where('end_date', '>=', $month->copy()->startOfMonth()->toDateString())->get();
        foreach ($requests as $leave) {
            $unpaidDays = (float) $leave->approved_days_without_pay;
            if ($leave->approved_unpaid_days_by_month !== null) {
                $total += (float) ($leave->approved_unpaid_days_by_month[$period] ?? 0);
                continue;
            }
            if (substr($leave->start_date, 0, 7) === substr($leave->end_date, 0, 7)) {
                $total += $unpaidDays;
                continue;
            }
            $capacity = $this->daysByMonth($leave);
            $allocation = $this->allocatePaidFirst($unpaidDays, $leave->approved_days_with_pay, $capacity);
            if ($allocation === null) {
                throw new LeaveActionException("Leave request #{$leave->id} has more approved days than the date range can hold. Check the paid and unpaid totals.");
            }
            $total += (float) ($allocation[$period] ?? 0);
        }

        return round($total, 3);
    }

    /** @return array<string, int> Maximum chargeable days in each month */
    private function daysByMonth(Leave $leave): array
    {
        $start = Carbon::parse($leave->start_date)->startOfDay();
        $end = Carbon::parse($leave->end_date)->startOfDay();
        $result = [];
        for ($month = $start->copy()->startOfMonth(); $month->lte($end); $month->addMonth()) {
            $result[$month->format('Y-m')] = $this->calendar->count(
                $leave->leave_type, $start->max($month), $end->min($month->copy()->endOfMonth()->startOfDay()),
            ) ?? 0;
        }

        return $result;
    }

    public function approvalAllocation(Leave $leave, float $unpaidDays, ?float $paidDays): ?array
    {
        if ((float) $leave->days_applied === 0.5 && round($unpaidDays + ($paidDays ?? 0), 3) > 0.5) {
            throw ValidationException::withMessages(['approved_days_without_pay' => 'The approved paid and unpaid days together cannot exceed half a day for this request.']);
        }
        if ($unpaidDays === 0.0 || substr($leave->start_date, 0, 7) === substr($leave->end_date, 0, 7)) {
            return null;
        }

        $allocation = $this->allocatePaidFirst($unpaidDays, $paidDays, $this->daysByMonth($leave));
        if ($allocation === null) {
            throw ValidationException::withMessages(['approved_days_without_pay' => 'The approved paid and unpaid days exceed the days covered by the request.']);
        }

        return $allocation;
    }

    private function allocatePaidFirst(float $unpaidDays, ?float $paidDays, array $capacity): ?array
    {
        // If an old record has only an unpaid total, take its unpaid portion from the end.
        $paidDays ??= max(0.0, array_sum($capacity) - $unpaidDays);
        if ($paidDays < 0 || round($paidDays + $unpaidDays, 3) > array_sum($capacity)) {
            return null;
        }

        $allocation = [];
        foreach ($capacity as $month => $days) {
            $paid = min($days, $paidDays);
            $unpaid = min($days - $paid, $unpaidDays);
            $allocation[$month] = round($unpaid, 3);
            $paidDays = round($paidDays - $paid, 3);
            $unpaidDays = round($unpaidDays - $unpaid, 3);
        }

        return $allocation;
    }
}
