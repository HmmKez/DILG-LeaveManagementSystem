<?php
namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class OvertimeRequestFactory extends Factory
{
    public function definition(): array
    {
        return ['user_id' => User::factory(), 'date_filed' => now()->toDateString(), 'working_hours_applied' => 8, 'signature' => 'signatures/test.png', 'inclusive_dates' => now()->toDateString()];
    }
}
