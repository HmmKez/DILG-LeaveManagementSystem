<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('monthly_leave_credits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('period');
            $table->decimal('vacation_days', 8, 3);
            $table->decimal('sick_days', 8, 3);
            $table->timestamp('created_at');
            $table->unique(['user_id', 'period']);
        });

        Schema::create('monthly_leave_credit_settings', function (Blueprint $table) {
            $table->id();
            $table->date('automatic_start_period');
        });

        // An existing installation may already have paid this month's credits.
        $start = now()->startOfMonth();
        if (DB::table('users')->exists()) {
            $start->addMonth();
        }

        DB::table('monthly_leave_credit_settings')->insert([
            'id' => 1,
            'automatic_start_period' => $start->toDateString(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('monthly_leave_credit_settings');
        Schema::dropIfExists('monthly_leave_credits');
    }
};
