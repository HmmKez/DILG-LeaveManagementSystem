<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            \Illuminate\Support\Facades\Schema::table('overtime_requests', function ($table) {
                $table->enum('admin_status', ['pending', 'Ready for Review', 'rejected'])->default('pending')->change();
            });
            return;
        }
        DB::statement("
            ALTER TABLE overtime_requests
            MODIFY admin_status ENUM(
                'pending',
                'Ready for Review',
                'rejected'
            ) DEFAULT 'pending'
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            \Illuminate\Support\Facades\Schema::table('overtime_requests', function ($table) {
                $table->enum('admin_status', ['pending', 'Ready for Review'])->default('pending')->change();
            });
            return;
        }
        DB::statement("
            ALTER TABLE overtime_requests
            MODIFY admin_status ENUM(
                'pending',
                'Ready for Review'
            ) DEFAULT 'pending'
        ");
    }
};