<?php

namespace Tests\Feature;

use App\Models\YearlyHoliday;
use App\Services\LeaveDayCounter;
use App\Services\YearlyHolidayService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class YearlyHolidayTest extends TestCase
{
    use RefreshDatabase;

    public function test_repeating_holidays_match_across_months_and_years_after_each_edit(): void
    {
        $service = app(YearlyHolidayService::class);
        $start = Carbon::parse('2026-12-25');
        $end = Carbon::parse('2027-01-02');
        $this->assertSame([], $service->getHolidaysBetweenDates($start, $end));

        $holiday = YearlyHoliday::create(['name' => 'New Year', 'date' => '2025-01-01', 'type' => 'Regular', 'repeats_annually' => true]);
        $this->assertSame(['2027-01-01'], $service->getHolidaysBetweenDates($start, $end));
        $holiday->update(['date' => '2025-12-30']);
        $this->assertSame(['2026-12-30'], $service->getHolidaysBetweenDates($start, $end));
        $holiday->delete();
        $this->assertSame([], $service->getHolidaysBetweenDates($start, $end));
    }

    public function test_leap_day_holiday_does_not_roll_into_march(): void
    {
        YearlyHoliday::create(['name' => 'Leap Day', 'date' => '2024-02-29', 'type' => 'Regular', 'repeats_annually' => true]);
        $service = app(YearlyHolidayService::class);
        $this->assertSame([], $service->getHolidaysBetweenDates(Carbon::parse('2027-02-28'), Carbon::parse('2027-03-01')));
        $this->assertTrue($service->isHoliday(Carbon::parse('2028-02-29')));
    }

    public function test_leave_day_counter_applies_recurring_holidays_at_a_month_boundary(): void
    {
        YearlyHoliday::create(['name' => 'April holiday', 'date' => '2025-04-30', 'type' => 'Regular', 'repeats_annually' => true]);
        YearlyHoliday::create(['name' => 'May holiday', 'date' => '2025-05-01', 'type' => 'Regular', 'repeats_annually' => true]);
        $counter = app(LeaveDayCounter::class);
        $this->assertSame(1, $counter->count('Vacation Leave', Carbon::parse('2026-04-29'), Carbon::parse('2026-05-03')));
    }
}
