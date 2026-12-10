<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\CocLog>
 *
 * In coc_logs, `coc_earned` holds the hours still AVAILABLE on the entry and
 * `consumed` the hours already used from it. Creating a log through the factory
 * does NOT change the user's overtime_balance.
 */
class CocLogFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'created_by' => User::factory()->hr(),
            'activity_name' => 'Provincial assessment',
            'activity_date' => now()->subDays(3)->toDateString(),
            'coc_earned' => 8,
            'consumed' => 0,
            'issuance' => 'Memo 2026-01',
            'certification_coc' => now(),
            'expires_at' => now()->addYear(),
            'is_expired' => false,
        ];
    }
}
