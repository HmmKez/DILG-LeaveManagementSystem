<?php

namespace Tests\Feature;

use App\Models\Leave;
use App\Models\OvertimeRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class LeaveDateReviewTest extends TestCase
{
    use RefreshDatabase;

    private function application(bool $fourDay = true): Leave
    {
        $user = User::factory()->create(['vacation_leave_balance' => $fourDay ? 11.25 : 12]);
        return Leave::factory()->for($user)->create([
            'leave_type' => 'Vacation Leave',
            'start_date' => '2027-01-11',
            'end_date' => '2027-01-13',
            'days_applied' => 3,
            'four_day_workweek' => $fourDay,
            'requested_dates' => ['2027-01-11', '2027-01-12', '2027-01-13'],
        ]);
    }

    public function test_admin_and_hr_approval_pages_include_confirmation_dialogs(): void
    {
        $leave = $this->application();
        $cto = OvertimeRequest::factory()->for($leave->user)->create();

        $this->actingAs(User::factory()->admin()->create());
        foreach (["/admin/leave/details/{$leave->id}", "/admin/cto/details/{$cto->id}"] as $url) {
            $this->get($url)->assertOk()
                ->assertSee('data-approval-confirmation', false)
                ->assertSee('id="request-approval-confirmation"', false)
                ->assertSee('Confirm submission to HR?');
        }

        $this->actingAs(User::factory()->hr()->create());
        foreach (["/leave/details/{$leave->id}", "/hr/cto/details/{$cto->id}", "/overtime/details/{$cto->id}"] as $url) {
            $this->get($url)->assertOk()
                ->assertSee('data-approval-confirmation', false)
                ->assertSee('id="request-approval-confirmation"', false)
                ->assertSee('Confirm request approval?');
        }
    }

    private function adminReview(Leave $leave)
    {
        return $this->actingAs(User::factory()->admin()->create())->post("/leave/{$leave->id}/admin-review", [
            'admin_status' => 'Approved',
            'date_status' => ['2027-01-11' => 'approved', '2027-01-12' => 'disapproved', '2027-01-13' => 'approved'],
            'date_reason' => ['2027-01-12' => 'Office coverage'],
        ]);
    }

    public function test_admin_refunds_and_hr_can_change_dates(): void
    {
        Notification::fake();
        Mail::fake();
        $leave = $this->application();
        $this->actingAs(User::factory()->admin()->create())
            ->get("/admin/leave/details/{$leave->id}")->assertOk()->assertSee('Review requested leave dates')
            ->assertSee('name="date_status[2027-01-12]"', false);
        $this->adminReview($leave)->assertSessionHasNoErrors();
        $this->assertEquals(12.5, $leave->user->fresh()->vacation_leave_balance);
        $this->assertEquals(2.5, $leave->fresh()->creditDeduction());
        $this->assertEquals('Office coverage', $leave->fresh()->date_decisions['2027-01-12']['reason']);

        $this->actingAs(User::factory()->hr()->create())
            ->get("/leave/details/{$leave->id}")->assertOk()->assertSee('Office coverage');
        $this->post("/leave/{$leave->id}/review", [
            'status' => 'Approved',
            'date_status' => ['2027-01-11' => 'approved', '2027-01-12' => 'approved', '2027-01-13' => 'approved'],
        ])->assertSessionHasNoErrors();
        $this->assertEquals(11.25, $leave->user->fresh()->vacation_leave_balance);
        $this->assertEquals(3, $leave->fresh()->approved_days_with_pay);
        $this->assertNull($leave->fresh()->date_decisions['2027-01-12']['reason']);
        $this->assertEquals('approved', $leave->fresh()->status);
        $this->post("/leave/{$leave->id}/review", ['status' => 'Approved'])->assertForbidden();
    }

    public function test_hr_can_disapprove_more_dates_and_standard_rate_refunds(): void
    {
        Notification::fake();
        Mail::fake();
        $leave = $this->application(false);
        $this->adminReview($leave)->assertSessionHasNoErrors();
        $this->assertEquals(13, $leave->user->fresh()->vacation_leave_balance);
        $this->actingAs(User::factory()->hr()->create())->post("/leave/{$leave->id}/review", [
            'status' => 'Approved',
            'date_status' => ['2027-01-11' => 'approved', '2027-01-12' => 'disapproved', '2027-01-13' => 'disapproved'],
        ])->assertSessionHasNoErrors();
        $this->assertEquals(14, $leave->user->fresh()->vacation_leave_balance);
        $this->assertEquals(1, $leave->fresh()->approvedDayCount());
        $this->assertEquals(3, $leave->fresh()->days_applied);
    }

    public function test_insufficient_balance_and_incomplete_selection_do_not_change_review(): void
    {
        $leave = $this->application();
        $this->adminReview($leave)->assertSessionHasNoErrors();
        $leave->user->update(['vacation_leave_balance' => 0]);
        $this->actingAs(User::factory()->hr()->create());
        $this->post("/leave/{$leave->id}/review", [
            'status' => 'Approved',
            'date_status' => ['2027-01-11' => 'approved'],
        ])->assertSessionHasErrors('date_status');
        $this->post("/leave/{$leave->id}/review", [
            'status' => 'Approved',
            'date_status' => ['2027-01-11' => 'approved', '2027-01-12' => 'approved', '2027-01-13' => 'approved'],
        ])->assertSessionHasErrors('date_status');
        $this->assertEquals(0, $leave->user->fresh()->vacation_leave_balance);
        $this->assertEquals('pending', $leave->fresh()->hr_status);
        $this->assertEquals(2, $leave->fresh()->approvedDayCount());
    }

    public function test_cancel_restore_and_rejection_only_adjust_remaining_credits(): void
    {
        Notification::fake();
        Mail::fake();
        $leave = $this->application();
        $this->adminReview($leave)->assertSessionHasNoErrors();
        $this->actingAs($leave->user)->post("/leaves/{$leave->id}/cancel")->assertRedirect();
        $this->assertEquals(15, $leave->user->fresh()->vacation_leave_balance);
        $this->post("/leaves/{$leave->id}/restore")->assertRedirect();
        $this->assertEquals(12.5, $leave->user->fresh()->vacation_leave_balance);
        $this->actingAs(User::factory()->hr()->create())->post("/leave/{$leave->id}/review", [
            'status' => 'Rejected',
        ])->assertSessionHasNoErrors();
        $this->assertEquals(15, $leave->user->fresh()->vacation_leave_balance);
        $this->assertEquals(0, $leave->fresh()->approvedDayCount());
    }

    public function test_hr_can_revise_an_entirely_disapproved_admin_recommendation(): void
    {
        Notification::fake();
        Mail::fake();
        $leave = $this->application();
        $statuses = array_fill_keys($leave->requested_dates, 'disapproved');
        $this->actingAs(User::factory()->admin()->create())->post("/leave/{$leave->id}/admin-review", [
            'admin_status' => 'Approved',
            'date_status' => $statuses,
        ])->assertSessionHasNoErrors();
        $this->assertEquals(15, $leave->user->fresh()->vacation_leave_balance);
        $this->post("/leave/{$leave->id}/admin-review", ['admin_status' => 'Approved'])->assertForbidden();

        $this->actingAs(User::factory()->hr()->create())->post("/leave/{$leave->id}/review", [
            'status' => 'Approved',
            'date_status' => $statuses,
        ])->assertSessionHasErrors('date_status');
        $statuses['2027-01-12'] = 'approved';
        $this->post("/leave/{$leave->id}/review", [
            'status' => 'Approved',
            'date_status' => $statuses,
        ])->assertSessionHasNoErrors();
        $this->assertEquals(13.75, $leave->user->fresh()->vacation_leave_balance);
        $this->assertEquals(['2027-01-12'], $leave->fresh()->approvedDates());
    }
}
