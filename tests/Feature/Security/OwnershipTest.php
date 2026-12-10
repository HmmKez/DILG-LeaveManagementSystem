<?php

namespace Tests\Feature\Security;

use App\Models\Leave;
use App\Models\OvertimeRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Support\LeaveTestHelpers;
use Tests\TestCase;

/**
 * Task 1.3 / flaw S3: employee A gets 403 on every action for employee B's
 * leave or CTO request, and B's balances do not change.
 */
class OwnershipTest extends TestCase
{
    use RefreshDatabase, LeaveTestHelpers;

    private User $owner;
    private User $intruder;
    private Leave $leave;
    private Leave $cancelledLeave;
    private OvertimeRequest $cto;
    private OvertimeRequest $cancelledCto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLeaveTests();

        $this->owner = $this->employee();
        $this->intruder = $this->employee();

        $this->leave = $this->heldLeave($this->owner, 'Vacation Leave', 2);
        $this->cancelledLeave = Leave::factory()->for($this->owner)->create(['status' => 'cancelled']);
        $this->cto = $this->heldCto($this->owner, 8);
        $this->cancelledCto = OvertimeRequest::factory()->for($this->owner)->create(['status' => 'cancelled']);
    }

    public static function leaveActions(): array
    {
        return [
            'show' => ['get', 'employee.leave_show', 'leave'],
            'edit form' => ['get', 'employee.leave_edit', 'leave'],
            'update' => ['put', 'employee.leave_update', 'leave'],
            'delete' => ['delete', 'employee.leave_delete', 'leave'],
            'cancel' => ['post', 'employee.leave_cancel', 'leave'],
            'restore' => ['post', 'employee.leave_restore', 'cancelledLeave'],
            'view pdf' => ['get', 'leave.viewPdf', 'leave'],
            'cto show' => ['get', 'cto.overtime_show', 'cto'],
            'cto view pdf' => ['get', 'overtime.viewPdf', 'cto'],
            'cto update' => ['put', 'cto.overtime_update', 'cto'],
            'cto delete' => ['delete', 'cto.overtime_delete', 'cto'],
            'cto cancel' => ['post', 'employee.cto_cancel', 'cto'],
            'cto restore' => ['post', 'employee.cto_restore', 'cancelledCto'],
        ];
    }

    #[DataProvider('leaveActions')]
    public function test_employee_cannot_act_on_another_employees_request(string $method, string $route, string $target): void
    {
        $before = $this->owner->fresh()->only(['vacation_leave_balance', 'overtime_balance']);
        $intruderBefore = $this->intruder->fresh()->only(['vacation_leave_balance', 'overtime_balance']);

        $payload = [
            'leave_type' => 'Vacation Leave',
            'start_date' => $this->nextMonday()->toDateString(),
            'end_date' => $this->nextMonday()->addDays(4)->toDateString(),
            'commutation' => 0,
            'within_philippines' => 'Cebu',
            'inclusive_dates' => $this->nextMonday()->toDateString(),
            'working_hours_applied' => 4,
        ];

        $this->actingAs($this->intruder)
            ->{$method}(route($route, $this->{$target}->id), $method === 'get' ? [] : $payload)
            ->assertForbidden();

        $this->assertEquals($before, $this->owner->fresh()->only(['vacation_leave_balance', 'overtime_balance']));
        $this->assertEquals($intruderBefore, $this->intruder->fresh()->only(['vacation_leave_balance', 'overtime_balance']));
        $this->assertSame('pending', $this->leave->fresh()->status);
        $this->assertSame('pending', $this->cto->fresh()->status);
    }

    public function test_owner_can_view_their_own_request(): void
    {
        $this->actingAs($this->owner)
            ->get(route('employee.leave_show', $this->leave->id))
            ->assertOk();
    }

    public static function staffSelfServiceActions(): array
    {
        return [
            'hr cancel' => ['hr', 'post', 'hr.leave_cancel'],
            'hr delete' => ['hr', 'delete', 'hr.leave_delete'],
            'hr edit form' => ['hr', 'get', 'hr.leave_edit'],
            'admin cancel' => ['admin', 'post', 'admin.leave_cancel'],
            'admin delete' => ['admin', 'delete', 'admin.leave_delete'],
            'admin edit form' => ['admin', 'get', 'admin.leave_edit'],
        ];
    }

    /** HR and Admin may review any request, but "my requests" actions are owner-only. */
    #[DataProvider('staffSelfServiceActions')]
    public function test_hr_and_admin_cannot_use_my_requests_actions_on_someone_elses_leave(string $role, string $method, string $route): void
    {
        $staff = User::factory()->{$role}()->withBalances()->create();

        $this->actingAs($staff)
            ->{$method}(route($route, $this->leave->id))
            ->assertForbidden();

        $this->assertSame(8.0, $this->balance($this->owner));
        $this->assertSame(10.0, $this->balance($staff));
        $this->assertSame('pending', $this->leave->fresh()->status);
    }

    public function test_hr_can_still_view_any_request(): void
    {
        $hr = User::factory()->hr()->create();

        $this->actingAs($hr)
            ->get(route('hr.leave_details', $this->leave->id))
            ->assertOk();
    }
}
