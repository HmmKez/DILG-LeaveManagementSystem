<?php

namespace Tests\Feature;

use App\Models\Leave;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FourDayWorkweekTest extends TestCase
{
    use RefreshDatabase;

    private function payload(string $type = 'Vacation Leave', string $workweek = '1', string $start = '2027-01-11', string $end = '2027-01-12'): array
    {
        return [
            'leave_type' => $type,
            'start_date' => $start,
            'end_date' => $end,
            'days_applied' => 99, // The server must calculate the actual duration.
            'four_day_workweek' => $workweek,
            'commutation' => '0',
            'within_philippines' => 'Bohol',
            'out_patient_details' => 'Checkup',
            'leave_files' => [UploadedFile::fake()->create('medical.pdf', 20, 'application/pdf')],
        ];
    }

    private function user(string $role = 'employee', array $balances = []): User
    {
        return User::factory()->create(array_replace([
            'role' => $role,
            'signature_path' => 'signatures/test.png',
            'vacation_leave_balance' => 15,
            'sick_leave_balance' => 15,
            'mandatory_leave_balance' => 5,
            'wellness_leave_balance' => 5,
            'special_privilege_leave' => 3,
        ], $balances));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Carbon\Carbon::parse('2027-01-01'));
        Storage::fake('local');
        Notification::fake();
        Mail::fake();
    }

    public static function filingRoles(): array
    {
        return [
            'employee yes' => ['employee', '/make-request', '/request-leave', '/leaves/%d/cancel', '1', 2.5],
            'employee no' => ['employee', '/make-request', '/request-leave', '/leaves/%d/cancel', '0', 2],
            'admin yes' => ['admin', '/admin/leave-request', '/admin/request-leave', '/admin/leaves/%d/cancel', '1', 2.5],
            'admin no' => ['admin', '/admin/leave-request', '/admin/request-leave', '/admin/leaves/%d/cancel', '0', 2],
            'hr yes' => ['hr', '/hr/leave-request', '/hr/request-leave', '/hr/leaves/%d/cancel', '1', 2.5],
            'hr no' => ['hr', '/hr/leave-request', '/hr/request-leave', '/hr/leaves/%d/cancel', '0', 2],
        ];
    }

    #[DataProvider('filingRoles')]
    public function test_role_filing_and_cancellation_charge_correct_amount(
        string $role, string $page, string $store, string $cancel, string $flag, float $credits
    ): void {
        $user = $this->user($role);
        $this->actingAs($user)->get($page)->assertOk()
            ->assertSee('Is LGU/Office implementing four-day workweek?', false)
            ->assertSee('name="four_day_workweek" value="0" checked', false);

        $this->post($store, $this->payload(workweek: $flag))->assertSessionHasNoErrors();
        $leave = Leave::sole();
        $this->assertEquals(2, $leave->days_applied);
        $this->assertSame($flag === '1', $leave->four_day_workweek);
        $this->assertEquals($credits, $leave->creditDeduction());
        $this->assertEquals(15 - $credits, $user->fresh()->vacation_leave_balance);
        $this->assertEquals(15, $leave->vacation_balance_before);

        $this->post(sprintf($cancel, $leave->id))->assertRedirect();
        $this->post(sprintf($cancel, $leave->id))->assertForbidden();
        $this->assertEquals(15, $user->fresh()->vacation_leave_balance);
    }

    public function test_required_choice_and_insufficient_multiplied_balance(): void
    {
        $user = $this->user(balances: ['vacation_leave_balance' => 2]);
        $this->actingAs($user);
        $payload = $this->payload();
        unset($payload['four_day_workweek']);
        $this->post('/request-leave', $payload)->assertSessionHasErrors('four_day_workweek');
        $this->post('/request-leave', $this->payload(workweek: 'invalid'))->assertSessionHasErrors('four_day_workweek');
        $this->post('/request-leave', $this->payload())->assertSessionHasErrors('days_applied');
        $this->assertDatabaseCount('leaves', 0);
        $this->assertEquals(2, $user->fresh()->vacation_leave_balance);
    }

    public static function balanceTypes(): array
    {
        return [
            ['Sick Leave', 'sick_leave_balance', 15],
            ['Mandatory Leave', 'mandatory_leave_balance', 5],
            ['Wellness Leave', 'wellness_leave_balance', 5],
            ['Special Privilege Leave', 'special_privilege_leave', 3],
        ];
    }

    #[DataProvider('balanceTypes')]
    public function test_fractional_deduction_and_refund_for_each_held_balance(string $type, string $column, float $initial): void
    {
        $user = $this->user();
        $this->actingAs($user)->post('/request-leave', $this->payload(type: $type, end: '2027-01-11'))
            ->assertSessionHasNoErrors();
        $leave = Leave::sole();
        $this->assertEquals(1.25, $leave->creditDeduction());
        $this->assertEquals($initial - 1.25, $user->fresh()->$column);
        if ($type === 'Mandatory Leave') {
            $this->assertEquals(13.75, $user->fresh()->vacation_leave_balance);
        }
        $this->post("/leaves/{$leave->id}/cancel")->assertRedirect();
        $this->assertEquals($initial, $user->fresh()->$column);
        $this->assertEquals(15, $user->fresh()->vacation_leave_balance);
    }

    public static function editingRoles(): array
    {
        return [
            ['employee', '/request-leave', '/my-requests/edit/%d', '/my-requests/update/%d'],
            ['admin', '/admin/request-leave', '/admin/my-leave-requests/edit/%d', '/admin/my-leave-requests/update/%d'],
            ['hr', '/hr/request-leave', '/hr/my-requests/edit/%d', '/hr/my-requests/update/%d'],
        ];
    }

    #[DataProvider('editingRoles')]
    public function test_pending_edit_reconciles_previous_and_new_credit_amounts(
        string $role, string $store, string $edit, string $update
    ): void {
        $user = $this->user($role);
        $this->actingAs($user)->post($store, $this->payload('Sick Leave', '1'))->assertSessionHasNoErrors();
        $leave = Leave::sole();
        $this->get(sprintf($edit, $leave->id))->assertOk()
            ->assertSee('name="four_day_workweek" value="1" checked', false);
        $this->put(sprintf($update, $leave->id), $this->payload('Vacation Leave', '0', end: '2027-01-13'))
            ->assertSessionHasNoErrors();
        $this->assertEquals(15, $user->fresh()->sick_leave_balance);
        $this->assertEquals(12, $user->fresh()->vacation_leave_balance);
        $this->assertEquals(3, $leave->fresh()->days_applied);
        $this->assertFalse($leave->fresh()->four_day_workweek);
    }

    public static function rejectingRoles(): array
    {
        return [['admin'], ['hr'], ['supervisor']];
    }

    #[DataProvider('rejectingRoles')]
    public function test_rejection_releases_multiplied_credits(string $role): void
    {
        $user = $this->user();
        $this->actingAs($user)->post('/request-leave', $this->payload())->assertSessionHasNoErrors();
        $leave = Leave::sole();

        if ($role === 'admin') {
            $this->actingAs(User::factory()->admin()->create())->post("/leave/{$leave->id}/admin-review", ['admin_status' => 'Rejected'])->assertRedirect();
        } else {
            $this->actingAs(User::factory()->admin()->create())->post("/leave/{$leave->id}/admin-review", ['admin_status' => 'Approved'])->assertRedirect();
            if ($role === 'hr') {
                $this->actingAs(User::factory()->hr()->create())->post("/leave/{$leave->id}/review", ['status' => 'Rejected'])->assertRedirect();
            } else {
                $this->actingAs(User::factory()->hr()->create())->post("/leave/{$leave->id}/review", ['status' => 'Approved'])->assertRedirect();
                $this->actingAs(User::factory()->supervisor()->create())->post("/supervisor/reject/{$leave->id}")->assertRedirect();
            }
        }
        $this->assertEquals('rejected', $leave->fresh()->status);
        $this->assertEquals(15, $user->fresh()->vacation_leave_balance);
    }

    public function test_restore_reapplies_the_original_multiplier(): void
    {
        $user = $this->user();
        $this->actingAs($user)->post('/request-leave', $this->payload())->assertSessionHasNoErrors();
        $leave = Leave::sole();
        $this->post("/leaves/{$leave->id}/cancel")->assertRedirect();
        $this->assertEquals(15, $user->fresh()->vacation_leave_balance);
        $this->post("/leaves/{$leave->id}/restore")->assertRedirect();
        $this->assertEquals(12.5, $user->fresh()->vacation_leave_balance);
        $this->assertTrue($leave->fresh()->four_day_workweek);
    }

    public function test_preview_uses_the_same_working_days_and_multiplier_as_filing(): void
    {
        $user = $this->user();
        $this->actingAs($user)->getJson('/leave/estimate-days?' . http_build_query([
            'start_date' => '2027-01-08',
            'end_date' => '2027-01-11',
            'leave_type' => 'Vacation Leave',
        ]))->assertOk()->assertJson([
            'days_applied' => 2,
            'standard_deduction' => 2,
            'four_day_deduction' => 2.5,
        ]);
        $this->post('/request-leave', $this->payload(start: '2027-01-08', end: '2027-01-11'))->assertSessionHasNoErrors();
        $this->assertEquals(2, Leave::sole()->days_applied);
        $this->assertEquals(2.5, Leave::sole()->creditDeduction());
    }
}
