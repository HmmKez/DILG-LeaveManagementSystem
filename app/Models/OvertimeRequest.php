<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OvertimeRequest extends Model
{
    use HasFactory;
    protected $fillable = [
        'user_id',
        'date_filed',
        'working_hours_applied',
        'signature',
        'inclusive_dates',
        'approved_days',
        'disapproval_reason',
        'earned_hours',
        'continuous_days_count',
        'week_start_date',
        'total_weekly_hours',
        'overtime_rate',
        'hr_officer_id',
        'supervisor_id',
        'supervisor_status',
        'hr_status',
        'admin_status',
        'status',
        'cto_type',
        'total_earned_cocs',
        'used_cocs',
        'remaining_cocs',
        'coc_remarks'
    ];

    /**
     * Get the user who filed the overtime request.
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the supervisor who reviewed the request.
     */
    public function supervisor()
    {
        return $this->belongsTo(User::class, 'supervisor_id');
    }

    /**
     * Get the HR officer who reviewed the request.
     */
    public function hrOfficer()
    {
        return $this->belongsTo(User::class, 'hr_officer_id');
    }

    /**
     * Check if the request is approved.
     */
    public function isApproved()
    {
        return $this->status === 'approved';
    }

    /**
     * Check if the request is rejected.
     */
    public function isRejected()
    {
        return $this->status === 'rejected';
    }

    /**
     * Check if the request is pending.
     */
    public function isPending()
    {
        return $this->status === 'pending';
    }

    public function canBeCancelled(): bool
    {
        return in_array(strtolower($this->status), ['pending', 'waiting for supervisor'], true)
            && strtolower((string) $this->hr_status) !== 'approved'
            && !in_array('rejected', array_map('strtolower', [
                (string) $this->admin_status, (string) $this->hr_status, (string) $this->supervisor_status,
            ]), true);
    }

    /**
     * Get the formatted date filed.
     */
    public function getFormattedDateFiledAttribute()
    {
        return \Carbon\Carbon::parse($this->date_filed)->format('F d, Y');
    }

    /**
     * Scope to filter overtime requests that exceed the weekly 40-hour limit.
     */
    public function scopeExceedsWeeklyLimit($query, $userId, $weekStart)
    {
        return $query->where('user_id', $userId)
                     ->where('week_start_date', $weekStart)
                     ->sum('working_hours_applied') > 40;
    }

    /**
     * Scope to check if an employee has worked continuously beyond the allowed days.
     */
    public function scopeExceedsContinuousDays($query, $userId)
    {
        return $query->where('user_id', $userId)
                     ->where('continuous_days_count', '>', 5);
    }
}
