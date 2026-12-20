<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Leave extends Model
{
    use \Illuminate\Database\Eloquent\Factories\HasFactory;
    protected $fillable = ['user_id', 'start_date', 'end_date', 'reason', 'signature' , 'leave_type', 'leave_details', 'abroad_details', 'status', 'days_applied', 'commutation', 'salary_file', 'date_filing', 'disapproval_reason',
    'approved_days_with_pay',
    'approved_days_without_pay',
    'others',
    'hr_officer_id',
    'hr_status',
    'leave_files',
    'admin_id',
    'admin_status',
    'supervisor_id',
    'supervisor_status',
    'vacation_balance_before',
    'sick_balance_before',
    'hr_status',
    'hr_action_at',
    'four_day_workweek',
    'requested_dates',
    'date_decisions',

];

    protected $casts = ['four_day_workweek' => 'boolean', 'requested_dates' => 'array', 'date_decisions' => 'array'];

    public static function balanceColumnsFor(string $type): array
    {
        return match ($type) {
            'Vacation Leave' => ['vacation_leave_balance'],
            'Mandatory Leave' => ['vacation_leave_balance', 'mandatory_leave_balance'],
            'Sick Leave' => ['sick_leave_balance'],
            'Wellness Leave' => ['wellness_leave_balance'],
            'Special Privilege Leave' => ['special_privilege_leave'],
            default => [],
        };
    }

    public static function creditDaysFor(float $days, bool $fourDayWorkweek): float
    {
        return round($days * ($fourDayWorkweek ? 1.25 : 1), 3);
    }

    public function creditDeduction(): float
    {
        return self::balanceColumnsFor($this->leave_type) === []
            ? 0.0
            : self::creditDaysFor($this->approvedDayCount(), (bool) $this->four_day_workweek);
    }

    public function reviewDates(): array
    {
        $dates = $this->requested_dates ?? app(\App\Services\YearlyHolidayService::class)->leaveDates(
            \Carbon\Carbon::parse($this->start_date),
            \Carbon\Carbon::parse($this->end_date),
            $this->leave_type
        );

        // Older applications may have been filed using a different holiday calendar.
        return count($dates) == $this->days_applied ? $dates : [];
    }

    public function approvedDayCount(): float
    {
        if ($this->date_decisions === null) {
            return (float) $this->days_applied;
        }

        return count(array_filter($this->date_decisions, fn ($decision) => $decision['status'] === 'approved'));
    }

    public function approvedDates(): array
    {
        return array_keys(array_filter($this->date_decisions ?? [], fn ($decision) => $decision['status'] === 'approved'));
    }

    public function hasPartialDateReview(): bool
    {
        return $this->date_decisions !== null && $this->approvedDayCount() < $this->days_applied;
    }

    public function absenceDays(): float
    {
        return $this->hasPartialDateReview()
            ? $this->approvedDayCount()
            : \Carbon\Carbon::parse($this->start_date)->diffInDays(\Carbon\Carbon::parse($this->end_date)) + 1;
    }

public function getDisplayStatusAttribute()
{
    if ($this->status === 'cancelled') {
        return 'cancelled';
    }

    if ($this->admin_status === 'approved' && $this->hr_status === 'pending') {
        return 'waiting';
    }

    if ($this->admin_status === 'rejected' || $this->hr_status === 'rejected' || $this->supervisor_status === 'rejected') {
        return 'rejected';
    }

    if ($this->hr_status === 'approved' && $this->supervisor_status === 'approved') {
        return 'approved';
    }

    return 'pending';
}
    public function holdsBalance(): bool
    {
        return in_array(strtolower($this->status), ['pending', 'approved'], true)
            && !in_array('rejected', array_map('strtolower', [
                $this->admin_status, $this->hr_status, $this->supervisor_status,
            ]), true);
    }

    public function canBeCancelled(): bool
    {
        return strtolower($this->status) === 'pending'
            && strtolower((string) $this->hr_status) !== 'approved'
            && $this->holdsBalance();
    }

    public function user() {
        return $this->belongsTo(User::class);
    }

    public function violations()
    {
        return $this->hasMany(LeaveViolation::class);
    }

    public function files()
    {
        return $this->hasMany(LeaveFile::class);
    }
}
