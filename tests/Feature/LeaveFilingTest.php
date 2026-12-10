<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Support\LeaveTestHelpers;
use Tests\TestCase;

/** Phase 0 smoke test: an employee can file a leave and the days are held. */
class LeaveFilingTest extends TestCase
{
    use RefreshDatabase, LeaveTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLeaveTests();
    }

    public function test_employee_files_a_vacation_leave_and_days_are_held(): void
    {
        $user = $this->employee();

        $leave = $this->fileVacationLeave($user, 2);

        $this->assertSame('pending', $leave->status);
        $this->assertEquals(2, $leave->days_applied);
        $this->assertSame(8.0, $this->balance($user));
        $this->assertDatabaseHas('leave_ledger', [
            'user_id' => $user->id, 'leave_type' => 'Vacation Leave', 'entry_type' => 'HOLD',
            'source_id' => $leave->id, 'amount' => -2,
        ]);
    }

    public function test_new_signature_is_stored_on_the_private_disk(): void
    {
        $user = $this->employee();

        $leave = $this->fileVacationLeave($user, 1);

        Storage::disk('local')->assertExists($leave->signature);
        Storage::disk('public')->assertMissing($leave->signature);
    }
}
