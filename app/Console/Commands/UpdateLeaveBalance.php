<?php

namespace App\Console\Commands;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class UpdateLeaveBalance extends Command
{
    private const MONTHLY_DAYS = 1.25;

    protected $signature = 'leave:update-balance
        {--period= : Verified missing credit month (YYYY-MM)}
        {--user= : Employee account ID for a verified missing credit}';

    protected $description = 'Credit 1.25 vacation and 1.25 sick leave days once per eligible account and month';

    public function handle(): int
    {
        $currentPeriod = CarbonImmutable::now()->startOfMonth();
        $requestedPeriod = $this->option('period');
        $requestedUser = $this->option('user');

        if ($requestedPeriod !== null || $requestedUser !== null) {
            return $this->recoverVerifiedCredit($requestedPeriod, $requestedUser, $currentPeriod);
        }

        $start = DB::table('monthly_leave_credit_settings')->where('id', 1)->value('automatic_start_period');
        if ($start === null) {
            $this->error('Monthly credit start period has not been configured.');

            return self::FAILURE;
        }

        $credited = 0;
        $failed = 0;

        for ($period = CarbonImmutable::parse($start); $period->lte($currentPeriod); $period = $period->addMonth()) {
            $periodDate = $period->toDateString();

            User::query()
                ->where(function ($query) use ($period) {
                    $query->whereNull('created_at')->orWhere('created_at', '<=', $period);
                })
                ->whereNotExists(function ($query) use ($periodDate) {
                    $query->selectRaw('1')->from('monthly_leave_credits')
                        ->whereColumn('monthly_leave_credits.user_id', 'users.id')
                        ->where('period', $periodDate);
                })
                ->select('id')
                ->chunkById(200, function ($users) use ($periodDate, &$credited, &$failed) {
                    foreach ($users as $user) {
                        try {
                            if ($this->creditUser($user->id, $periodDate)) {
                                $credited++;
                            }
                        } catch (Throwable $exception) {
                            $failed++;
                            Log::error('Monthly leave credit failed.', [
                                'user_id' => $user->id,
                                'period' => $periodDate,
                                'exception' => $exception,
                            ]);
                        }
                    }
                });
        }

        $this->info("Monthly leave credits: {$credited} credited (1.25 vacation and 1.25 sick days each), {$failed} failed.");
        if ($credited > 0 || $failed > 0) {
            Log::info('Monthly leave credit run completed.', [
                'credited' => $credited,
                'failed' => $failed,
                'vacation_days_per_credit' => self::MONTHLY_DAYS,
                'sick_days_per_credit' => self::MONTHLY_DAYS,
            ]);
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function recoverVerifiedCredit(?string $period, ?string $userId, CarbonImmutable $currentPeriod): int
    {
        if (!preg_match('/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D', $period ?? '')
            || filter_var($userId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            $this->error('Supply both --period=YYYY-MM and --user=ACCOUNT_ID for a verified missing credit.');

            return self::FAILURE;
        }

        $date = CarbonImmutable::parse($period . '-01');
        if ($date->gt($currentPeriod)) {
            $this->error('Credits cannot be issued for a future month.');

            return self::FAILURE;
        }

        if (!User::whereKey($userId)->exists()) {
            $this->error('Employee account not found.');

            return self::FAILURE;
        }

        if ($this->creditUser((int) $userId, $date->toDateString())) {
            $this->info('Verified missing credit posted (1.25 vacation and 1.25 sick days).');
        } else {
            $this->info('Credit already recorded or account removed.');
        }

        return self::SUCCESS;
    }

    private function creditUser(int $userId, string $period): bool
    {
        return DB::transaction(function () use ($userId, $period) {
            $user = User::query()->lockForUpdate()->find($userId);
            if (!$user || DB::table('monthly_leave_credits')->where('user_id', $userId)->where('period', $period)->exists()) {
                return false;
            }

            DB::table('users')->where('id', $userId)->incrementEach([
                'vacation_leave_balance' => self::MONTHLY_DAYS,
                'sick_leave_balance' => self::MONTHLY_DAYS,
            ], ['updated_at' => now()]);

            DB::table('monthly_leave_credits')->insert([
                'user_id' => $userId,
                'period' => $period,
                'vacation_days' => self::MONTHLY_DAYS,
                'sick_days' => self::MONTHLY_DAYS,
                'created_at' => now(),
            ]);

            return true;
        }, 3);
    }
}
