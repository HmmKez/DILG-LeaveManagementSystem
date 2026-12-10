<?php

namespace Tests\Feature\Balances;

use App\Models\Leave;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class MonthlyLeaveCreditTest extends TestCase
{
    use RefreshDatabase;

    public function test_job_uses_approved_unpaid_time_from_the_previous_month(): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 00:05:00', 'Asia/Manila'));
        $employee = User::factory()->withBalances()->create();
        $this->record($employee, '2026-11-09', '2026-11-20', 10);
        $this->record($employee, '2026-11-26', '2026-11-26', 1, ['status' => 'pending']);
        $this->record($employee, '2026-12-01', '2026-12-01', 1);
        $this->artisan('leave:update-balance')->assertSuccessful();
        $this->artisan('leave:update-balance')->assertSuccessful();
        $this->assertSame(10.833, (float) $employee->refresh()->vacation_leave_balance);
        $this->assertSame(10.833, (float) $employee->sick_leave_balance);
        $this->assertDatabaseCount('leave_ledger', 2);
        $this->assertDatabaseHas('leave_ledger', ['user_id' => $employee->id, 'period' => '2026-12',
            'reason' => 'Table III credit for 2026-11 (10.000 approved unpaid days)', 'amount' => 0.833]);
    }

    public function test_hr_approval_assigns_paid_days_first_when_leave_spans_months(): void
    {
        Mail::fake();
        Notification::fake();
        $this->travelTo(Carbon::parse('2026-11-25 09:00:00', 'Asia/Manila'));
        $employee = User::factory()->withBalances()->create(['vacation_leave_balance' => 0]);
        $hr = User::factory()->hr()->create();
        $leave = $this->record($employee, '2026-11-27', '2026-12-02', 0, ['status' => 'pending', 'days_applied' => 4, 'leave_type' => 'Solo Parent Leave']);
        $this->actingAs($hr)->post(route('leave.review', $leave), [
            'status' => 'Approved', 'approved_days_with_pay' => 1.5, 'approved_days_without_pay' => 2.5,
        ])->assertSessionHasNoErrors();
        $this->assertSame('approved', $leave->refresh()->status);
        $this->assertEquals(['2026-11' => 0.5, '2026-12' => 2], $leave->approved_unpaid_days_by_month);

        $this->travelTo(Carbon::parse('2026-12-01 00:05:00', 'Asia/Manila'));
        $this->artisan('leave:update-balance')->assertSuccessful();
        $this->assertSame(1.229, (float) $employee->refresh()->vacation_leave_balance);
        $this->travelTo(Carbon::parse('2027-01-01 00:05:00', 'Asia/Manila'));
        $this->artisan('leave:update-balance')->assertSuccessful();
        $this->assertSame(2.396, (float) $employee->refresh()->vacation_leave_balance);
    }

    public function test_zero_credit_still_records_completion_and_prevents_reposting(): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 00:05:00', 'Asia/Manila'));
        $employee = User::factory()->withBalances()->create(['vacation_leave_balance' => 0]);
        $leave = $this->record($employee, '2026-11-01', '2026-11-30', 30);
        $this->artisan('leave:update-balance')->assertSuccessful();
        $this->assertDatabaseHas('leave_ledger', ['user_id' => $employee->id, 'period' => '2026-12', 'entry_type' => 'CREDIT', 'amount' => 0]);
        $this->assertDatabaseHas('scheduled_job_runs', ['job' => 'leave:update-balance', 'status' => 'completed', 'period' => '2026-12']);
        $leave->update(['approved_days_without_pay' => 29]);
        $this->artisan('leave:update-balance')->assertSuccessful();
        $this->assertSame(0.0, (float) $employee->refresh()->vacation_leave_balance);
        $this->assertSame(10.0, (float) $employee->sick_leave_balance);
        $this->assertDatabaseCount('leave_ledger', 2);
    }

    private function record(User $employee, string $start, string $end, float $unpaid, array $attributes = []): Leave
    {
        return Leave::factory()->for($employee)->create(array_replace([
            'leave_type' => 'Study Leave', 'status' => 'approved', 'start_date' => $start, 'end_date' => $end,
            'approved_days_without_pay' => $unpaid,
        ], $attributes));
    }
}
