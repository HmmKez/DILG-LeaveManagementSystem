<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('The demo seeder requires APP_ENV=local or testing.');
        }

        $password = getenv('LMS_DEMO_PASSWORD') ?: $this->command?->secret('Choose a password for the fictional demo accounts (at least 12 characters)');

        if (! is_string($password) || strlen($password) < 12) {
            throw new RuntimeException('The demo password must be at least 12 characters.');
        }

        DB::transaction(function () use ($password): void {
            foreach (['employee', 'hr', 'supervisor', 'admin'] as $role) {
                $email = $role.'@lms.test';

                if (User::where('email', $email)->exists()) {
                    throw new RuntimeException('Demo accounts already exist. Use a new local test database.');
                }

                User::factory()->withBalances()->create([
                    'name' => ucfirst($role).' Demo',
                    'first_name' => ucfirst($role),
                    'last_name' => 'Demo',
                    'email' => $email,
                    'role' => $role,
                    'password' => $password,
                ]);
            }

            $this->call([HrSupervisorSeeder::class, YearlyHolidaysSeeder::class]);
        });
    }
}
