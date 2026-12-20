<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CocActivity extends Model
{
    protected $fillable = [
        'created_by',
        'activity_name',
        'activity_date',
        'issuance',
        'attachments',
    ];

    protected $casts = [
        'activity_date' => 'date',
        'attachments' => 'array',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function cocLogs()
    {
        return $this->hasMany(CocLog::class);
    }
}
