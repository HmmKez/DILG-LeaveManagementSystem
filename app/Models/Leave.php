<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Leave extends Model
{
    use HasFactory;

    protected $fillable = ['user_id', 'start_date', 'end_date', 'reason', 'signature' , 'leave_type', 'leave_details', 'abroad_details', 'status', 'days_applied', 'commutation', 'salary_file', 'date_filing', 'disapproval_reason',
    'approved_days_with_pay',
    'approved_days_without_pay',
    'approved_unpaid_days_by_month',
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
    'hr_action_at'

];


    protected $casts = ['approved_unpaid_days_by_month' => 'array'];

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
    /**
     * Leave types whose attachments contain health information and are
     * visible to the owner and HR only (Data Privacy Act, CSC wellness rules).
     */
    public const CONFIDENTIAL_TYPES = [
        'Sick Leave',
        'Wellness Leave',
        'Maternity Leave',
        'Rehabilitation Privilege',
        'Special Leave Benefits for Women Leave',
        '10-Day VAWC Leave',
    ];

    /** True while no approver (Admin, HR or Supervisor) has acted on the request. */
    public function isAwaitingFirstAction(): bool
    {
        return strtolower((string) $this->status) === 'pending'
            && in_array($this->admin_status, [null, 'pending'], true)
            && in_array($this->hr_status, [null, 'pending'], true)
            && in_array($this->supervisor_status, [null, 'pending'], true);
    }

    /** True if the days filed for this request are currently taken from the balance. */
    public function holdsBalance(): bool
    {
        if (! in_array(strtolower((string) $this->status), ['pending', 'approved'], true)) {
            return false;
        }

        foreach (['admin_status', 'hr_status', 'supervisor_status'] as $field) {
            if (strtolower((string) $this->{$field}) === 'rejected') {
                return false;
            }
        }

        return true;
    }

    public function hasConfidentialAttachments(): bool
    {
        return in_array($this->leave_type, self::CONFIDENTIAL_TYPES, true);
    }

    /** @return list<string> stored paths of the uploaded attachments */
    public function attachmentPaths(): array
    {
        $files = is_array($this->leave_files)
            ? $this->leave_files
            : json_decode((string) $this->leave_files, true);

        return array_values(array_filter(is_array($files) ? $files : [], 'is_string'));
    }

    /** @return list<string> authenticated download URLs, in the same order as attachmentPaths() */
    public function attachmentUrls(): array
    {
        return array_map(
            fn ($index) => route('files.leave.attachment', [$this, $index]),
            array_keys($this->attachmentPaths())
        );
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