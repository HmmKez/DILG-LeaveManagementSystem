<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\LeaveBalanceService;
use App\Models\CocLog;

class ExpireCocLogs extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'coc:expire';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Process expired COC logs and deduct remaining balance from users overtime';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(LeaveBalanceService $balances): int
    {
        foreach (CocLog::dueToExpire()->lazyById() as $log) {
            $balances->expireCocLog($log);
        }

        $this->info('Expired COC logs processed successfully.');
        return self::SUCCESS;
    }
}