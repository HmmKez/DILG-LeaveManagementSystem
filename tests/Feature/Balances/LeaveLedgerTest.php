<?php

namespace Tests\Feature\Balances;

use App\Exceptions\LeaveActionException;
use App\Models\CocLog;
use App\Models\Leave;
use App\Models\User;
use App\Services\LeaveBalanceService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LeaveLedgerTest extends TestCase
{
    use RefreshDatabase;

    public static function editors(): array
    {
        return [['hr', 'hr.employee-balances.update'], ['admin', 'employee-balances.update']];
    }

    #[DataProvider('editors')]
    public function test_balance_form_records_only_changed_accounts_and_rejects_stale_edits(string $role, string $route): void
    {
        $employee = User::factory()->withBalances()->create()->refresh();
        $actor = User::factory()->create(['role' => $role]);
        $original = $employee->only(array_diff(LeaveBalanceService::COLUMNS, ['overtime_balance']));
        $form = array_merge($original, ['sick_leave_balance' => '8.125', 'vacation_leave_balance' => '12.375', 'expected' => $original]);
        $url = route($route, $employee);
        $this->actingAs($actor)->get(route(str_replace('.update', '.index', $route)))
            ->assertOk()->assertSee('name="reason" required', false)->assertSee('data-balance-owner="'.$employee->id.'"', false);
        $this->putJson($url, $form)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->assertDatabaseCount('leave_ledger', 0);

        $form['reason'] = 'Reconciled paper card';
        $this->putJson($url, $form)->assertOk()->assertJsonPath('success', true);
        foreach (['Sick Leave' => -1.875, 'Vacation Leave' => 2.375] as $type => $delta) {
            $this->assertDatabaseHas('leave_ledger', [
                'user_id' => $employee->id, 'created_by' => $actor->id, 'leave_type' => $type,
                'entry_type' => 'ADJUST', 'amount' => $delta, 'reason' => $form['reason'],
            ]);
        }
        // Place the conflict after an earlier changed field; the entire save must roll back.
        $form['expected']['vacation_leave_balance'] = 12.375;
        $form['vacation_leave_balance'] = 13;
        $this->putJson($url, $form)->assertUnprocessable()->assertJsonValidationErrors('sick_leave_balance');
        $this->assertEquals(12.375, $employee->refresh()->vacation_leave_balance);
        $this->assertEquals(8.125, $employee->sick_leave_balance);
        $this->assertDatabaseCount('leave_ledger', 2);
    }

    public function test_request_holds_commits_and_reversals_can_be_retried(): void
    {
        $balances = app(LeaveBalanceService::class);
        $owner = User::factory()->withBalances()->create();
        $leave = Leave::factory()->for($owner)->create();
        $otherLeave = Leave::factory()->for($owner)->create();
        $type = 'Vacation Leave';

        $balances->hold($owner, $type, $leave, 1.125);
        $balances->hold($owner, $type, $leave, 1.125);
        $balances->release($owner, $type, $otherLeave);
        $balances->reverse($owner, $type, $leave);
        $this->assertEquals(8.875, $owner->refresh()->vacation_leave_balance);
        $balances->release($owner, $type, $leave);
        $balances->release($owner, $type, $leave);
        $this->assertEquals(10, $owner->refresh()->vacation_leave_balance);

        $balances->hold($owner, $type, $leave, 2.75);
        $balances->commit($owner, $type, $leave);
        $balances->commit($owner, $type, $leave);
        $balances->release($owner, $type, $leave);
        $this->assertEquals(7.25, $owner->refresh()->vacation_leave_balance);
        $balances->reverse($owner, $type, $leave);
        $balances->reverse($owner, $type, $leave);
        $this->assertEquals(10, $owner->refresh()->vacation_leave_balance);
        $this->assertSame(['HOLD', 'RELEASE', 'HOLD', 'RELEASE', 'DEBIT', 'RELEASE'],
            DB::table('leave_ledger')->where('source_id', $leave->id)->orderBy('id')->pluck('entry_type')->all());
        $this->assertEquals(0, DB::table('leave_ledger')->sum('amount'));
    }

    public function test_period_postings_are_unique_and_overdraws_are_atomic(): void
    {
        $owner = User::factory()->withBalances()->create();
        $balances = app(LeaveBalanceService::class);
        foreach ([1, 2] as $run) {
            $balances->credit($owner, 'Vacation Leave', 1.25, 'Monthly credit', '2026-12');
            $balances->forfeit($owner, 'Vacation Leave', 0.125, 'Test forfeiture', '2026');
            $balances->expire($owner, 'Vacation Leave', 0.5, 'Test expiry', '2026-12');
        }
        try {
            $balances->hold($owner, 'Vacation Leave', Leave::factory()->for($owner)->create(), 15);
            $this->fail('An insufficient balance should refuse the hold.');
        } catch (LeaveActionException $e) {
            $this->assertStringContainsString('Insufficient', $e->getMessage());
        }
        $this->assertEquals(10.625, $owner->refresh()->vacation_leave_balance);
        $this->assertDatabaseCount('leave_ledger', 3);
    }

    public function test_opening_balances_include_prior_activity_and_reruns_preserve_discrepancies(): void
    {
        $owner = User::factory()->withBalances()->create();
        app(LeaveBalanceService::class)->credit($owner, 'Vacation Leave', 1.25, 'Monthly credit', '2026-12');
        $this->artisan('ledger:opening-balances')->assertSuccessful();
        $this->artisan('ledger:opening-balances')->assertSuccessful();
        $this->assertDatabaseCount('leave_ledger', count(LeaveBalanceService::COLUMNS) + 1);
        $this->assertDatabaseHas('leave_ledger', ['leave_type' => 'Vacation Leave', 'amount' => 10, 'reason' => 'Opening balance']);
        $this->assertDatabaseHas('leave_ledger', ['leave_type' => 'CTO', 'amount' => 0, 'reason' => 'Opening balance']);
        $this->artisan('ledger:verify')->assertSuccessful();

        $owner->update(['vacation_leave_balance' => 12]);
        $this->artisan('ledger:opening-balances')->assertSuccessful();
        $this->artisan('ledger:verify')
            ->expectsOutput("User {$owner->id}, Vacation Leave, cached minus ledger = +0.750")->assertFailed();
        $this->assertEquals(12, $owner->refresh()->vacation_leave_balance);
    }

    public function test_monthly_credits_run_once_per_employee_per_manila_month(): void
    {
        $employee = User::factory()->withBalances()->create();
        $admin = User::factory()->withBalances()->admin()->create();
        $this->travelTo(\Carbon\Carbon::parse('2026-11-30 16:01:00', 'UTC'));
        $this->artisan('leave:update-balance')->assertSuccessful();
        $this->artisan('leave:update-balance')->assertSuccessful();
        $this->assertEquals(11.25, $employee->refresh()->vacation_leave_balance);
        $this->assertEquals(11.25, $employee->sick_leave_balance);
        $this->assertEquals(10, $admin->refresh()->vacation_leave_balance);
        $this->assertDatabaseCount('leave_ledger', 2);
        $this->assertDatabaseHas('leave_ledger', ['user_id' => $employee->id, 'entry_type' => 'CREDIT', 'period' => '2026-12']);
    }

    public function test_expiring_partly_used_coc_records_only_remaining_hours_once(): void
    {
        $owner = User::factory()->create(['overtime_balance' => 2.75]);
        $log = CocLog::factory()->for($owner)->create(['coc_earned' => 2.75, 'consumed' => 4, 'expires_at' => now()->subDay()]);
        $this->artisan('ledger:opening-balances')->assertSuccessful();
        $this->artisan('coc:expire')->assertSuccessful();
        $this->artisan('coc:expire')->assertSuccessful();
        $this->assertEquals(4, $log->refresh()->consumed);
        $this->assertEquals(0, $log->coc_earned);
        $this->assertTrue($log->is_expired);
        $this->assertDatabaseCount('leave_ledger', 2 * count(LeaveBalanceService::COLUMNS) + 1);
        $this->assertDatabaseHas('leave_ledger', ['source_id' => $log->id, 'entry_type' => 'EXPIRE', 'amount' => -2.75]);
        $this->artisan('ledger:verify')->assertSuccessful();
    }

    public function test_annual_reset_keeps_later_activity_when_the_command_is_retried(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-31 16:05:00', 'UTC'));
        $owner = User::factory()->create([
            'wellness_leave_balance' => 1, 'special_privilege_leave' => 0,
            'special_leave_taken' => 2, 'solo_parent_leave_taken' => 4,
        ]);
        $this->artisan('leave:reset-yearly')->assertSuccessful();
        $this->assertEquals(5, $owner->refresh()->wellness_leave_balance);
        $this->assertEquals(3, $owner->special_privilege_leave);
        $this->assertEquals(0, $owner->special_leave_taken);
        $this->assertEquals(0, $owner->solo_parent_leave_taken);
        $this->assertDatabaseHas('leave_ledger', ['user_id' => $owner->id, 'entry_type' => 'ADJUST', 'period' => 'annual-2027']);

        app(LeaveBalanceService::class)->hold($owner, 'Wellness Leave', Leave::factory()->for($owner)->create(), 1);
        $this->artisan('leave:reset-yearly')->assertSuccessful();
        $this->artisan('leave:reset-balances')->assertSuccessful();
        $this->assertEquals(4, $owner->refresh()->wellness_leave_balance);
        $this->assertDatabaseCount('leave_ledger', 3);
    }

    public static function mutations(): array
    {
        return [['update'], ['delete'], ['duplicate period']];
    }

    #[DataProvider('mutations')]
    public function test_database_protects_ledger_history(string $mutation): void
    {
        $owner = User::factory()->create();
        app(LeaveBalanceService::class)->credit($owner, 'Vacation Leave', 1.25, 'Monthly credit', '2026-12');
        $entries = DB::table('leave_ledger');
        $this->expectException(QueryException::class);
        match ($mutation) {
            'update' => $entries->update(['amount' => 0]),
            'delete' => $entries->delete(),
            'duplicate period' => $entries->insert((array) $entries->select(['user_id', 'leave_type', 'amount', 'reason', 'period', 'entry_type'])->first()),
        };
    }
}
