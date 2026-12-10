<?php

namespace App\Services;

use App\Exceptions\LeaveActionException;
use App\Models\Leave;
use App\Models\OvertimeRequest;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The single place where a leave or CTO request gives back or takes its days/hours
 * after filing (Phase 1: flaws B1, B2, B3, B4, B5).
 *
 * Every public method:
 *  - runs in one database transaction,
 *  - locks the OWNER's user row (never the logged-in user's) and re-reads the request,
 *  - checks the request's current state before touching a balance, so repeating an
 *    action (double click, back button, crafted request) never refunds twice.
 *
 */
class LeaveRequestService
{
    public function __construct(private LeaveBalanceService $balances, private MonthlyUnpaidLeave $unpaidLeave)
    {
    }

    /**
     * Leave types whose days are deducted at filing, and the balance column(s)
     * they are deducted from. Other types are checked at filing but not deducted,
     * so they are never refunded either.
     */
    public const HELD_COLUMNS = [
        'Vacation Leave' => ['vacation_leave_balance'],
        'Sick Leave' => ['sick_leave_balance'],
        'Special Privilege Leave' => ['special_privilege_leave'],
        'Wellness Leave' => ['wellness_leave_balance'],
    ];

    /** Balance that must be available to file (or edit to) a type that is not deducted. */
    public const CHECKED_COLUMNS = [
        'Maternity Leave' => 'maternity_leave',
        'Paternity Leave' => 'paternity_leave',
        'Solo Parent Leave' => 'solo_parent_leave',
        'Study Leave' => 'study_leave',
        '10-Day VAWC Leave' => 'vawc_leave',
        'Rehabilitation Privilege' => 'rehabilitation_leave',
        'Special Leave Benefits for Women Leave' => 'special_leave_benefit',
        'Special Emergency Leave' => 'special_emergency_leave',
    ];

    // ------------------------------------------------------------------ Leave

    public function file(User $user, array $attributes, array $violations): Leave
    {
        return DB::transaction(function () use ($user, $attributes, $violations) {
            $owner = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $leave = $owner->leaves()->create([
                ...$attributes,
                'signature' => $attributes['signature'] ?? $owner->signature_path,
                'vacation_balance_before' => $owner->vacation_leave_balance,
                'sick_balance_before' => $owner->sick_leave_balance,
            ]);
            $this->deduct($owner, $leave, $leave->leave_type, (float) $leave->days_applied);
            if ($attributes['signature'] !== null) {
                $owner->update(['signature_path' => $attributes['signature']]);
            }
            foreach ($violations as $violation) {
                $leave->violations()->create($violation + ['user_id' => $owner->id]);
            }
            return $leave;
        });
    }

    public function approve(Leave $leave, array $attributes): void
    {
        DB::transaction(function () use ($leave, $attributes) {
            [$owner, $locked] = $this->lockLeave($leave);
            if (! $locked->holdsBalance()) {
                throw new LeaveActionException('This leave request is '.$locked->status.' and cannot be approved.');
            }
            if (array_key_exists('approved_days_without_pay', $attributes)) {
                $attributes['approved_unpaid_days_by_month'] = $this->unpaidLeave->approvalAllocation(
                    $locked, (float) $attributes['approved_days_without_pay'],
                    isset($attributes['approved_days_with_pay']) ? (float) $attributes['approved_days_with_pay'] : null,
                );
            }
            if ($locked->leave_type === 'Mandatory Leave') {
                if ($locked->mandatory_approval_year === null) {
                    $this->refundLegacyMandatoryHold($owner, $locked);
                    $year = now('Asia/Manila')->year;
                    $this->balances->applyMandatoryLeave($owner, $locked, $year, false, auth()->user());
                    $locked->mandatory_approval_year = $year;
                }
            } else {
                $this->commitLeave($owner, $locked);
            }
            $locked->update($attributes);
            $leave->setRawAttributes($locked->getAttributes(), true);
        });
    }

    private function commitLeave(User $owner, Leave $leave): void
    {
        foreach ($this->leaveAccounts($leave->leave_type) as $account) {
            $this->balances->commit($owner, $account, $leave, auth()->user());
        }
    }

    /** Owner cancels. Days go back to the owner once; status becomes cancelled. */
    public function cancel(Leave $leave): void
    {
        DB::transaction(function () use ($leave) {
            [$owner, $locked] = $this->lockLeave($leave);

            if (! $locked->holdsBalance()) {
                throw new LeaveActionException('This leave request is already '.strtolower($locked->status).' and cannot be cancelled.');
            }

            $this->refund($owner, $locked);
            $locked->update(['status' => 'cancelled']);
            $leave->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /** Owner restores a cancelled request. Days are taken again once. */
    public function restore(Leave $leave): void
    {
        DB::transaction(function () use ($leave) {
            [$owner, $locked] = $this->lockLeave($leave);

            if ($locked->status !== 'cancelled') {
                throw new LeaveActionException('Only a cancelled leave request can be restored.');
            }

            foreach (['admin_status', 'hr_status', 'supervisor_status'] as $field) {
                if (strtolower((string) $locked->{$field}) === 'rejected') {
                    throw new LeaveActionException('This leave request was rejected and cannot be restored. Please file a new request.');
                }
            }

            $this->deduct($owner, $locked, $locked->leave_type, (float) $locked->days_applied);
            if ($locked->hr_status === 'approved') {
                if ($locked->leave_type === 'Mandatory Leave') {
                    $year = (int) ($locked->mandatory_approval_year ?? now('Asia/Manila')->year);
                    $this->balances->applyMandatoryLeave($owner, $locked, $year, false, auth()->user());
                    $locked->mandatory_approval_year = $year;
                } else {
                    $this->commitLeave($owner, $locked);
                }
            }
            $locked->update(['status' => $locked->hr_status === 'approved' ? 'approved' : 'pending']);
            $leave->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * Owner withdraws a request nobody has acted on (replaces hard delete, flaw B4).
     * The row is kept as cancelled so the record is not lost.
     */
    public function withdraw(Leave $leave): void
    {
        DB::transaction(function () use ($leave) {
            [$owner, $locked] = $this->lockLeave($leave);

            if (! $locked->isAwaitingFirstAction()) {
                throw new LeaveActionException('Only a pending request that no approver has acted on can be withdrawn. Use Cancel instead.');
            }

            $this->refund($owner, $locked);
            $locked->update(['status' => 'cancelled']);
            $leave->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * An approver rejects (Admin, HR or Supervisor, flaw B5). Days go back to the
     * owner if the request still held them, then $attributes are saved.
     */
    public function reject(Leave $leave, array $attributes): void
    {
        DB::transaction(function () use ($leave, $attributes) {
            [$owner, $locked] = $this->lockLeave($leave);

            if ($locked->holdsBalance()) {
                $this->refund($owner, $locked);
            }

            $locked->update($attributes + ['status' => 'rejected']);
            $leave->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * Owner edits a request nobody has acted on (flaw B3). The old days are
     * returned to the old type, then the new days are checked and taken from the
     * new type. If the new balance is not enough, nothing changes.
     */
    public function update(Leave $leave, array $attributes): void
    {
        DB::transaction(function () use ($leave, $attributes) {
            [$owner, $locked] = $this->lockLeave($leave);

            if (! $locked->isAwaitingFirstAction()) {
                throw new LeaveActionException('This request can no longer be edited because an approver has already acted on it.');
            }

            $newType = $attributes['leave_type'] ?? $locked->leave_type;
            $newDays = (float) ($attributes['days_applied'] ?? $locked->days_applied);

            $this->refund($owner, $locked);
            $this->deduct($owner, $locked, $newType, $newDays);

            $locked->update($attributes);
            $leave->setRawAttributes($locked->getAttributes(), true);
        });
    }

    // -------------------------------------------------------------------- CTO

    public function fileCto(User $user, array $attributes): OvertimeRequest
    {
        return DB::transaction(function () use ($user, $attributes) {
            $owner = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $available = (float) $owner->cocLogs()->available()->sum('coc_earned');
            $hours = (float) $attributes['working_hours_applied'];
            if ($available < $hours) {
                throw new LeaveActionException('You cannot apply for more than your available COC balance ('.$available.' hours).');
            }
            // The cached balance includes overdue entries until the expiry command posts them.
            $this->balances->reconcileCto($owner, (float) $owner->cocLogs()->where('is_expired', false)->sum('coc_earned'));
            $cto = $owner->overtimeRequests()->create([
                ...$attributes,
                'signature' => $attributes['signature'] ?? $owner->signature_path,
                'total_earned_cocs' => $available,
                'used_cocs' => $hours,
                'remaining_cocs' => $available - $hours,
            ]);
            $this->deductHours($owner, $cto, $hours);
            if ($attributes['signature'] !== null) {
                $owner->update(['signature_path' => $attributes['signature']]);
            }
            return $cto;
        });
    }

    public function approveCto(OvertimeRequest $cto, array $attributes): void
    {
        DB::transaction(function () use ($cto, $attributes) {
            [$owner, $locked] = $this->lockCto($cto);
            if (! $locked->holdsBalance()) {
                throw new LeaveActionException('This CTO request is cancelled or rejected and cannot be approved.');
            }
            $this->balances->commit($owner, 'CTO', $locked, auth()->user());
            $locked->update($attributes);
            $cto->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /** Owner cancels a CTO. Hours go back once (flaw B2). */
    public function cancelCto(OvertimeRequest $cto): void
    {
        DB::transaction(function () use ($cto) {
            [$owner, $locked] = $this->lockCto($cto);

            if (! $locked->holdsBalance()) {
                throw new LeaveActionException('This CTO request is already cancelled or rejected.');
            }

            $this->refundHours($owner, $locked);
            $locked->update(['status' => 'cancelled']);
            $cto->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /** Owner restores a cancelled CTO. Hours are taken again once. */
    public function restoreCto(OvertimeRequest $cto): void
    {
        DB::transaction(function () use ($cto) {
            [$owner, $locked] = $this->lockCto($cto);

            if ($locked->status !== 'cancelled') {
                throw new LeaveActionException('Only a cancelled CTO request can be restored.');
            }

            if (strtolower((string) $locked->admin_status) === 'rejected' || strtolower((string) $locked->hr_status) === 'rejected') {
                throw new LeaveActionException('This CTO request was rejected and cannot be restored. Please file a new request.');
            }

            $this->deductHours($owner, $locked, (float) $locked->working_hours_applied);
            if ($locked->hr_status === 'approved') {
                $this->balances->commit($owner, 'CTO', $locked, auth()->user());
            }
            $locked->update(['status' => $locked->hr_status === 'approved' ? 'approved' : 'pending']);
            $cto->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /** Owner withdraws a CTO nobody has acted on. Row kept as cancelled. */
    public function withdrawCto(OvertimeRequest $cto): void
    {
        DB::transaction(function () use ($cto) {
            [$owner, $locked] = $this->lockCto($cto);

            if (! $locked->isAwaitingFirstAction()) {
                throw new LeaveActionException('Only a pending CTO request that no approver has acted on can be withdrawn. Use Cancel instead.');
            }

            $this->refundHours($owner, $locked);
            $locked->update(['status' => 'cancelled']);
            $cto->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /** Admin or HR rejects a CTO. Hours go back if still held, then $attributes are saved. */
    public function rejectCto(OvertimeRequest $cto, array $attributes): void
    {
        DB::transaction(function () use ($cto, $attributes) {
            [$owner, $locked] = $this->lockCto($cto);

            if ($locked->holdsBalance()) {
                $this->refundHours($owner, $locked);
            }

            $locked->update($attributes);
            $cto->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /** Owner changes the dates/hours of a CTO nobody has acted on. */
    public function updateCto(OvertimeRequest $cto, array $attributes): void
    {
        DB::transaction(function () use ($cto, $attributes) {
            [$owner, $locked] = $this->lockCto($cto);

            if (! $locked->isAwaitingFirstAction()) {
                throw new LeaveActionException('This CTO request can no longer be edited because an approver has already acted on it.');
            }

            $this->refundHours($owner, $locked);
            $this->deductHours($owner, $locked, (float) ($attributes['working_hours_applied'] ?? $locked->working_hours_applied));

            $locked->update($attributes);
            $cto->setRawAttributes($locked->getAttributes(), true);
        });
    }

    // --------------------------------------------------------------- helpers

    /** @return array{0: User, 1: Leave} */
    private function lockLeave(Leave $leave): array
    {
        $owner = User::whereKey($leave->user_id)->lockForUpdate()->firstOrFail();
        $locked = Leave::whereKey($leave->getKey())->lockForUpdate()->firstOrFail();

        return [$owner, $locked];
    }

    /** @return array{0: User, 1: OvertimeRequest} */
    private function lockCto(OvertimeRequest $cto): array
    {
        $owner = User::whereKey($cto->user_id)->lockForUpdate()->firstOrFail();
        $locked = OvertimeRequest::whereKey($cto->getKey())->lockForUpdate()->firstOrFail();

        return [$owner, $locked];
    }

    private function leaveAccounts(string $type): array
    {
        return array_keys(array_intersect(LeaveBalanceService::COLUMNS, self::HELD_COLUMNS[$type] ?? []));
    }

    private function refund(User $owner, Leave $leave): void
    {
        if ($leave->leave_type === 'Mandatory Leave') {
            if ($leave->mandatory_legacy_hold_year !== null) {
                $this->refundLegacyMandatoryHold($owner, $leave);
            } elseif ($leave->mandatory_approval_year !== null) {
                $this->balances->applyMandatoryLeave($owner, $leave, (int) $leave->mandatory_approval_year, true, auth()->user());
            }
            return;
        }

        foreach ($this->leaveAccounts($leave->leave_type) as $account) {
            $this->balances->returnRequestBalance($owner, $account, $leave, (float) $leave->days_applied, auth()->user());
        }
    }

    private function refundLegacyMandatoryHold(User $owner, Leave $leave): void
    {
        if ($leave->mandatory_legacy_hold_year === null) {
            return;
        }

        // Unwind the original dual hold once before applying the approval-year rule.
        $this->balances->returnRequestBalance($owner, 'Vacation Leave', $leave, (float) $leave->days_applied, auth()->user());
        $this->balances->applyMandatoryLeave($owner, $leave, (int) $leave->mandatory_legacy_hold_year, true, auth()->user());
        $leave->mandatory_legacy_hold_year = null;
    }

    private function deduct(User $owner, Leave $leave, string $type, float $days): void
    {
        if ($type === 'Mandatory Leave') {
            return;
        }

        if (isset(self::HELD_COLUMNS[$type])) {
            foreach ($this->leaveAccounts($type) as $account) {
                $this->balances->hold($owner, $account, $leave, $days, auth()->user());
            }
            return;
        }

        $column = self::CHECKED_COLUMNS[$type] ?? null;
        if ($column === null || (float) $owner->{$column} < $days) {
            throw new LeaveActionException("You do not have enough balance for {$type}.");
        }
    }

    private function refundHours(User $owner, OvertimeRequest $cto): void
    {
        $hours = (float) $cto->working_hours_applied;
        if ($hours === 0.0) {
            return;
        }

        $allocations = DB::table('cto_coc_allocations')->where('overtime_request_id', $cto->id)->pluck('hours', 'coc_log_id');
        if ($allocations->isEmpty()) {
            $allocations = $this->legacyCtoAllocations($owner, $hours);
        }
        if (round((float) $allocations->sum(), 2) !== $hours) {
            throw new LeaveActionException('The recorded COC allocation does not match the request. Please ask HR to check the COC log.');
        }

        $logs = $owner->cocLogs()->whereKey($allocations->keys()->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $expired = 0.0;
        foreach ($allocations as $id => $allocated) {
            $log = $logs->get($id);
            $allocated = (float) $allocated;
            if (! $log || $allocated > $log->consumed) {
                throw new LeaveActionException('The COC allocation could not be returned. Please ask HR to check the COC log.');
            }
            $log->consumed = round($log->consumed - $allocated, 2);
            if ($log->canReturnHours()) {
                $log->coc_earned = round($log->coc_earned + $allocated, 2);
            } else {
                $expired += $allocated;
            }
            $log->save();
        }
        DB::table('cto_coc_allocations')->where('overtime_request_id', $cto->id)->delete();
        $this->balances->returnRequestBalance($owner, 'CTO', $cto, $hours, auth()->user(), round($expired, 2));
    }

    /** Return older requests against hours unclaimed by recorded allocations. */
    private function legacyCtoAllocations(User $owner, float $hours): Collection
    {
        $remaining = $hours;
        $allocations = collect();

        $logs = $owner->cocLogs()
            ->where('consumed', '>', 0)
            ->orderBy('expires_at', 'desc')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->get();

        $reserved = DB::table('cto_coc_allocations')->whereIn('coc_log_id', $logs->modelKeys())
            ->groupBy('coc_log_id')->selectRaw('coc_log_id, SUM(hours) AS total')->pluck('total', 'coc_log_id');
        foreach ($logs as $log) {
            if ($remaining <= 0) {
                break;
            }

            $available = round($log->consumed - (float) $reserved->get($log->id, 0), 2);
            if ($available > 0) {
                $back = min($remaining, $available);
                $allocations->put($log->id, $back);
                $remaining = round($remaining - $back, 2);
            }
        }

        if ($remaining > 0.0001) {
            throw new LeaveActionException('The hours could not be returned to this employee\'s COC entries. Please ask HR to check the COC log.');
        }

        return $allocations;
    }

    /** Take CTO hours from the oldest unexpired COC entries first. */
    private function deductHours(User $owner, OvertimeRequest $cto, float $hours): void
    {
        if ($hours === 0.0) {
            return;
        }

        $logs = $owner->cocLogs()->available()
            ->orderBy('expires_at', 'asc')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($logs->sum(fn ($log) => (float) $log->coc_earned) + 0.0001 < $hours) {
            throw new LeaveActionException('You do not have enough COC balance for this CTO request.');
        }

        $remaining = $hours;

        foreach ($logs as $log) {
            if ($remaining <= 0) {
                break;
            }

            $take = min($remaining, (float) $log->coc_earned);
            $log->coc_earned = round($log->coc_earned - $take, 2);
            $log->consumed = round($log->consumed + $take, 2);
            $log->save();
            DB::table('cto_coc_allocations')->insert([
                'overtime_request_id' => $cto->id,
                'coc_log_id' => $log->id,
                'hours' => $take,
            ]);
            $remaining = round($remaining - $take, 2);
        }

        $this->balances->hold($owner, 'CTO', $cto, $hours, auth()->user());
    }
}
