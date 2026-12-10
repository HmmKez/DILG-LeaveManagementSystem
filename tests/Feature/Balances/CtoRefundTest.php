<?php

namespace Tests\Feature\Balances;

use App\Models\CocLog;
use App\Models\OvertimeRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Support\LeaveTestHelpers;
use Tests\TestCase;

/** Task 1.5 / flaw B2 and the CTO side of B1, B4, B5. */
class CtoRefundTest extends TestCase
{
    use RefreshDatabase, LeaveTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLeaveTests();
        Notification::fake();
        Mail::fake();
    }

    public function test_filing_and_cancelling_cto_tracks_fractional_coc_consumption_in_the_ledger(): void
    {
        $user = $this->employee(['overtime_balance' => 10, 'signature_path' => 'signatures/existing.png']);
        $first = CocLog::factory()->for($user)->create(['coc_earned' => 3.5, 'expires_at' => now()->addMonth()]);
        CocLog::factory()->for($user)->create(['coc_earned' => 6.5, 'expires_at' => now()->addMonths(2)]);
        $this->actingAs($user)->post(route('overtime_request.store'), [
            'inclusive_dates' => '2026-12-21', 'cto_type' => 'wholeday',
        ])->assertSessionHasNoErrors();
        $cto = $user->overtimeRequests()->sole();
        $this->assertEquals(3.5, $first->refresh()->consumed);
        $this->assertDatabaseHas('cto_coc_allocations', ['overtime_request_id' => $cto->id, 'coc_log_id' => $first->id, 'hours' => 3.5]);
        $this->assertSame(2.0, $this->balance($user, 'overtime_balance'));
        $this->assertDatabaseHas('leave_ledger', ['source_id' => $cto->id, 'leave_type' => 'CTO', 'entry_type' => 'HOLD', 'amount' => -8]);

        $this->post(route('employee.cto_cancel', $cto))->assertSessionHasNoErrors();
        $this->assertSame(10.0, $this->balance($user, 'overtime_balance'));
        $this->assertDatabaseHas('leave_ledger', ['source_id' => $cto->id, 'leave_type' => 'CTO', 'entry_type' => 'RELEASE', 'amount' => 8]);
    }

    public function test_cancelling_one_cto_does_not_return_another_requests_coc(): void
    {
        $user = $this->employee(['overtime_balance' => 16, 'signature_path' => 'signatures/existing.png']);
        $first = CocLog::factory()->for($user)->create(['coc_earned' => 8, 'expires_at' => now()->addMonth()]);
        $second = CocLog::factory()->for($user)->create(['coc_earned' => 8, 'expires_at' => now()->addMonths(2)]);
        $this->actingAs($user);
        foreach (['2026-12-21', '2026-12-22'] as $date) {
            $this->post(route('overtime_request.store'), ['inclusive_dates' => $date, 'cto_type' => 'wholeday'])->assertSessionHasNoErrors();
        }
        $request = $user->overtimeRequests()->oldest('id')->firstOrFail();
        $first->creator->delete();
        $this->assertNull($first->fresh()->created_by);
        $this->post(route('employee.cto_cancel', $request))->assertSessionHasNoErrors();
        $this->assertEquals(8, $first->fresh()->coc_earned);
        $this->assertEquals(0, $second->fresh()->coc_earned);
        $this->assertEquals(8, $second->fresh()->consumed);
    }

    public function test_expired_allocations_are_released_without_restoring_spendable_hours(): void
    {
        $user = $this->employee(['overtime_balance' => 10, 'signature_path' => 'signatures/existing.png']);
        $overdue = CocLog::factory()->for($user)->create(['coc_earned' => 6, 'expires_at' => now()->addDay()]);
        $active = CocLog::factory()->for($user)->create(['coc_earned' => 4, 'expires_at' => now()->addMonth()]);
        $this->actingAs($user)->post(route('overtime_request.store'), [
            'inclusive_dates' => '2026-12-21', 'cto_type' => 'wholeday',
        ])->assertSessionHasNoErrors();
        $request = $user->overtimeRequests()->sole();
        $this->travel(2)->days();
        $this->post(route('employee.cto_cancel', $request))->assertSessionHasNoErrors();
        $this->assertEquals(0, $overdue->fresh()->coc_earned);
        $this->assertEquals(0, $overdue->fresh()->consumed);
        $this->assertEquals(4, $active->fresh()->coc_earned);
        $this->assertSame(4.0, $this->balance($user, 'overtime_balance'));
        $this->assertDatabaseHas('leave_ledger', ['source_id' => $request->id, 'entry_type' => 'EXPIRE', 'amount' => -6]);
        $this->artisan('coc:expire')->assertSuccessful();
        $this->assertSame(4.0, $this->balance($user, 'overtime_balance'));
    }

    public function test_cancelling_an_approved_eight_hour_cto_adds_exactly_eight_hours(): void
    {
        $user = $this->employee();
        $cto = $this->heldCto($user, 8, [
            'status' => 'approved',
            'admin_status' => 'Ready for Review',
            'hr_status' => 'approved',
            'supervisor_status' => 'approved',
        ]);

        $this->actingAs($user)->post(route('employee.cto_cancel', $cto->id));

        $this->assertSame(8.0, $this->balance($user, 'overtime_balance'));
        $this->assertSame('cancelled', $cto->fresh()->status);

        $log = CocLog::where('user_id', $user->id)->firstOrFail();
        $this->assertEquals(8, $log->coc_earned);
        $this->assertEquals(0, $log->consumed);
    }

    public function test_cancelling_twice_refunds_once(): void
    {
        $user = $this->employee();
        $cto = $this->heldCto($user, 8);

        $this->actingAs($user)->post(route('employee.cto_cancel', $cto->id));
        $this->actingAs($user)->post(route('employee.cto_cancel', $cto->id));

        $this->assertSame(8.0, $this->balance($user, 'overtime_balance'));
    }

    public function test_cancel_then_restore_takes_the_hours_once(): void
    {
        $user = $this->employee();
        $cto = $this->heldCto($user, 8);

        $this->actingAs($user)->post(route('employee.cto_cancel', $cto->id));
        $this->actingAs($user)->post(route('employee.cto_restore', $cto->id));
        $this->actingAs($user)->post(route('employee.cto_restore', $cto->id));

        $this->assertSame(0.0, $this->balance($user, 'overtime_balance'));
        $this->assertSame('pending', $cto->fresh()->status);
    }

    public function test_cancelling_an_admin_rejected_cto_refunds_nothing_more(): void
    {
        $user = $this->employee();
        $admin = User::factory()->admin()->create();
        $cto = $this->heldCto($user, 8);

        $this->actingAs($admin)->post(route('cto.admin-review', $cto), ['admin_status' => 'rejected']);
        $this->assertSame(8.0, $this->balance($user, 'overtime_balance'));

        $this->actingAs($user)->post(route('employee.cto_cancel', $cto->id));
        $this->assertSame(8.0, $this->balance($user, 'overtime_balance'));
    }

    public function test_hr_reject_action_returns_the_hours_once(): void
    {
        $user = $this->employee();
        $hr = User::factory()->hr()->create();
        $cto = $this->heldCto($user, 8);

        $this->actingAs($hr)->put(route('overtime.reject', $cto->id));
        $this->actingAs($hr)->put(route('overtime.reject', $cto->id));

        $this->assertSame(8.0, $this->balance($user, 'overtime_balance'));
    }

    public function test_withdrawing_a_pending_cto_returns_hours_and_keeps_the_record(): void
    {
        $user = $this->employee();
        $cto = $this->heldCto($user, 8);

        $this->actingAs($user)->delete(route('cto.overtime_delete', $cto->id));

        $this->assertSame(8.0, $this->balance($user, 'overtime_balance'));
        $this->assertSame('cancelled', $cto->fresh()->status);
    }

    public function test_editing_cto_hours_moves_hours_through_the_coc_entries(): void
    {
        $user = $this->employee();
        $cto = $this->heldCto($user, 4, [], 8); // 4 used, 8 still available

        $this->actingAs($user)->put(route('cto.overtime_update', $cto->id), [
            'inclusive_dates' => '2026-12-14',
            'working_hours_applied' => 8,
        ])->assertSessionHasNoErrors();

        $this->assertSame(4.0, $this->balance($user, 'overtime_balance'));
        $this->assertEquals(8, $cto->fresh()->working_hours_applied);
        $this->assertEquals(8, CocLog::where('user_id', $user->id)->sum('consumed'));
    }
}
