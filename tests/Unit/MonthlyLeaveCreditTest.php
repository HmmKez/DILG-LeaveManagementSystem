<?php

namespace Tests\Unit;

use App\Services\MonthlyLeaveCredit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MonthlyLeaveCreditTest extends TestCase
{
    public static function tableRows(): array
    {
        return [[0, 1.25], [0.5, 1.229], [1, 1.208], [1.5, 1.188], [6, 1.0], [10, 0.833],
            [13.5, 0.687], [15, 0.625], [16.5, 0.562], [19.5, 0.437], [28.5, 0.062], [30, 0.0],
            [31, 0.0], [0.25, 1.24]];
    }

    #[DataProvider('tableRows')]
    public function test_credit_matches_table_iii(float $unpaidDays, float $earned): void
    {
        $this->assertSame($earned, MonthlyLeaveCredit::earnedFor($unpaidDays));
    }
}
