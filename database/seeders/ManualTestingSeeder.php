<?php

namespace Database\Seeders;

use App\Models\HRSupervisor;
use App\Models\User;
use App\Models\CocLog;
use Illuminate\Database\Seeder;

class ManualTestingSeeder extends Seeder
{
    public function run(): void
    {
        if (!app()->environment('manual') || config('database.connections.mysql.database') !== 'lms_updates_manual'
            || config('database.default') !== 'mysql') {
            throw new \RuntimeException('This seeder requires the isolated manual testing database.');
        }

        foreach (['employee', 'employee2', 'admin', 'hr', 'supervisor'] as $account) {
            $role = $account === 'employee2' ? 'employee' : $account;
            $email = $account . '@example.test';
            if (User::where('email', $email)->exists()) {
                continue;
            }

            User::factory()->create([
                'name' => ucfirst($account) . ' Demo',
                'first_name' => ucfirst($account),
                'middle_name' => 'Test',
                'last_name' => 'Demo',
                'email' => $email,
                'role' => $role,
                'employee_code' => 'TEST-' . strtoupper($account),
                'vacation_leave_balance' => 15,
                'sick_leave_balance' => 15,
                'mandatory_leave_balance' => 5,
                'wellness_leave_balance' => 5,
                'special_privilege_leave' => 3,
                'overtime_balance' => 0,
            ]);
        }

        $employee = User::where('email', 'employee@example.test')->firstOrFail();
        if (!$employee->cocLogs()->exists()) {
            CocLog::factory()->for($employee)->create([
                'created_by' => User::where('email', 'hr@example.test')->value('id'),
                'coc_earned' => 16,
                'activity_name' => 'Demo overtime',
            ]);
            $employee->increment('overtime_balance', 16);
        }

        HRSupervisor::firstOrCreate(['hr_name' => 'HR Demo'], [
            'supervisor_name' => 'Supervisor Demo',
            'supervisor_signature' => '',
            'hr_signature' => '',
        ]);
    }
}
