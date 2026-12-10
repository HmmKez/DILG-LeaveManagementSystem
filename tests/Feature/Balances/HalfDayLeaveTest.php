<?php

namespace Tests\Feature\Balances;

use App\Models\Leave;
use App\Models\User;
use App\Models\YearlyHoliday;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Feature\Support\LeaveTestHelpers;
use Tests\TestCase;

class HalfDayLeaveTest extends TestCase
{
    use RefreshDatabase, LeaveTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLeaveTests();
    }

    public function test_employee_filing_holds_half_a_day_and_cancellation_returns_it_once(): void
    {
        $employee = $this->employee();
        $this->actingAs($employee)->get(route('employee.make_request'))->assertOk()->assertSee('Half-day leave');
        $this->post(route('request.leave'), $this->form())->assertSessionHasNoErrors();
        $leave = $employee->leaves()->sole();
        $this->assertEquals(0.5, $leave->days_applied);
        $this->assertSame(9.5, $this->balance($employee));
        $this->assertDatabaseHas('leave_ledger', ['source_id' => $leave->id, 'leave_type' => 'Vacation Leave', 'entry_type' => 'HOLD', 'amount' => -0.5]);
        $this->post(route('employee.leave_cancel', $leave))->assertSessionHasNoErrors();
        $this->post(route('employee.leave_cancel', $leave))->assertSessionHas('error');
        $this->assertSame(10.0, $this->balance($employee));
    }

    public function test_employee_can_edit_a_half_day_to_a_whole_day(): void
    {
        $employee = $this->employee();
        $this->actingAs($employee)->post(route('request.leave'), $this->form())->assertSessionHasNoErrors();
        $leave = $employee->leaves()->sole();
        $this->get(route('employee.leave_edit', $leave))->assertOk()->assertSee('Half-day leave');
        $edit = array_replace($this->form(), ['half_day' => '0']);
        unset($edit['signature']);
        $this->put(route('employee.leave_update', $leave), $edit)->assertSessionHasNoErrors();
        $this->assertEquals(1, $leave->refresh()->days_applied);
        $this->assertSame(9.0, $this->balance($employee));
    }

    public function test_half_day_must_use_one_working_date(): void
    {
        $employee = $this->employee();
        $this->actingAs($employee)->post(route('request.leave'), $this->form(['end_date' => $this->nextMonday()->addDay()->toDateString()]))
            ->assertSessionHasErrors('half_day');
        $weekend = $this->nextMonday()->addDays(5)->toDateString();
        $this->post(route('request.leave'), $this->form(['start_date' => $weekend, 'end_date' => $weekend]))
            ->assertSessionHasErrors('start_date');
        YearlyHoliday::create(['name' => 'Test holiday', 'date' => $this->nextMonday()->toDateString()]);
        $this->post(route('request.leave'), $this->form())->assertSessionHasErrors('start_date');
        $this->assertDatabaseCount('leaves', 0);
        $this->assertDatabaseCount('leave_ledger', 0);
    }

    public function test_future_half_day_sick_leave_still_requires_documents(): void
    {
        $employee = $this->employee();
        $this->actingAs($employee)->post(route('request.leave'), $this->form([
            'leave_type' => 'Sick Leave', 'out_patient_details' => 'Medical appointment',
        ]))->assertSessionHasErrors('leave_files');
        $this->assertDatabaseCount('leaves', 0);
    }

    public function test_hr_cannot_record_more_than_half_a_day_as_paid_or_unpaid_on_a_half_day_request(): void
    {
        $employee = $this->employee();
        $this->actingAs($employee)->post(route('request.leave'), $this->form())->assertSessionHasNoErrors();
        $leave = $employee->leaves()->sole();
        $this->actingAs(User::factory()->hr()->create())->post(route('leave.review', $leave), [
            'status' => 'Approved', 'approved_days_with_pay' => 0.5, 'approved_days_without_pay' => 0.5,
        ])->assertSessionHasErrors('approved_days_without_pay');
        $this->assertSame('pending', $leave->refresh()->status);
    }

    private function form(array $changes = []): array
    {
        $date = $this->nextMonday()->toDateString();
        return array_replace([
            'leave_type' => 'Vacation Leave', 'start_date' => $date, 'end_date' => $date,
            'half_day' => '1', 'days_applied' => '0.5', 'commutation' => 0,
            'within_philippines' => 'Tagbilaran City', 'signature' => UploadedFile::fake()->image('signature.png'),
        ], $changes);
    }
}
