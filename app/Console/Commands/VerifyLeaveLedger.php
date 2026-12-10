<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\LeaveBalanceService;
use Illuminate\Console\Command;

class VerifyLeaveLedger extends Command
{
    protected $signature = 'ledger:verify';
    protected $description = 'Compare cached employee balances with the signed ledger totals';

    public function handle(LeaveBalanceService $balances): int
    {
        $matched = true;
        foreach (User::select('id')->lazyById() as $user) {
            foreach ($balances->discrepancies($user) as $type => $difference) {
                $this->error(sprintf('User %d, %s, cached minus ledger = %+.3f', $user->id, $type, $difference));
                $matched = false;
            }
        }
        if ($matched) {
            $this->info('All balances match the ledger.');
        }
        return $matched ? self::SUCCESS : self::FAILURE;
    }
}
