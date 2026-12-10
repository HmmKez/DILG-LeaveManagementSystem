<?php

namespace App\Console\Commands;

use App\Notifications\MonthlyLeaveCreditMissing;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class CheckMonthlyLeaveCredit extends Command
{
    protected $signature = 'leave:check-monthly-credit';

    protected $description = 'Notify the system owner when monthly leave credits have not completed';

    public function handle(): int
    {
        $today = now('Asia/Manila');
        if ($today->day < 2) {
            return self::SUCCESS;
        }

        $period = $today->format('Y-m');
        $result = Cache::lock('monthly-leave-credit-check:'.$period, 120)->get(function () use ($period) {
            $monitor = DB::table('scheduled_job_runs')->where('period', $period);
            $completed = (clone $monitor)->where(['job' => 'leave:update-balance', 'status' => 'completed'])->exists();
            $alerted = $monitor->where(['job' => 'leave:check-monthly-credit', 'status' => 'alerted'])->exists();
            if ($completed || $alerted) {
                return self::SUCCESS;
            }

            $address = config('mail.system_owner_address');
            if (! filter_var($address, FILTER_VALIDATE_EMAIL)) {
                $this->error('Monthly leave credits are missing for '.$period.'. Set SYSTEM_OWNER_EMAIL to enable alerts.');
                return self::FAILURE;
            }

            Notification::route('mail', $address)->notify(new MonthlyLeaveCreditMissing($period));
            DB::table('scheduled_job_runs')->insert([
                'job' => 'leave:check-monthly-credit', 'status' => 'alerted', 'period' => $period, 'finished_at' => now(),
            ]);
            return self::SUCCESS;
        });
        return $result === false ? self::SUCCESS : $result;
    }
}
