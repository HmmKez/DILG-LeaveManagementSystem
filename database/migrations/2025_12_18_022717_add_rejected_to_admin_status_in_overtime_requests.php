<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            // SQLite (used by the test suite) has no MODIFY/ENUM; a plain string column
            // accepts the same values.
            Schema::table('overtime_requests', function (Blueprint $table) {
                $table->string('admin_status')->default('pending')->change();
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
        if (DB::getDriverName() !== 'mysql') {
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
