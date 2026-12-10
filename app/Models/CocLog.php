<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use App\Services\LeaveBalanceService;
use Carbon\CarbonImmutable;

class CocLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'created_by',
        'activity_name',
        'activity_date',
        'date_rendered',
        'issued_hours',
        'coc_earned',
        'consumed',
        'issuance',
        'certification_coc',
        'expires_at',
        'is_expired'
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'date_rendered' => 'immutable_date',
        'issued_hours' => 'float',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'is_expired' => 'boolean',
        // `consumed` holds the number of hours used from this entry. It used to be
        // cast to boolean, which turned 8 used hours into `true` (1) and broke every
        // refund that read it. Truthiness checks (status, scopes) behave the same.
        'consumed' => 'float',
        'coc_earned' => 'float',
    ];

    protected $appends = ['status'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by')->withDefault([
            'name' => 'Former issuer',
            'first_name' => 'Former',
            'last_name' => 'issuer',
        ]);
    }

    protected static function booted()
    {
        static::creating(function ($model) {
            $model->issued_hours ??= (float) $model->coc_earned + max(0, (float) $model->consumed);
            $model->expires_at ??= $model->date_rendered
                ? self::expiryFor($model->date_rendered->toDateString())
                : now()->timezone('Asia/Manila')->startOfDay()->addYear();
        });
    }

    public static function expiryFor(string $rendered): CarbonImmutable
    {
        return CarbonImmutable::parse($rendered, 'Asia/Manila')->startOfDay()
            ->addYearNoOverflow()->setTimezone(config('app.timezone'));
    }

    public function scopeAvailable($query)
    {
        return $query->where('is_expired', false)
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->where('coc_earned', '>', 0);
    }

    public function canReturnHours(): bool
    {
        return ! $this->is_expired && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function scopeDueToExpire($query)
    {
        return $query->where('is_expired', false)->where('expires_at', '<=', now());
    }

    public function checkExpiration(): void
    {
        app(LeaveBalanceService::class)->expireCocLog($this);
        $this->refresh();
    }

    public function getStatusAttribute()
    {
        if ($this->consumed) {
            return 'used';
        }
        if ($this->is_expired) {
            return 'expired';
        }
        return 'active';
    }

    public function scopeActive($query)
    {
        return $query->where('is_expired', false)
                    ->where('consumed', false)
                    ->where('expires_at', '>', now());
    }

    public function scopeUsable($query)
    {
        return $query->where('is_expired', false)
                    ->where('consumed', false);
    }

    public function markAsUsed()
    {
        if ($this->is_expired || $this->consumed) {
            throw new \Exception('Cannot use an expired or already consumed COC log');
        }

        DB::transaction(function () {
            $this->consumed = true;
            $this->save();
        });
    }
}
