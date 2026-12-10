<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class YearlyHoliday extends Model
{
    public const CACHE_KEY = 'yearly-holidays';

    protected $fillable = ['name', 'date', 'type', 'repeats_annually'];

    protected static function booted(): void
    {
        static::saved(fn () => Cache::forget(self::CACHE_KEY));
        static::deleted(fn () => Cache::forget(self::CACHE_KEY));
    }

    protected $casts = [
        'date' => 'date',
        'repeats_annually' => 'boolean',
    ];
}
