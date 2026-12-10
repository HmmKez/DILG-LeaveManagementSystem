<?php

namespace App\Services;

class MonthlyLeaveCredit
{
    // Table III, indexed by half-days without pay. Values are in thousandths of a day.
    private const TABLE_III = [
        1250, 1229, 1208, 1188, 1167, 1146, 1125, 1104, 1083, 1063,
        1042, 1021, 1000, 979, 958, 938, 917, 896, 875, 854,
        833, 813, 792, 771, 750, 729, 708, 687, 667, 646,
        625, 604, 583, 562, 542, 521, 500, 479, 458, 437,
        417, 396, 375, 354, 333, 312, 292, 271, 250, 229,
        208, 187, 167, 146, 125, 104, 83, 62, 42, 21, 0,
    ];

    public static function earnedFor(float $unpaidDays): float
    {
        $unpaidDays = round(max(0, min(30, $unpaidDays)), 3);
        $halfDays = $unpaidDays * 2;
        if ($halfDays === floor($halfDays)) {
            return self::TABLE_III[(int) $halfDays] / 1000;
        }

        // Table III has half-day rows. Apply its 30-day rate to finer fractions.
        return round(1.25 * (30 - $unpaidDays) / 30, 3);
    }
}
