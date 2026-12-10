<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Counts the days a leave request charges against the balance.
 * Same rules as filing: calendar days for maternity-type leave,
 * otherwise working days (weekends and holidays skipped).
 */
class LeaveDayCounter
{
    public const CALENDAR_DAY_TYPES = [
        'Maternity Leave',
        'Study Leave',
        'Rehabilitation Privilege',
        'Special Leave Benefits for Women Leave',
    ];

    public function __construct(private YearlyHolidayService $holidays)
    {
    }

    public function halfDay(string $leaveType, Carbon $start, Carbon $end): float
    {
        if ($leaveType === 'Special Privilege Leave') {
            throw ValidationException::withMessages(['half_day' => 'Special Privilege Leave uses whole days.']);
        }
        if (! $start->isSameDay($end)) {
            throw ValidationException::withMessages(['half_day' => 'Half-day leave must start and end on the same date.']);
        }
        if ($start->isWeekend() || $this->holidays->isHoliday($start)) {
            throw ValidationException::withMessages(['start_date' => 'Select a working day for half-day leave.']);
        }
        return 0.5;
    }

    /** @return int|null null when the range contains only weekends/holidays */
    public function count(string $leaveType, Carbon $start, Carbon $end): ?int
    {
        if (in_array($leaveType, self::CALENDAR_DAY_TYPES, true)) {
            return (int) $start->diffInDays($end) + 1;
        }

        $holidayDates = $this->holidays->getHolidaysBetweenDates($start, $end);
        $days = 0;

        for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
            if (! $day->isWeekend() && ! in_array($day->format('Y-m-d'), $holidayDates, true)) {
                $days++;
            }
        }

        return $days > 0 ? $days : null;
    }
}
