<?php

namespace Tests\Feature;

use App\Models\CocLog;
use App\Models\Leave;
use App\Models\OvertimeRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RequestCancellationTest extends TestCase
{
    use RefreshDatabase;

    public static function roles(): array
    {
        return [
            'employee' => ['employee', '/my-requests', '/overtime-list', '/leaves/%d/cancel', '/cto/%d/cancel', '/leaves/%d/restore', '/cto/%d/restore'],
            'admin' => ['admin', '/admin/my-leave-requests', '/admin/cto-requests', '/admin/leaves/%d/cancel', '/admin/CTO/%d/cancel', '/admin/leaves/%d/restore', '/admin/CTO/%d/restore'],
            'hr' => ['hr', '/hr/my-requests', '/hr/cto-requests', '/hr/leaves/%d/cancel', '/hr/CTO/%d/cancel', '/hr/leaves/%d/restore', '/hr/CTO/%d/restore'],
        ];
    }

    #[DataProvider('roles')]
    public function test_only_pending_owned_requests_can_be_cancelled_and_refunded_once(
        string $role, string $leaveList, string $ctoList, string $leaveCancel, string $ctoCancel,
        string $leaveRestore, string $ctoRestore
    ): void {
        $user = User::factory()->create(['role' => $role, 'sick_leave_balance' => 12, 'overtime_balance' => 8]);
        $other = User::factory()->create();
        $pendingLeave = Leave::factory()->for($user)->create(['status' => 'pending', 'admin_status' => 'approved', 'days_applied' => 3]);
        $pendingCto = OvertimeRequest::factory()->for($user)->create(['status' => 'pending', 'admin_status' => 'Ready for Review', 'working_hours_applied' => 8]);
        $log = CocLog::factory()->for($user)->create(['coc_earned' => 8, 'consumed' => 8]);
        $approvedLeave = Leave::factory()->for($user)->create(['status' => 'approved', 'hr_status' => 'approved']);
        $approvedCto = OvertimeRequest::factory()->for($user)->create(['status' => 'approved', 'hr_status' => 'approved']);
        $legacyLeave = Leave::factory()->for($user)->create(['status' => 'pending', 'hr_status' => 'approved']);
        $legacyCto = OvertimeRequest::factory()->for($user)->create(['status' => 'pending', 'hr_status' => 'approved']);
        $rejectedLeave = Leave::factory()->for($user)->create(['status' => 'pending', 'admin_status' => 'rejected']);
        $rejectedCto = OvertimeRequest::factory()->for($user)->create(['status' => 'pending', 'admin_status' => 'rejected']);

        $this->actingAs($user);
        $this->get($leaveList)->assertOk()
            ->assertSee(sprintf($leaveCancel, $pendingLeave->id), false)
            ->assertDontSee(sprintf($leaveCancel, $approvedLeave->id), false)
            ->assertDontSee(sprintf($leaveCancel, $legacyLeave->id), false)
            ->assertDontSee(sprintf($leaveCancel, $rejectedLeave->id), false);
        $this->get($ctoList)->assertOk()
            ->assertSee(sprintf($ctoCancel, $pendingCto->id), false)
            ->assertDontSee(sprintf($ctoCancel, $approvedCto->id), false)
            ->assertDontSee(sprintf($ctoCancel, $legacyCto->id), false)
            ->assertDontSee(sprintf($ctoCancel, $rejectedCto->id), false);

        foreach ([$approvedLeave, $legacyLeave, $rejectedLeave, Leave::factory()->for($other)->create()] as $leave) {
            $this->post(sprintf($leaveCancel, $leave->id))->assertForbidden();
        }
        foreach ([$approvedCto, $legacyCto, $rejectedCto, OvertimeRequest::factory()->for($other)->create()] as $cto) {
            $this->post(sprintf($ctoCancel, $cto->id))->assertForbidden();
        }
        // Approved records cannot be reverted to pending through the restore endpoint.
        $this->post(sprintf($leaveRestore, $approvedLeave->id))->assertForbidden();
        $this->post(sprintf($ctoRestore, $approvedCto->id))->assertForbidden();
        $this->assertEquals(12, $user->fresh()->sick_leave_balance);
        $this->assertEquals(8, $user->fresh()->overtime_balance);
        $this->assertEquals('approved', $approvedLeave->fresh()->status);
        $this->assertEquals('approved', $approvedCto->fresh()->status);

        $this->post(sprintf($leaveCancel, $pendingLeave->id))->assertRedirect();
        $this->post(sprintf($ctoCancel, $pendingCto->id))->assertRedirect();
        $this->post(sprintf($leaveCancel, $pendingLeave->id))->assertForbidden();
        $this->post(sprintf($ctoCancel, $pendingCto->id))->assertForbidden();
        $this->assertEquals('cancelled', $pendingLeave->fresh()->status);
        $this->assertEquals('cancelled', $pendingCto->fresh()->status);
        $this->assertEquals(15, $user->fresh()->sick_leave_balance);
        $this->assertEquals(16, $user->fresh()->overtime_balance);
        $this->assertEquals(0, $log->fresh()->consumed);
        $this->assertEquals(16, $log->fresh()->coc_earned);

        $this->post(sprintf($leaveRestore, $pendingLeave->id))->assertRedirect();
        $this->post(sprintf($ctoRestore, $pendingCto->id))->assertRedirect();
        $this->post(sprintf($leaveRestore, $pendingLeave->id))->assertForbidden();
        $this->post(sprintf($ctoRestore, $pendingCto->id))->assertForbidden();
        $this->assertEquals(12, $user->fresh()->sick_leave_balance);
        $this->assertEquals(8, $user->fresh()->overtime_balance);
    }

    public function test_cancelled_requests_cannot_be_reviewed_from_stale_approval_screens(): void
    {
        $owner = User::factory()->create(['sick_leave_balance' => 15, 'overtime_balance' => 16]);
        $leave = Leave::factory()->for($owner)->create(['status' => 'cancelled']);
        $cto = OvertimeRequest::factory()->for($owner)->create(['status' => 'cancelled', 'admin_status' => 'Ready for Review']);

        $this->actingAs(User::factory()->admin()->create());
        foreach (['Approved', 'Rejected'] as $decision) {
            $this->post("/leave/{$leave->id}/admin-review", ['admin_status' => $decision])->assertForbidden();
        }
        foreach (['Ready for Review', 'rejected'] as $decision) {
            $this->post("/cto/{$cto->id}/admin-review", ['admin_status' => $decision])->assertForbidden();
        }

        $this->actingAs(User::factory()->hr()->create());
        foreach (['Approved', 'Rejected'] as $decision) {
            $this->post("/leave/{$leave->id}/review", ['status' => $decision])->assertForbidden();
        }
        foreach (['Approved', 'rejected'] as $decision) {
            $this->post("/cto/{$cto->id}/hr-review", ['hr_status' => $decision])->assertForbidden();
        }
        $this->put("/overtime/{$cto->id}/approve")->assertForbidden();
        $this->put("/overtime/{$cto->id}/reject")->assertForbidden();

        $this->assertEquals('cancelled', $leave->fresh()->status);
        $this->assertEquals('cancelled', $cto->fresh()->status);
        $this->assertEquals(15, $owner->fresh()->sick_leave_balance);
        $this->assertEquals(16, $owner->fresh()->overtime_balance);
    }

    public function test_normal_review_workflow_still_approves_requests_and_disables_cancellation(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        \Illuminate\Support\Facades\Mail::fake();
        $owner = User::factory()->create(['sick_leave_balance' => 12, 'overtime_balance' => 8]);
        $leave = Leave::factory()->for($owner)->create(['days_applied' => 3]);
        $cto = OvertimeRequest::factory()->for($owner)->create(['working_hours_applied' => 8]);
        CocLog::factory()->for($owner)->create(['coc_earned' => 8, 'consumed' => 8]);

        $this->actingAs(User::factory()->admin()->create());
        $this->post("/leave/{$leave->id}/admin-review", ['admin_status' => 'Approved'])->assertRedirect();
        $this->post("/cto/{$cto->id}/admin-review", ['admin_status' => 'Ready for Review'])->assertRedirect();
        $this->assertTrue($leave->fresh()->canBeCancelled());
        $this->assertTrue($cto->fresh()->canBeCancelled());

        $this->actingAs(User::factory()->hr()->create());
        $this->post("/leave/{$leave->id}/review", ['status' => 'Approved'])->assertRedirect();
        $this->post("/cto/{$cto->id}/hr-review", ['hr_status' => 'Approved'])->assertRedirect();

        $this->actingAs($owner)->post("/leaves/{$leave->id}/cancel")->assertForbidden();
        $this->post("/cto/{$cto->id}/cancel")->assertForbidden();
        $this->assertEquals('approved', $leave->fresh()->status);
        $this->assertEquals('approved', $cto->fresh()->status);
        $this->assertEquals(12, $owner->fresh()->sick_leave_balance);
        $this->assertEquals(8, $owner->fresh()->overtime_balance);
    }

    public function test_incomplete_coc_restoration_rolls_back_the_cancel(): void
    {
        $user = User::factory()->create(['overtime_balance' => 5]);
        $request = OvertimeRequest::factory()->for($user)->create(['working_hours_applied' => 8]);
        $log = CocLog::factory()->for($user)->create(['coc_earned' => 5, 'consumed' => 4]);

        $this->actingAs($user)->post("/cto/{$request->id}/cancel")
            ->assertSessionHasErrors('working_hours_applied');
        $this->assertEquals('pending', $request->fresh()->status);
        $this->assertEquals(5, $user->fresh()->overtime_balance);
        $this->assertEquals(5, $log->fresh()->coc_earned);
        $this->assertEquals(4, $log->fresh()->consumed);
    }
}
