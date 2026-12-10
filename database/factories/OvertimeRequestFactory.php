<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\OvertimeRequest>
 *
 * Creating a CTO request through the factory does NOT deduct COC hours.
 */
class OvertimeRequestFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'date_filed' => now(),
            'working_hours_applied' => 8,
            'signature' => 'signatures/test.png',
            'inclusive_dates' => now()->addDays(7)->toDateString(),
            'cto_type' => 'wholeday',
            'status' => 'pending',
            'admin_status' => 'pending',
            'hr_status' => 'pending',
            'supervisor_status' => 'pending',
        ];
    }

    public function approved(): static
    {
        return $this->state(fn () => [
            'status' => 'approved',
            'admin_status' => 'Ready for Review',
            'hr_status' => 'approved',
            'supervisor_status' => 'approved',
        ]);
    }
}
