<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Leave>
 *
 * Note: creating a Leave through the factory does NOT touch the owner's balance.
 * Use the filing route (or LeaveRequestService) when a test needs the days held.
 */
class LeaveFactory extends Factory
{
    public function definition(): array
    {
        $start = now()->addDays(10)->startOfWeek(); // a Monday

        return [
            'user_id' => User::factory(),
            'leave_type' => 'Vacation Leave',
            'leave_details' => json_encode([]),
            'start_date' => $start->toDateString(),
            'end_date' => $start->copy()->addDay()->toDateString(),
            'days_applied' => 2,
            'commutation' => false,
            'date_filing' => now(),
            'signature' => 'signatures/test.png',
            'leave_files' => json_encode([]),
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
            'admin_status' => 'approved',
            'hr_status' => 'approved',
            'supervisor_status' => 'approved',
        ]);
    }
}
