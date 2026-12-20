<?php

namespace Tests\Feature;

use App\Models\CocLog;
use App\Models\Leave;
use App\Models\OvertimeRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PhaseOneTest extends TestCase
{
    use RefreshDatabase;

    private function filingPayload(string $type = 'Sick Leave', int $days = 1): array
    {
        $this->travelTo(\Carbon\Carbon::parse('2027-01-01'));
        Storage::fake('local');
        return [
            'leave_files' => [\Illuminate\Http\UploadedFile::fake()->create('medical.pdf', 20, 'application/pdf')],
            'leave_type' => $type,
            'start_date' => '2027-01-11',
            'end_date' => '2027-01-' . (10 + $days),
            'days_applied' => $days,
            'four_day_workweek' => '0',
            'commutation' => false,
            'out_patient_details' => 'Checkup',
            'within_philippines' => 'Bohol',
        ];
    }

    public function test_filing_and_repeated_cancellation(): void
    {
        $user = User::factory()->create(['signature_path' => 'signatures/test.png']);
        $this->actingAs($user)->post('/request-leave', $this->filingPayload('Sick Leave', 2))->assertSessionHasNoErrors();
        $leave = Leave::sole();
        $this->assertEquals(13, $user->fresh()->sick_leave_balance);
        $this->post("/leaves/{$leave->id}/cancel")->assertRedirect();
        $this->post("/leaves/{$leave->id}/cancel")->assertForbidden();
        $this->assertEquals(15, $user->fresh()->sick_leave_balance);
    }

    public static function leaveActions(): array
    {
        return [
            ['GET', '/details/%d'],
            ['GET', '/my-requests/edit/%d'],
            ['PUT', '/my-requests/update/%d'],
            ['POST', '/leaves/%d/cancel'],
            ['POST', '/leaves/%d/restore'],
            ['GET', '/leave/view/%d'],
        ];
    }

    #[DataProvider('leaveActions')]
    public function test_another_employee_cannot_access_leave(string $method, string $path): void
    {
        $leave = Leave::factory()->create();
        $this->actingAs(User::factory()->create())->call($method, sprintf($path, $leave->id))->assertForbidden();
    }

    public static function ctoActions(): array
    {
        return [['cancel'], ['restore']];
    }

    #[DataProvider('ctoActions')]
    public function test_another_employee_cannot_change_cto(string $action): void
    {
        $cto = OvertimeRequest::factory()->create();
        $this->actingAs(User::factory()->create())->post("/cto/{$cto->id}/{$action}")->assertForbidden();
    }

    public function test_coc_issue_requires_admin(): void
    {
        Notification::fake();
        $employee = User::factory()->create();
        $hr = User::factory()->hr()->create();
        $activity = \App\Models\CocActivity::create(['created_by' => $hr->id, 'activity_name' => 'Work', 'activity_date' => '2026-12-01', 'issuance' => 'Memo']);
        $payload = ['user_ids' => [$employee->id], 'coc_activity_id' => $activity->id, 'coc_earned' => 8];
        $this->actingAs($employee)->post('/coc-logs/store', $payload)->assertForbidden();
        $this->actingAs($hr)->post('/coc-logs/store', $payload)->assertForbidden();
        $this->assertEquals(16, $employee->fresh()->overtime_balance);
        $this->actingAs(User::factory()->admin()->create())->post('/coc-logs/store', $payload)->assertSessionHasNoErrors();
        $this->assertEquals(24, $employee->fresh()->overtime_balance);
        $this->assertDatabaseCount('coc_logs', 1);
        $this->post('/coc-logs/store', array_replace($payload, ['coc_earned' => 41]))->assertSessionHasErrorsIn('createCocLog', 'coc_earned');
        $this->assertEquals(24, $employee->fresh()->overtime_balance);
    }

    public function test_pending_cto_is_refunded_once(): void
    {
        $user = User::factory()->create(['overtime_balance' => 8]);
        $cto = OvertimeRequest::factory()->for($user)->create(['status' => 'pending']);
        CocLog::factory()->for($user)->create(['consumed' => 8, 'coc_earned' => 8]);
        $this->actingAs($user)->post("/cto/{$cto->id}/cancel")->assertRedirect();
        $this->post("/cto/{$cto->id}/cancel")->assertForbidden();
        $this->assertEquals(16, $user->fresh()->overtime_balance);
    }

    public function test_supervisor_reject_refunds_once(): void
    {
        $user = User::factory()->create(['sick_leave_balance' => 13]);
        $leave = Leave::factory()->for($user)->create(['days_applied' => 2, 'hr_status' => 'approved']);
        $this->actingAs(User::factory()->supervisor()->create())->post("/supervisor/reject/{$leave->id}")->assertRedirect();
        $this->post("/supervisor/reject/{$leave->id}")->assertRedirect();
        $this->assertEquals(15, $user->fresh()->sick_leave_balance);
        $this->assertEquals('rejected', $leave->fresh()->status);
    }

    public static function requestLists(): array
    {
        return [
            ['employee', '/my-requests', '/overtime-list', '/my-requests/delete/%d', '/my-requests-overtime/delete/%d'],
            ['admin', '/admin/my-leave-requests', '/admin/cto-requests', '/admin/my-leave-requests/delete/%d', '/admin/my-CTO-requests/delete/%d'],
            ['hr', '/hr/my-requests', '/hr/cto-requests', '/hr/my-requests/delete/%d', '/hr/my-CTO-requests/delete/%d'],
        ];
    }

    #[DataProvider('requestLists')]
    public function test_requests_cannot_be_deleted(string $role, string $leaveList, string $ctoList, string $leaveDelete, string $ctoDelete): void
    {
        $user = User::factory()->create(['role' => $role, 'sick_leave_balance' => 12, 'overtime_balance' => 16]);
        $this->actingAs($user);

        foreach (['pending', 'approved', 'rejected', 'cancelled'] as $status) {
            $leave = Leave::factory()->for($user)->create(['status' => $status]);
            $cto = OvertimeRequest::factory()->for($user)->create(['status' => $status]);

            $this->delete(sprintf($leaveDelete, $leave->id))->assertNotFound();
            $this->delete(sprintf($ctoDelete, $cto->id))->assertNotFound();
            $this->assertEquals($status, $leave->fresh()->status);
            $this->assertEquals($status, $cto->fresh()->status);
            $this->assertFalse($user->can('delete', $leave));
            $this->assertFalse($user->can('delete', $cto));
        }

        $this->get($leaveList)->assertOk()->assertDontSee('openDeleteLeaveModal', false)->assertDontSee('function deleteLeave', false);
        $this->get($ctoList)->assertOk()->assertDontSee('openDeleteCtoModal', false)->assertDontSee('openDeleteOvertimeModal', false);
        $this->assertEquals(12, $user->fresh()->sick_leave_balance);
        $this->assertEquals(16, $user->fresh()->overtime_balance);
    }

    public function test_edit_rebalances_days_and_type(): void
    {
        $user = User::factory()->create(['signature_path' => 'signatures/test.png']);
        $this->actingAs($user)->post('/request-leave', $this->filingPayload())->assertSessionHasNoErrors();
        $leave = Leave::sole();
        $this->put("/my-requests/update/{$leave->id}", $this->filingPayload('Sick Leave', 3))->assertSessionHasNoErrors();
        $this->assertEquals(12, $user->fresh()->sick_leave_balance);
        $this->put("/my-requests/update/{$leave->id}", $this->filingPayload('Vacation Leave', 3))->assertSessionHasNoErrors();
        $this->assertEquals(15, $user->fresh()->sick_leave_balance);
        $this->assertEquals(12, $user->fresh()->vacation_leave_balance);
        $user->update(['sick_leave_balance' => 1]);
        $this->put("/my-requests/update/{$leave->id}", $this->filingPayload('Sick Leave', 3))->assertSessionHasErrors('days_applied');
        $this->assertEquals(12, $user->fresh()->vacation_leave_balance);
        $this->assertEquals('Vacation Leave', $leave->fresh()->leave_type);
        $leave->update(['status' => 'approved']);
        $this->put("/my-requests/update/{$leave->id}", $this->filingPayload())->assertForbidden();
    }

    public function test_private_attachment_access(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('leave_files/medical.pdf', 'test');
        $owner = User::factory()->create();
        Leave::factory()->for($owner)->create(['leave_files' => json_encode(['leave_files/medical.pdf'])]);
        $path = '/private-files/leave_files/medical.pdf';
        $this->get($path)->assertRedirect('/login');
        $this->actingAs(User::factory()->create())->get($path)->assertForbidden();
        $this->actingAs($owner)->get($path)->assertOk();
        $this->actingAs(User::factory()->hr()->create())->get($path)->assertOk();
    }
}
