<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\LeaveBalanceService;
use Illuminate\Console\Command;

class OpenLeaveBalances extends Command
{
    protected $signature = 'ledger:opening-balances';
    protected $description = 'Record opening entries from balances already reconciled by HR';

    public function handle(LeaveBalanceService $balances): int
    {
        foreach (User::select('id')->lazyById() as $user) {
            $balances->openBalances($user);
        }
        $this->info('Opening balances recorded.');
        return self::SUCCESS;
    }
}
