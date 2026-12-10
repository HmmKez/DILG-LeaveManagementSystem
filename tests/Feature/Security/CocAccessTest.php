<?php

namespace Tests\Feature\Security;

use App\Models\CocLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Support\LeaveTestHelpers;
use Tests\TestCase;

/** Task 1.2 / flaw S1: only HR and Admin can issue, edit or delete COC credits. */
class CocAccessTest extends TestCase
{
    use RefreshDatabase, LeaveTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLeaveTests();
        Notification::fake();
    }

    private function payload(User $for, $hours = 8): array
    {
        return [
            'user_id' => $for->id,
            'activity_name' => 'Barangay assessment',
            'activity_date' => '2026-11-20',
            'date_rendered' => '2026-11-20',
            'coc_earned' => $hours,
            'issuance' => 'Memo 2026-11',
        ];
    }

    public function test_employee_cannot_issue_coc_and_no_balance_changes(): void
    {
        $employee = $this->employee();

        $this->actingAs($employee)
            ->post(route('coc-logs.store'), $this->payload($employee, 40))
            ->assertForbidden();

        $this->assertSame(0.0, $this->balance($employee, 'overtime_balance'));
        $this->assertSame(0, CocLog::count());
    }

    public function test_supervisor_cannot_issue_coc(): void
    {
        $supervisor = User::factory()->supervisor()->create();
        $employee = $this->employee();

        $this->actingAs($supervisor)
            ->post(route('coc-logs.store'), $this->payload($employee))
            ->assertForbidden();

        $this->assertSame(0, CocLog::count());
    }

    public function test_employee_cannot_edit_or_delete_coc(): void
    {
        $employee = $this->employee(['overtime_balance' => 8]);
        $log = CocLog::factory()->for($employee)->create(['coc_earned' => 8]);

        $this->actingAs($employee)
            ->put(route('coc-logs.update', $log), ['activity_name' => 'x', 'activity_date' => '2026-11-20', 'coc_earned' => 40])
            ->assertForbidden();

        $this->actingAs($employee)
            ->delete(route('coc-logs.destroy', $log))
            ->assertForbidden();

        $this->assertEquals(8, $log->fresh()->coc_earned);
        $this->assertSame(8.0, $this->balance($employee, 'overtime_balance'));
    }

    public function test_hr_can_issue_coc(): void
    {
        $hr = User::factory()->hr()->create();
        $employee = $this->employee();

        $this->actingAs($hr)
            ->post(route('coc-logs.store'), $this->payload($employee, 8))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame(8.0, $this->balance($employee, 'overtime_balance'));
        $this->assertSame($hr->id, CocLog::firstOrFail()->created_by);
    }

    public function test_admin_can_issue_coc(): void
    {
        $admin = User::factory()->admin()->create();
        $employee = $this->employee();

        $this->actingAs($admin)
            ->post(route('coc-logs.store'), $this->payload($employee, 4.5))
            ->assertSessionHasNoErrors();

        $this->assertSame(4.5, $this->balance($employee, 'overtime_balance'));
    }

    public function test_hr_coc_edits_and_deletion_preserve_the_original_credit(): void
    {
        $hr = User::factory()->hr()->create();
        $employee = $this->employee();
        $this->actingAs($hr)->post(route('coc-logs.store'), $this->payload($employee, 8))->assertSessionHasNoErrors();
        $log = $employee->cocLogs()->sole();
        $this->put(route('coc-logs.update', $log), $this->payload($employee, 9.25))->assertSessionHasNoErrors();
        $this->assertSame(9.25, $this->balance($employee, 'overtime_balance'));
        $this->delete(route('coc-logs.destroy', $log))->assertRedirect();
        $this->assertSame(0.0, $this->balance($employee, 'overtime_balance'));
        foreach (['COC issued' => 8, 'COC credit corrected' => 1.25, 'COC log deleted' => -9.25] as $reason => $amount) {
            $this->assertDatabaseHas('leave_ledger', ['source_id' => $log->id, 'user_id' => $employee->id, 'reason' => $reason, 'amount' => $amount]);
        }
    }

    public function test_coc_hours_must_be_a_number_between_half_an_hour_and_forty(): void
    {
        $hr = User::factory()->hr()->create();
        $employee = $this->employee();

        foreach (['abc', 0, -8, 41, 1000] as $bad) {
            $this->actingAs($hr)
                ->post(route('coc-logs.store'), $this->payload($employee, $bad))
                ->assertSessionHasErrors('coc_earned');
        }

        $this->assertSame(0.0, $this->balance($employee, 'overtime_balance'));
    }

    public function test_coc_must_be_issued_to_an_existing_user(): void
    {
        $hr = User::factory()->hr()->create();

        $this->actingAs($hr)
            ->post(route('coc-logs.store'), ['user_id' => 99999] + $this->payload($hr))
            ->assertSessionHasErrors('user_id');
    }

    public function test_monthly_limit_counts_hours_already_used_in_the_rendered_month(): void
    {
        $employee = $this->employee();
        $this->actingAs(User::factory()->hr()->create());
        CocLog::factory()->for($employee)->create([
            'date_rendered' => '2026-11-04', 'coc_earned' => 0, 'consumed' => 39.5,
        ]);
        $this->post(route('coc-logs.store'), $this->payload($employee, 1))->assertSessionHasErrors('coc_earned');
        $this->post(route('coc-logs.store'), $this->payload($employee, 0.5))->assertSessionHasNoErrors();
        $log = $employee->cocLogs()->latest('id')->firstOrFail();
        $this->assertSame('2026-11-20', $log->date_rendered->toDateString());
        $this->assertSame('2027-11-20 00:00', $log->expires_at->copy()->timezone('Asia/Manila')->format('Y-m-d H:i'));
        $this->put(route('coc-logs.update', $log), $this->payload($employee, 1))->assertSessionHasErrors('coc_earned');
        $this->assertEquals(0.5, $log->fresh()->issued_hours);
    }

    public function test_unused_limit_excludes_overdue_coc_and_allows_the_exact_limit(): void
    {
        $employee = $this->employee(['overtime_balance' => 124]);
        $this->actingAs(User::factory()->hr()->create());
        foreach (['2026-08-01', '2026-09-01', '2026-10-01'] as $date) {
            CocLog::factory()->for($employee)->create(['date_rendered' => $date, 'coc_earned' => 39.5]);
        }
        CocLog::factory()->for($employee)->create(['coc_earned' => 5.5, 'expires_at' => now()->subDay()]);

        $this->post(route('coc-logs.store'), $this->payload($employee, 2))->assertSessionHasErrors('coc_earned');
        $this->post(route('coc-logs.store'), $this->payload($employee, 1.5))->assertSessionHasNoErrors();
        $this->assertEquals(120, $employee->cocLogs()->available()->sum('coc_earned'));
        $this->artisan('coc:expire')->assertSuccessful();
        $this->assertSame(120.0, $this->balance($employee, 'overtime_balance'));
    }

    public function test_rendered_date_is_required_and_cannot_be_future_or_already_expired(): void
    {
        $employee = $this->employee();
        $this->actingAs(User::factory()->hr()->create());
        foreach ([null, '2026-12-02', '2025-11-20'] as $date) {
            $this->post(route('coc-logs.store'), array_replace($this->payload($employee), ['date_rendered' => $date]))
                ->assertSessionHasErrors('date_rendered');
        }
        $this->assertDatabaseCount('coc_logs', 0);
    }
}
