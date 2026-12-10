<?php

namespace Tests\Feature\Balances;

use App\Models\Leave;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Support\LeaveTestHelpers;
use Tests\TestCase;

class MandatoryLeaveTest extends TestCase
{
    use RefreshDatabase, LeaveTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLeaveTests();
        Notification::fake();
        Mail::fake();
    }

    public function test_december_filing_charges_the_january_allowance_when_approved(): void
    {
        $user = $this->employee(['mandatory_leave_balance' => 2]);
        $hr = User::factory()->hr()->create();
        $this->artisan('ledger:opening-balances')->assertSuccessful();
        $leave = $this->fileMandatory($user, '2026-12-18', '2026-12-21');
        $this->assertEquals(2, $leave->days_applied);
        $this->assertSame(2.0, $this->balance($user, 'mandatory_leave_balance'));
        $this->assertSame(10.0, $this->balance($user));
        $this->travelTo(\Carbon\Carbon::parse('2026-12-31 16:01:00', 'UTC'));
        $this->approveAs($hr, $leave);
        $this->approveAs($hr, $leave);
        $this->assertSame('approved', $leave->refresh()->status);
        $this->assertEquals(2027, $leave->mandatory_approval_year);
        $this->assertSame(3.0, $this->balance($user, 'mandatory_leave_balance'));
        $this->assertSame(10.0, $this->balance($user));
        $this->assertDatabaseHas('leave_ledger', ['source_id' => $leave->id, 'leave_type' => 'Mandatory Leave', 'entry_type' => 'DEBIT', 'allowance_year' => 2027, 'amount' => -2]);
        $this->artisan('leave:reset-yearly')->assertSuccessful();
        $this->assertSame(3.0, $this->balance($user, 'mandatory_leave_balance'));
        $this->actingAs($user)->post(route('employee.leave_cancel', $leave))->assertSessionHasNoErrors();
        $this->assertSame(5.0, $this->balance($user, 'mandatory_leave_balance'));
        $this->artisan('ledger:verify')->assertSuccessful();
    }

    public function test_cancelling_a_december_approval_in_january_records_a_closed_year_refund(): void
    {
        $user = $this->employee();
        $hr = User::factory()->hr()->create();
        $this->artisan('ledger:opening-balances')->assertSuccessful();
        $leave = $this->fileMandatory($user, '2026-12-14', '2026-12-15');
        $this->approveAs($hr, $leave);
        $this->assertSame(3.0, $this->balance($user, 'mandatory_leave_balance'));
        $this->travelTo(\Carbon\Carbon::parse('2027-01-04 09:00:00', 'Asia/Manila'));
        $this->artisan('leave:reset-yearly')->assertSuccessful();
        $this->actingAs($user)->post(route('employee.leave_cancel', $leave))->assertSessionHasNoErrors();
        $this->post(route('employee.leave_cancel', $leave))->assertSessionHas('error');
        $this->assertDatabaseHas('leave_ledger', ['source_id' => $leave->id, 'leave_type' => 'Mandatory Leave', 'entry_type' => 'RELEASE', 'allowance_year' => 2026, 'affects_balance' => false, 'amount' => 2]);
        $this->assertSame(5.0, $this->balance($user, 'mandatory_leave_balance'));
        $this->post(route('employee.leave_restore', $leave))->assertSessionHasNoErrors();
        $this->assertEquals(2026, $leave->refresh()->mandatory_approval_year);
        $this->assertSame(5.0, $this->balance($user, 'mandatory_leave_balance'));
        $this->assertSame(10.0, $this->balance($user));
        $this->artisan('ledger:verify')->assertSuccessful();
    }

    public function test_approval_checks_remaining_days_and_pending_cancellation_does_not_refund(): void
    {
        $user = $this->employee(['mandatory_leave_balance' => 1]);
        $hr = User::factory()->hr()->create();
        $leave = $this->fileMandatory($user, '2026-12-14', '2026-12-15');
        $this->approveAs($hr, $leave);
        $this->assertSame('pending', $leave->refresh()->status);
        $this->assertNull($leave->mandatory_approval_year);
        $this->actingAs($user)->post(route('employee.leave_cancel', $leave))->assertSessionHasNoErrors();
        $this->assertSame(1.0, $this->balance($user, 'mandatory_leave_balance'));
        $this->assertSame(10.0, $this->balance($user));
        $this->assertDatabaseMissing('leave_ledger', ['source_id' => $leave->id, 'leave_type' => 'Mandatory Leave']);
    }

    private function fileMandatory(User $user, string $start, string $end): Leave
    {
        $this->actingAs($user)->post(route('request.leave'), [
            'leave_type' => 'Mandatory Leave', 'start_date' => $start, 'end_date' => $end,
            'commutation' => 0, 'days_applied' => 2, 'signature' => UploadedFile::fake()->image('signature.png'),
        ])->assertSessionHasNoErrors();
        return $user->leaves()->latest('id')->firstOrFail();
    }

    private function approveAs(User $hr, Leave $leave): void
    {
        $this->actingAs($hr)->post(route('leave.review', $leave), [
            'status' => 'Approved', 'approved_days_with_pay' => $leave->days_applied, 'approved_days_without_pay' => 0,
        ])->assertRedirect(route('hr.requests'));
    }
}
