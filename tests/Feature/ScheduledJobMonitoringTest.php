<?php

namespace Tests\Feature;

use App\Notifications\MonthlyLeaveCreditMissing;
use Carbon\Carbon;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\TestCase;

class ScheduledJobMonitoringTest extends TestCase
{
    use RefreshDatabase;

    public function test_scheduler_records_success_nonzero_exit_and_exception(): void
    {
        $task = app(Schedule::class)->command('coc:expire')->name('coc:expire');
        $task->exitCode = 0;
        event(new ScheduledTaskFinished($task, 0.1));
        $task->exitCode = 1;
        event(new ScheduledTaskFinished($task, 0.1));
        $task->exitCode = null;
        event(new ScheduledTaskFailed($task, new RuntimeException('Storage unavailable')));

        $this->assertDatabaseHas('scheduled_job_runs', ['job' => 'coc:expire', 'status' => 'succeeded', 'exit_code' => 0]);
        $this->assertDatabaseHas('scheduled_job_runs', ['job' => 'coc:expire', 'status' => 'failed', 'exit_code' => 1]);
        $this->assertDatabaseHas('scheduled_job_runs', ['job' => 'coc:expire', 'status' => 'failed', 'exit_code' => null]);
    }

    public function test_alerts_the_configured_owner_once_per_manila_month_after_day_one(): void
    {
        Notification::fake();
        config(['mail.system_owner_address' => 'owner@example.test']);
        $this->travelTo(Carbon::parse('2026-12-01 15:59:00', 'UTC'));
        $this->artisan('leave:check-monthly-credit')->assertSuccessful();
        Notification::assertNothingSent();

        $this->travelTo(Carbon::parse('2026-12-01 16:00:00', 'UTC'));
        $this->artisan('leave:check-monthly-credit')->assertSuccessful();
        $this->artisan('leave:check-monthly-credit')->assertSuccessful();
        Notification::assertSentOnDemand(MonthlyLeaveCreditMissing::class,
            fn ($notification, $channels, $recipient) => $recipient->routes['mail'] === 'owner@example.test'
                && $notification->period === '2026-12');
        Notification::assertCount(1);
    }

    public function test_successful_credit_command_suppresses_alert_even_with_no_employees(): void
    {
        Notification::fake();
        config(['mail.system_owner_address' => 'owner@example.test']);
        $this->travelTo(Carbon::parse('2026-12-01 00:00:00', 'Asia/Manila'));
        $this->artisan('leave:update-balance')->assertSuccessful();
        $this->travel(1)->day();
        $this->artisan('leave:check-monthly-credit')->assertSuccessful();
        Notification::assertNothingSent();
        $this->assertDatabaseHas('scheduled_job_runs', ['job' => 'leave:update-balance', 'status' => 'completed', 'period' => '2026-12']);
    }
}
