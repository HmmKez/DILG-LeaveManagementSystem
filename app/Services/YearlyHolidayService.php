<?php
namespace App\Services;

use App\Models\YearlyHoliday;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

class YearlyHolidayService
{
    public function getHolidaysBetweenDates(Carbon $startDate, Carbon $endDate): array
    {
        $start = $startDate->toDateString();
        $end = $endDate->toDateString();
        $holidays = Cache::remember(YearlyHoliday::CACHE_KEY, now()->addWeek(), fn () =>
            YearlyHoliday::get(['date', 'repeats_annually']));
        $dates = [];

        foreach ($holidays as $holiday) {
            if (! $holiday->repeats_annually) {
                $date = $holiday->date->toDateString();
                if ($date >= $start && $date <= $end) {
                    $dates[] = $date;
                }
                continue;
            }

            $month = $holiday->date->month;
            $day = $holiday->date->day;
            for ($year = $startDate->year; $year <= $endDate->year; $year++) {
                if (checkdate($month, $day, $year)) {
                    $date = sprintf('%04d-%02d-%02d', $year, $month, $day);
                    if ($date >= $start && $date <= $end) {
                        $dates[] = $date;
                    }
                }
            }
        }

        return array_values(array_unique($dates));
    }

    public function isHoliday(Carbon $date): bool
    {
        return $this->getHolidaysBetweenDates($date, $date) !== [];
    }
}
