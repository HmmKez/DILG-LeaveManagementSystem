<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\LeaveBalanceService;
use Illuminate\Console\Command;

class ResetLeaveBalances extends Command
{
    protected $signature = 'leave:reset-balances';
    protected $description = 'Reset wellness leave to five days for the current year';

    public function handle(LeaveBalanceService $balances): int
    {
        $year = now('Asia/Manila')->format('Y');
        foreach (User::select('id')->lazyById() as $user) {
            $balances->resetWellness($user, $year);
        }
        $this->info('Annual leave reset processed for '.$year.'.');
        return self::SUCCESS;
    }
}
