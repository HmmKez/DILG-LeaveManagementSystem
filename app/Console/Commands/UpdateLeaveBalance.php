<?php

namespace App\Console\Commands;

use App\Exceptions\LeaveActionException;
use App\Models\User;
use App\Services\LeaveBalanceService;
use App\Services\MonthlyLeaveCredit;
use App\Services\MonthlyUnpaidLeave;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class UpdateLeaveBalance extends Command
{
    protected $signature = 'leave:update-balance';
    protected $description = 'Post monthly vacation and sick leave credits using Table III';

    public function handle(LeaveBalanceService $balances, MonthlyUnpaidLeave $unpaidLeave): int
    {
        $postingMonth = now('Asia/Manila')->startOfMonth();
        $period = $postingMonth->format('Y-m');
        $earnedMonth = $postingMonth->copy()->subMonth();
        $failed = false;
        // Departed staff are removed through Users. The app has no separate employment-status field.
        foreach (User::where('role', 'employee')->select('id')->lazyById() as $employee) {
            try {
                DB::transaction(function () use ($employee, $balances, $unpaidLeave, $period, $earnedMonth) {
                    $owner = User::whereKey($employee->id)->where('role', 'employee')->lockForUpdate()->first();
                    if ($owner === null) {
                        return;
                    }
                    $posted = DB::table('leave_ledger')->where(['user_id' => $owner->id, 'entry_type' => 'CREDIT', 'period' => $period])
                        ->whereIn('leave_type', ['Vacation Leave', 'Sick Leave'])->count();
                    if ($posted === 2) {
                        return;
                    }

                    $unpaidDays = $unpaidLeave->daysFor($owner, $earnedMonth);
                    $earned = MonthlyLeaveCredit::earnedFor($unpaidDays);
                    $reason = sprintf('Table III credit for %s (%.3f approved unpaid days)', $earnedMonth->format('Y-m'), $unpaidDays);
                    $balances->credit($owner, 'Vacation Leave', $earned, $reason, $period);
                    $balances->credit($owner, 'Sick Leave', $earned, $reason, $period);
                }, 3);
            } catch (LeaveActionException $e) {
                $this->error('Employee '.$employee->id.': '.$e->getMessage());
                $failed = true;
            }
        }
        if ($failed) {
            return self::FAILURE;
        }

        DB::table('scheduled_job_runs')->insert([
            'job' => 'leave:update-balance', 'status' => 'completed', 'period' => $period, 'finished_at' => now(),
        ]);
        $this->info('Monthly leave credits processed for '.$period.'.');
        return self::SUCCESS;
    }
}
