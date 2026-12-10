<?php

namespace Database\Seeders;

use App\Models\HRSupervisor;
use Illuminate\Database\Seeder;

class HrSupervisorSeeder extends Seeder
{
    public function run(): void
    {
        HRSupervisor::firstOrCreate([
            'supervisor_name' => 'Demo Supervisor',
            'hr_name' => 'Demo HR Officer',
        ], [
            'supervisor_signature' => '',
            'hr_signature' => '',
        ]);
    }
}
