<?php

namespace Tests\Feature\Balances;

use App\Models\Leave;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Support\LeaveTestHelpers;
use Tests\TestCase;

/** Task 1.8 / flaw B3: editing a leave moves the balance with it. */
class LeaveEditTest extends TestCase
{
    use RefreshDatabase, LeaveTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLeaveTests();
    }

    private function edit(User $user, Leave $leave, array $changes)
    {
        $start = $this->nextMonday();

        return $this->actingAs($user)->put(route('employee.leave_update', $leave->id), array_merge([
            'leave_type' => 'Vacation Leave',
            'start_date' => $start->toDateString(),
            'end_date' => $start->toDateString(),
            'commutation' => 0,
            'within_philippines' => 'Tagbilaran City',
        ], $changes));
    }

    public function test_file_one_day_then_edit_to_three_days_deducts_three(): void
    {
        $user = $this->employee();
        $leave = $this->fileVacationLeave($user, 1);
        $this->assertSame(9.0, $this->balance($user));

        $this->edit($user, $leave, [
            'end_date' => $this->nextMonday()->addDays(2)->toDateString(), // Mon..Wed
        ])->assertSessionHasNoErrors();

        $this->assertSame(7.0, $this->balance($user));
        $this->assertEquals(3, $leave->fresh()->days_applied);
    }

    public function test_weekends_are_not_counted_when_editing(): void
    {
        $user = $this->employee();
        $leave = $this->fileVacationLeave($user, 1);

        $this->edit($user, $leave, [
            'end_date' => $this->nextMonday()->addDays(7)->toDateString(), // Mon..next Mon = 6 working days
        ])->assertSessionHasNoErrors();

        $this->assertEquals(6, $leave->fresh()->days_applied);
        $this->assertSame(4.0, $this->balance($user));
    }

    public function test_changing_sick_to_vacation_moves_the_days_between_balances(): void
    {
        $user = $this->employee();
        $leave = $this->heldLeave($user, 'Sick Leave', 2, [
            'start_date' => $this->nextMonday()->toDateString(),
            'end_date' => $this->nextMonday()->addDay()->toDateString(),
        ]);
        $this->assertSame(8.0, $this->balance($user, 'sick_leave_balance'));

        $this->edit($user, $leave, [
            'end_date' => $this->nextMonday()->addDay()->toDateString(),
        ])->assertSessionHasNoErrors();

        $this->assertSame(10.0, $this->balance($user, 'sick_leave_balance'));
        $this->assertSame(8.0, $this->balance($user, 'vacation_leave_balance'));
        $this->assertSame('Vacation Leave', $leave->fresh()->leave_type);
    }

    public function test_edit_beyond_the_balance_is_refused_and_nothing_changes(): void
    {
        $user = $this->employee(['vacation_leave_balance' => 3]);
        $leave = $this->fileVacationLeave($user, 1);
        $this->assertSame(2.0, $this->balance($user));

        $this->edit($user, $leave, [
            'end_date' => $this->nextMonday()->addDays(4)->toDateString(), // 5 days
        ])->assertSessionHasErrors('end_date');

        $this->assertSame(2.0, $this->balance($user));
        $this->assertEquals(1, $leave->fresh()->days_applied);
    }

    public function test_editing_an_approved_leave_is_refused(): void
    {
        $user = $this->employee();
        $leave = $this->heldLeave($user, 'Vacation Leave', 1, [
            'status' => 'approved', 'admin_status' => 'approved', 'hr_status' => 'approved', 'supervisor_status' => 'approved',
        ]);

        $this->edit($user, $leave, [
            'end_date' => $this->nextMonday()->addDays(4)->toDateString(),
        ])->assertForbidden();

        $this->assertSame('approved', $leave->fresh()->status);
        $this->assertSame(9.0, $this->balance($user));
    }

    public function test_editing_after_admin_approval_is_refused(): void
    {
        $user = $this->employee();
        $leave = $this->heldLeave($user, 'Vacation Leave', 1, ['admin_status' => 'approved']);

        $this->edit($user, $leave, [])->assertForbidden();
    }

    public function test_edit_keeps_existing_attachments_and_signature(): void
    {
        $user = $this->employee();
        $leave = $this->heldLeave($user, 'Vacation Leave', 1, [
            'leave_files' => json_encode(['leave_files/existing.pdf']),
            'signature' => 'signatures/mine.png',
        ]);

        $this->edit($user, $leave, [])->assertSessionHasNoErrors();

        $leave->refresh();
        $this->assertSame(['leave_files/existing.pdf'], $leave->attachmentPaths());
        $this->assertSame('signatures/mine.png', $leave->signature);
    }
}
