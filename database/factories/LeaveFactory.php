<?php
namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class LeaveFactory extends Factory
{
    public function definition(): array
    {
        return ['user_id' => User::factory(), 'start_date' => now()->toDateString(), 'end_date' => now()->toDateString(), 'date_filing' => now()->toDateString(), 'days_applied' => 1, 'signature' => 'signatures/test.png', 'leave_type' => 'Sick Leave'];
    }
}
