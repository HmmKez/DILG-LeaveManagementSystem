<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An issuing officer's departure must not delete another employee's credits.
        Schema::table('coc_logs', function (Blueprint $table) {
            $table->dropForeign(['created_by']);
        });
        Schema::table('coc_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('created_by')->nullable()->change();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            $table->date('date_rendered')->nullable();
            $table->decimal('issued_hours', 9, 2)->default(0);
            $table->index(['user_id', 'date_rendered']);
        });

        DB::table('coc_logs')->update([
            'issued_hours' => DB::raw('coc_earned + CASE WHEN consumed > 0 THEN consumed ELSE 0 END'),
        ]);

        Schema::create('cto_coc_allocations', function (Blueprint $table) {
            $table->foreignId('overtime_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('coc_log_id')->constrained()->cascadeOnDelete();
            $table->decimal('hours', 8, 2);
            $table->primary(['overtime_request_id', 'coc_log_id']);
            $table->index('coc_log_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cto_coc_allocations');
        Schema::table('coc_logs', function (Blueprint $table) {
            $table->dropForeign(['created_by']);
            $table->dropIndex(['user_id', 'date_rendered']);
            $table->dropColumn(['date_rendered', 'issued_hours']);
        });
        Schema::table('coc_logs', function (Blueprint $table) {
            // Keep the column nullable so records of already-departed issuers survive rollback.
            $table->foreign('created_by')->references('id')->on('users')->cascadeOnDelete();
        });
    }
};
