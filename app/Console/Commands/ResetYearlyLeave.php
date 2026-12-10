<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\LeaveBalanceService;
use Illuminate\Console\Command;

class ResetYearlyLeave extends Command
{
    protected $signature = 'leave:reset-yearly';
    protected $description = 'Reset mandatory, special privilege and wellness leave and clear annual leave counters';

    public function handle(LeaveBalanceService $balances): int
    {
        $year = now('Asia/Manila')->format('Y');
        foreach (User::select('id')->lazyById() as $user) {
            $balances->resetAnnualEntitlements($user, $year);
        }
        $this->info('Annual leave reset processed for '.$year.'.');
        return self::SUCCESS;
    }
}
