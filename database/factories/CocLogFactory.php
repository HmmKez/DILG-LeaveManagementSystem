<?php
namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class CocLogFactory extends Factory
{
    public function definition(): array
    {
        return ['user_id' => User::factory(), 'created_by' => User::factory()->hr(), 'activity_name' => 'Activity', 'activity_date' => now()->toDateString(), 'coc_earned' => 8, 'issuance' => 'Test' ];
    }
}
