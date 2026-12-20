<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class MonthlyLeaveCreditTest extends TestCase
{
    use RefreshDatabase;

    private function setPeriod(string $date, string $start): void
    {
        $this->travelTo(\Carbon\Carbon::parse($date));
        DB::table('monthly_leave_credit_settings')->where('id', 1)->update([
            'automatic_start_period' => $start,
        ]);
        Log::spy();
    }

    private function employee(string $createdAt = '2026-12-01', string $role = 'employee'): User
    {
        return User::factory()->create([
            'role' => $role,
            'created_at' => $createdAt,
            'vacation_leave_balance' => 10,
            'sick_leave_balance' => 5,
        ]);
    }

    private function assertBalances(User $user, float $vacation, float $sick): void
    {
        $user->refresh();
        $this->assertEquals($vacation, $user->vacation_leave_balance);
        $this->assertEquals($sick, $user->sick_leave_balance);
    }

    public function test_credits_all_existing_roles_once_with_a_monthly_record(): void
    {
        $this->setPeriod('2027-01-01 00:00:00', '2027-01-01');
        $users = collect(['employee', 'admin', 'hr', 'supervisor'])
            ->map(fn ($role) => $this->employee(role: $role));

        $this->artisan('leave:update-balance')->assertSuccessful();
        $this->artisan('leave:update-balance')->assertSuccessful();

        foreach ($users as $user) {
            $this->assertBalances($user, 11.25, 6.25);
            $this->assertDatabaseHas('monthly_leave_credits', [
                'user_id' => $user->id,
                'period' => '2027-01-01',
                'vacation_days' => 1.25,
                'sick_days' => 1.25,
            ]);
        }
        $this->assertDatabaseCount('monthly_leave_credits', 4);
    }

    public function test_missed_months_are_recovered_without_crediting_before_account_creation(): void
    {
        $this->setPeriod('2027-03-20', '2027-01-01');
        $existing = $this->employee();
        $new = $this->employee('2027-02-15');

        $this->artisan('leave:update-balance')->assertSuccessful();
        $this->artisan('leave:update-balance')->assertSuccessful();

        $this->assertBalances($existing, 13.75, 8.75);
        $this->assertBalances($new, 11.25, 6.25);
        $this->assertDatabaseCount('monthly_leave_credits', 4);
        $this->assertDatabaseHas('monthly_leave_credits', [
            'user_id' => $new->id, 'period' => '2027-03-01',
        ]);
    }

    public function test_failed_credit_rolls_back_and_other_employees_continue_then_retry(): void
    {
        $this->setPeriod('2027-01-05', '2027-01-01');
        $first = $this->employee();
        $failing = $this->employee();
        $last = $this->employee();

        DB::unprepared("
            CREATE TRIGGER simulated_credit_failure
            BEFORE INSERT ON monthly_leave_credits
            WHEN NEW.user_id = {$failing->id}
            BEGIN
                SELECT RAISE(ABORT, 'Simulated monthly credit failure');
            END
        ");

        $this->artisan('leave:update-balance')->assertFailed();

        $this->assertBalances($first, 11.25, 6.25);
        $this->assertBalances($failing, 10, 5);
        $this->assertBalances($last, 11.25, 6.25);
        $this->assertDatabaseCount('monthly_leave_credits', 2);

        DB::unprepared('DROP TRIGGER simulated_credit_failure');
        $this->artisan('leave:update-balance')->assertSuccessful();
        $this->assertBalances($first, 11.25, 6.25);
        $this->assertBalances($failing, 11.25, 6.25);
        $this->assertBalances($last, 11.25, 6.25);
        $this->assertDatabaseCount('monthly_leave_credits', 3);
    }

    public function test_rollout_does_not_automatically_recredit_historical_months_and_targeted_recovery_is_safe(): void
    {
        $this->setPeriod('2027-01-20', '2027-02-01');
        $affected = $this->employee();
        $other = $this->employee();

        $this->artisan('leave:update-balance')->assertSuccessful();
        $this->assertDatabaseCount('monthly_leave_credits', 0);

        $options = ['--period' => '2027-01', '--user' => (string) $affected->id];
        $this->artisan('leave:update-balance', $options)->assertSuccessful();
        $this->artisan('leave:update-balance', $options)->assertSuccessful();

        $this->assertBalances($affected, 11.25, 6.25);
        $this->assertBalances($other, 10, 5);
        $this->assertDatabaseCount('monthly_leave_credits', 1);
    }

    public function test_invalid_or_future_recovery_is_refused(): void
    {
        $this->setPeriod('2027-01-20', '2027-02-01');
        $user = $this->employee();

        $this->artisan('leave:update-balance', ['--period' => '2027-01'])->assertFailed();
        $this->artisan('leave:update-balance', ['--user' => (string) $user->id])->assertFailed();
        $this->artisan('leave:update-balance', [
            '--period' => '2027-13', '--user' => (string) $user->id,
        ])->assertFailed();
        $this->artisan('leave:update-balance', [
            '--period' => '2027-02', '--user' => (string) $user->id,
        ])->assertFailed();
        $this->assertBalances($user, 10, 5);
        $this->assertDatabaseCount('monthly_leave_credits', 0);
    }
}
