<?php

namespace Tests\Feature\Balances;

use App\Models\Leave;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Support\LeaveTestHelpers;
use Tests\TestCase;

/** Tasks 1.4 (B1), 1.6 (B5), 1.7 (B4): days come back exactly once, to the owner. */
class LeaveRefundTest extends TestCase
{
    use RefreshDatabase, LeaveTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLeaveTests();
        Notification::fake();
        Mail::fake();
    }

    // ---- 1.4 Cancel

    public function test_file_cancel_cancel_again_returns_to_the_starting_balance(): void
    {
        $user = $this->employee();
        $leave = $this->fileVacationLeave($user, 2);
        $this->assertSame(8.0, $this->balance($user));

        $this->actingAs($user)->post(route('employee.leave_cancel', $leave->id));
        $this->assertSame(10.0, $this->balance($user));
        $this->assertSame('cancelled', $leave->fresh()->status);

        $this->actingAs($user)->post(route('employee.leave_cancel', $leave->id));
        $this->assertSame(10.0, $this->balance($user), 'second cancel must not refund again');
    }

    public function test_cancelling_a_rejected_leave_refunds_nothing(): void
    {
        $user = $this->employee();
        $leave = $this->heldLeave($user, 'Sick Leave', 3, ['status' => 'rejected', 'hr_status' => 'rejected']);
        $user->update(['sick_leave_balance' => 10]); // rejection already refunded

        $this->actingAs($user)->post(route('employee.leave_cancel', $leave->id));

        $this->assertSame(10.0, $this->balance($user, 'sick_leave_balance'));
        $this->assertSame('rejected', $leave->fresh()->status);
    }

    public function test_cancel_reverses_a_legacy_mandatory_leave_hold(): void
    {
        $user = $this->employee();
        $leave = $this->heldLeave($user, 'Mandatory Leave', 2, ['mandatory_legacy_hold_year' => now('Asia/Manila')->year]);

        $this->actingAs($user)->post(route('employee.leave_cancel', $leave->id));

        $this->assertSame(10.0, $this->balance($user, 'vacation_leave_balance'));
        $this->assertSame(5.0, $this->balance($user, 'mandatory_leave_balance'));
    }

    public function test_cancel_does_not_credit_types_that_were_never_deducted(): void
    {
        $user = $this->employee(['maternity_leave' => 105]);
        $leave = Leave::factory()->for($user)->create(['leave_type' => 'Maternity Leave', 'days_applied' => 105]);

        $this->actingAs($user)->post(route('employee.leave_cancel', $leave->id));

        $this->assertSame(105.0, $this->balance($user, 'maternity_leave'));
    }

    public function test_cancel_then_restore_takes_the_days_once(): void
    {
        $user = $this->employee();
        $leave = $this->fileVacationLeave($user, 2);

        $this->actingAs($user)->post(route('employee.leave_cancel', $leave->id));
        $this->actingAs($user)->post(route('employee.leave_restore', $leave->id));
        $this->actingAs($user)->post(route('employee.leave_restore', $leave->id));

        $this->assertSame(8.0, $this->balance($user));
        $this->assertSame('pending', $leave->fresh()->status);
    }

    public function test_restore_is_refused_without_enough_balance(): void
    {
        $user = $this->employee();
        $leave = Leave::factory()->for($user)->create(['status' => 'cancelled', 'days_applied' => 2]);
        $user->update(['vacation_leave_balance' => 1]);

        $this->actingAs($user)->post(route('employee.leave_restore', $leave->id));

        $this->assertSame(1.0, $this->balance($user));
        $this->assertSame('cancelled', $leave->fresh()->status);
    }

    // ---- 1.6 Supervisor rejection

    public function test_supervisor_rejection_refunds_once_and_uses_lowercase_status(): void
    {
        $user = $this->employee();
        $supervisor = User::factory()->supervisor()->create();
        $leave = $this->heldLeave($user, 'Vacation Leave', 3, [
            'status' => 'approved', 'admin_status' => 'approved', 'hr_status' => 'approved', 'supervisor_status' => 'approved',
        ]);
        $this->assertSame(7.0, $this->balance($user));

        $this->actingAs($supervisor)->post(route('supervisor.reject', $leave), ['disapproval_reason' => 'Coverage']);
        $this->actingAs($supervisor)->post(route('supervisor.reject', $leave), ['disapproval_reason' => 'Coverage']);

        $this->assertSame(10.0, $this->balance($user));
        $leave->refresh();
        $this->assertSame('rejected', $leave->status);
        $this->assertSame('rejected', $leave->supervisor_status);
    }

    public function test_admin_rejection_refunds_once(): void
    {
        $user = $this->employee();
        $admin = User::factory()->admin()->create();
        $leave = $this->heldLeave($user, 'Sick Leave', 2);

        $this->actingAs($admin)->post(route('leave.admin-review', $leave), ['admin_status' => 'Rejected']);
        $this->actingAs($admin)->post(route('leave.admin-review', $leave), ['admin_status' => 'Rejected']);

        $this->assertSame(10.0, $this->balance($user, 'sick_leave_balance'));
        $this->assertSame('rejected', $leave->fresh()->status);
    }

    public function test_hr_rejection_refunds_once(): void
    {
        $user = $this->employee();
        $hr = User::factory()->hr()->create();
        $leave = $this->heldLeave($user, 'Wellness Leave', 2);

        $this->actingAs($hr)->post(route('leave.review', $leave->id), ['status' => 'Rejected']);
        $this->actingAs($hr)->post(route('leave.review', $leave->id), ['status' => 'Rejected']);

        $this->assertSame(5.0, $this->balance($user, 'wellness_leave_balance'));
    }

    public function test_hr_cannot_approve_a_cancelled_leave(): void
    {
        $user = $this->employee();
        $hr = User::factory()->hr()->create();
        $leave = Leave::factory()->for($user)->create(['status' => 'cancelled']);

        $this->actingAs($hr)->post(route('leave.review', $leave->id), ['status' => 'Approved']);

        $this->assertSame('cancelled', $leave->fresh()->status);
    }

    // ---- 1.7 Delete becomes withdraw

    public function test_withdrawing_a_pending_three_day_leave_restores_three_days_and_keeps_the_record(): void
    {
        $user = $this->employee();
        $leave = $this->fileVacationLeave($user, 3);
        $this->assertSame(7.0, $this->balance($user));

        $this->actingAs($user)->delete(route('employee.leave_delete', $leave->id));
        $this->actingAs($user)->delete(route('employee.leave_delete', $leave->id));

        $this->assertSame(10.0, $this->balance($user));
        $this->assertSame('cancelled', $leave->fresh()->status);
    }

    public function test_deleting_an_approved_leave_is_refused(): void
    {
        $user = $this->employee();
        $leave = $this->heldLeave($user, 'Vacation Leave', 2, [
            'status' => 'approved', 'admin_status' => 'approved', 'hr_status' => 'approved', 'supervisor_status' => 'approved',
        ]);

        $this->actingAs($user)
            ->delete(route('employee.leave_delete', $leave->id))
            ->assertForbidden();

        $this->assertNotNull($leave->fresh());
        $this->assertSame('approved', $leave->fresh()->status);
        $this->assertSame(8.0, $this->balance($user));
    }
}
