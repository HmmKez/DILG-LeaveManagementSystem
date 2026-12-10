<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state: an employee with no balances.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $first = fake()->firstName();
        $last = fake()->lastName();

        return [
            'name' => "$first $last",
            'first_name' => $first,
            'last_name' => $last,
            'gender' => 'Female',
            'department' => 'Administrative',
            'position' => 'Staff',
            'role' => 'employee',
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /** An employee with typical yearly balances. */
    public function withBalances(): static
    {
        return $this->state(fn (array $attributes) => [
            'vacation_leave_balance' => 10,
            'sick_leave_balance' => 10,
            'mandatory_leave_balance' => 5,
            'special_privilege_leave' => 3,
            'wellness_leave_balance' => 5,
            'overtime_balance' => 0,
        ]);
    }

    public function admin(): static
    {
        return $this->state(fn () => ['role' => 'admin']);
    }

    public function hr(): static
    {
        return $this->state(fn () => ['role' => 'hr']);
    }

    public function supervisor(): static
    {
        return $this->state(fn () => ['role' => 'supervisor']);
    }
}
