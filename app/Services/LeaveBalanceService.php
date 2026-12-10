<?php

namespace App\Services;

use App\Exceptions\LeaveActionException;
use App\Models\CocLog;
use App\Models\Leave;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class LeaveBalanceService
{
    // Each account represents one cached column.
    public const COLUMNS = [
        'Vacation Leave' => 'vacation_leave_balance',
        'Mandatory Leave' => 'mandatory_leave_balance',
        'Sick Leave' => 'sick_leave_balance',
        'Special Privilege Leave' => 'special_privilege_leave',
        'Wellness Leave' => 'wellness_leave_balance',
        ...LeaveRequestService::CHECKED_COLUMNS,
        'CTO' => 'overtime_balance',
    ];

    public function hold(User $user, string $type, Model $source, float $amount, ?User $actor = null): void
    {
        $this->positive($amount);
        $this->transition($user, $type, $source, 'HOLD', $amount, $actor);
    }

    public function release(User $user, string $type, Model $source, ?User $actor = null): void
    {
        $this->transition($user, $type, $source, 'RELEASE', null, $actor);
    }

    public function commit(User $user, string $type, Model $source, ?User $actor = null): void
    {
        $this->transition($user, $type, $source, 'DEBIT', null, $actor);
    }

    public function reverse(User $user, string $type, Model $source, ?User $actor = null): void
    {
        $this->transition($user, $type, $source, 'REVERSE', null, $actor);
    }

    public function returnRequestBalance(User $user, string $type, Model $source, float $legacyAmount, ?User $actor, float $expired = 0): void
    {
        $this->transition($user, $type, $source, 'RETURN', $legacyAmount, $actor, $expired);
    }

    private function transition(User $user, string $type, Model $source, string $operation, ?float $amount, ?User $actor, float $expired = 0): void
    {
        if (! $source->exists || (int) $source->user_id !== (int) $user->id) {
            throw new InvalidArgumentException('The request must belong to the balance owner.');
        }

        $this->withOwner($user, function (User $owner) use ($type, $source, $operation, $amount, $actor, $expired) {
            $last = DB::table('leave_ledger')->where('user_id', $owner->id)->where('leave_type', $type)
                ->where('source_type', $source->getMorphClass())->where('source_id', $source->getKey())
                ->whereIn('entry_type', ['HOLD', 'DEBIT', 'RELEASE'])->orderByDesc('id')->lockForUpdate()->first();

            if ($operation === 'HOLD') {
                if ($last && $last->entry_type !== 'RELEASE') {
                    if ($last->entry_type === 'HOLD' && (float) $last->amount === -$amount) {
                        return;
                    }
                    throw new LeaveActionException('The request already has a hold or debit on this balance.');
                }
                $this->post($owner, $type, 'HOLD', -$amount, 'Request held', $actor, $source);
                return;
            }

            if ($operation === 'RETURN') {
                if ($last?->entry_type !== 'RELEASE') {
                    $this->post($owner, $type, 'RELEASE', $last ? -(float) $last->amount : $amount,
                        match ($last?->entry_type) {
                            'HOLD' => 'Hold released',
                            'DEBIT' => 'Debit reversed',
                            default => 'Balance returned for a request filed before the ledger',
                        }, $actor, $source);
                    if ($expired > 0) {
                        $this->post($owner, $type, 'EXPIRE', -$expired, 'COC expired during CTO allocation', $actor, $source);
                    }
                }
                return;
            }

            $required = $operation === 'REVERSE' ? 'DEBIT' : 'HOLD';
            if ($last?->entry_type !== $required) {
                return;
            }

            $held = -(float) $last->amount;
            if ($operation === 'DEBIT') {
                // Converting a hold to a debit has no effect on available balance.
                $this->append($owner, $type, 'RELEASE', $held, 'Hold released', $actor, $source);
                $this->append($owner, $type, 'DEBIT', -$held, 'Request committed', $actor, $source);
                return;
            }
            $this->post($owner, $type, 'RELEASE', $held, $operation === 'REVERSE' ? 'Debit reversed' : 'Hold released', $actor, $source);
        });
    }

    public function reconcileCto(User $user, float $available): void
    {
        $this->withOwner($user, function (User $owner) use ($available) {
            $delta = round($available - (float) $owner->overtime_balance, 2);
            if ($delta != 0) {
                $this->post($owner, 'CTO', 'ADJUST', $delta, 'Reconciled available COC before CTO filing', null);
            }
        });
    }

    public function recordCocChange(CocLog $log, string $entry, float $delta, string $reason, ?User $actor = null): void
    {
        $this->withOwner($log->user, function (User $owner) use ($log, $entry, $delta, $reason, $actor) {
            $change = max(round($delta, 2), -(float) $owner->overtime_balance);
            if ($change != 0) {
                $this->post($owner, 'CTO', $entry, $change, $reason, $actor, $log);
            }
        });
    }

    public function expireCocLog(CocLog $log): void
    {
        DB::transaction(function () use ($log) {
            User::whereKey($log->user_id)->lockForUpdate()->firstOrFail();
            $locked = CocLog::whereKey($log->id)->lockForUpdate()->first();
            if (! $locked || $locked->is_expired || $locked->expires_at === null || $locked->expires_at->isFuture()) {
                return;
            }
            $this->recordCocChange($locked, 'EXPIRE', -$locked->coc_earned, 'COC expired');
            // Keep used hours available for legacy CTO cancellation and reconciliation.
            $locked->update(['is_expired' => true, 'coc_earned' => 0]);
        });
    }

    public function credit(User $user, string $type, float $amount, string $reason, ?string $period = null, ?User $actor = null): void
    {
        // Keep a period marker even when an employee earns zero days.
        if ($amount !== 0.0 || $period === null) {
            $this->positive($amount);
        }
        $this->periodEntry($user, $type, 'CREDIT', $amount, $reason, $period, $actor);
    }

    public function forfeit(User $user, string $type, float $amount, string $reason, ?string $period = null, ?User $actor = null): void
    {
        $this->positive($amount);
        $this->periodEntry($user, $type, 'FORFEIT', -$amount, $reason, $period, $actor);
    }

    public function expire(User $user, string $type, float $amount, string $reason, ?string $period = null, ?User $actor = null): void
    {
        $this->positive($amount);
        $this->periodEntry($user, $type, 'EXPIRE', -$amount, $reason, $period, $actor);
    }

    private function periodEntry(User $user, string $type, string $entry, float $delta, string $reason, ?string $period, ?User $actor): void
    {
        $this->withOwner($user, function (User $owner) use ($type, $entry, $delta, $reason, $period, $actor) {
            if ($period !== null && DB::table('leave_ledger')->where([
                'user_id' => $owner->id, 'leave_type' => $type, 'entry_type' => $entry, 'period' => $period,
            ])->exists()) {
                return;
            }
            $this->post($owner, $type, $entry, $delta, $reason, $actor, period: $period);
        });
    }

    /** Certify the submitted balances together and record the signed change to each account. */
    public function adjust(User $user, array $targets, string $reason, User $actor, array $expected = []): void
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('A reason is required to adjust balances.');
        }
        $this->withOwner($user, function (User $owner) use ($targets, $reason, $actor, $expected) {
            if (array_key_exists('mandatory_leave_balance', $targets)) {
                $this->openMandatoryAllowance($owner, now('Asia/Manila')->year);
            }
            foreach ($targets as $column => $target) {
                $type = array_search($column, self::COLUMNS, true);
                if ($type === false) {
                    throw new InvalidArgumentException('Unknown balance column.');
                }
                $current = (float) $owner->{$column};
                if (isset($expected[$column]) && (float) $expected[$column] !== $current) {
                    throw ValidationException::withMessages([$column => 'Balances have changed. Reload the employee and review the adjustment.']);
                }
                $delta = round((float) $target - $current, 3);
                if ($delta != 0) {
                    $this->post($owner, $type, 'ADJUST', $delta, $reason, $actor);
                }
            }
            $owner->certification_leave = now();
        });
    }

    /** Establish the reconciled starting point once, including accounts with zero balance. */
    public function openBalances(User $user): void
    {
        $this->withOwner($user, function (User $owner) {
            $opened = DB::table('leave_ledger')->where('user_id', $owner->id)
                ->where('entry_type', 'ADJUST')->where('period', 'opening')->pluck('leave_type')->all();
            foreach ($this->differences($owner) as $type => $difference) {
                if (in_array($type, $opened, true)) {
                    continue;
                }
                $this->append($owner, $type, 'ADJUST', $difference, 'Opening balance', null, period: 'opening');
            }
        });
    }

    public function resetAnnualEntitlements(User $user, string $year): void
    {
        DB::transaction(function () use ($user, $year) {
            $this->resetMandatoryAllowance($user, (int) $year);
            $this->resetWellness($user, $year);
            $this->withOwner($user, function (User $owner) use ($year) {
                if ($this->hasAnnualReset($owner, 'Special Privilege Leave', $year)) {
                    return;
                }
                $this->post($owner, 'Special Privilege Leave', 'ADJUST', 3.0 - (float) $owner->special_privilege_leave,
                    'Annual special privilege leave reset', null, period: 'annual-'.$year);
                $owner->special_leave_taken = 0;
                $owner->solo_parent_leave_taken = 0;
            });
        }, 3);
    }

    public function resetWellness(User $user, string $year): void
    {
        $this->withOwner($user, function (User $owner) use ($year) {
            if ($this->hasAnnualReset($owner, 'Wellness Leave', $year)) {
                return;
            }
            $this->post($owner, 'Wellness Leave', 'ADJUST', round(5.0 - (float) $owner->wellness_leave_balance, 3),
                'Annual wellness leave reset', null, period: 'annual-'.$year);
        });
    }

    public function resetMandatoryAllowance(User $user, int $year): void
    {
        $this->withOwner($user, fn (User $owner) => $this->openMandatoryAllowance($owner, $year));
    }

    private function openMandatoryAllowance(User $owner, int $year): void
    {
        $previous = (int) ($owner->mandatory_leave_year ?? $owner->created_at?->copy()->timezone('Asia/Manila')->year ?? $year);
        if ($previous < $year) {
            $remaining = (float) $owner->mandatory_leave_balance;
            if ($remaining > 0) {
                $this->post($owner, 'Mandatory Leave', 'EXPIRE', -$remaining, 'Unused mandatory leave expired', null, allowanceYear: $previous);
            }
            $this->post($owner, 'Mandatory Leave', 'CREDIT', 5, 'Annual mandatory leave allowance', null,
                period: 'annual-'.$year, allowanceYear: $year);
        }
        $owner->mandatory_leave_year = max($previous, $year);
    }

    public function applyMandatoryLeave(User $user, Leave $leave, int $year, bool $refund, ?User $actor): void
    {
        $days = (float) $leave->days_applied;
        if ($days <= 0) {
            throw new LeaveActionException('Mandatory Leave must include at least one working day.');
        }
        $this->withOwner($user, function (User $owner) use ($leave, $year, $refund, $actor, $days) {
            $this->openMandatoryAllowance($owner, now('Asia/Manila')->year);
            $entry = $refund ? 'RELEASE' : 'DEBIT';
            $delta = $refund ? $days : -$days;
            $reason = $refund ? 'Mandatory leave returned to its original allowance' : 'Mandatory leave charged to its approval allowance';
            if ($year === (int) $owner->mandatory_leave_year) {
                $this->post($owner, 'Mandatory Leave', $entry, $delta, $reason, $actor, $leave, allowanceYear: $year);
            } else {
                $this->append($owner, 'Mandatory Leave', $entry, $delta, $reason, $actor, $leave, allowanceYear: $year, affectsBalance: false);
            }
        });
    }

    private function hasAnnualReset(User $owner, string $type, string $year): bool
    {
        return DB::table('leave_ledger')->where([
            'user_id' => $owner->id, 'leave_type' => $type, 'entry_type' => 'ADJUST', 'period' => 'annual-'.$year,
        ])->exists();
    }

    /** The signed difference between each cached balance and its ledger under the same lock. */
    public function discrepancies(User $user): array
    {
        return DB::transaction(function () use ($user) {
            $owner = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            return array_filter($this->differences($owner));
        });
    }

    private function differences(User $owner): array
    {
        $totals = DB::table('leave_ledger')->where('user_id', $owner->id)->where('affects_balance', true)->groupBy('leave_type')
            ->selectRaw('leave_type, SUM(amount) AS total')->pluck('total', 'leave_type');
        $differences = [];
        foreach (self::COLUMNS as $type => $column) {
            $differences[$type] = round((float) $owner->{$column} - (float) ($totals[$type] ?? 0), 3);
        }
        return $differences;
    }

    private function withOwner(User $user, callable $action): void
    {
        DB::transaction(function () use ($user, $action) {
            $owner = User::whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $action($owner);
            if ($owner->isDirty()) {
                $owner->save();
            }
        }, 3);
    }

    private function positive(float $amount): void
    {
        if (! is_finite($amount) || $amount <= 0) {
            throw new InvalidArgumentException('Amount must be positive.');
        }
    }

    private function post(User $owner, string $type, string $entry, float $delta, string $reason, ?User $actor, ?Model $source = null, ?string $period = null, ?int $allowanceYear = null): void
    {
        $column = self::COLUMNS[$type] ?? throw new InvalidArgumentException('Unknown leave account.');
        $scale = match ($column) {
            'overtime_balance' => 2,
            'vacation_leave_balance', 'sick_leave_balance', 'mandatory_leave_balance', 'wellness_leave_balance' => 3,
            default => 0,
        };
        if (! is_finite($delta) || round($delta, $scale) !== $delta) {
            throw new InvalidArgumentException('Amount exceeds the precision of this balance.');
        }
        $balance = round((float) $owner->{$column} + $delta, $scale);
        if ($balance < 0) {
            throw new LeaveActionException("Insufficient balance for {$type}.");
        }
        $max = match ($scale) { 3 => 99999.999, 2 => 999999.99, default => 2147483647 };
        if ($balance > $max) {
            throw new InvalidArgumentException('Amount exceeds the capacity of this balance.');
        }
        $this->append($owner, $type, $entry, $delta, $reason, $actor, $source, $period, $allowanceYear);
        $owner->{$column} = $balance;
    }

    private function append(User $owner, string $type, string $entry, float $delta, string $reason, ?User $actor, ?Model $source = null, ?string $period = null, ?int $allowanceYear = null, bool $affectsBalance = true): void
    {
        DB::table('leave_ledger')->insert([
            'user_id' => $owner->id, 'leave_type' => $type, 'entry_type' => $entry, 'amount' => $delta,
            'reason' => $reason, 'created_by' => $actor?->id, 'period' => $period,
            'allowance_year' => $allowanceYear, 'affects_balance' => $affectsBalance,
            'source_type' => $source?->getMorphClass(), 'source_id' => $source?->getKey(), 'created_at' => now(),
        ]);
    }
}
