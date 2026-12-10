<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coc_logs', function (Blueprint $table) {
            $table->decimal('consumed', 8, 2)->default(0)->change();
        });

        Schema::create('leave_ledger', function (Blueprint $table) {
            $table->id();
            // Preserve the audit history when an employee or recording officer leaves.
            $table->unsignedBigInteger('user_id');
            $table->string('leave_type', 64);
            $table->enum('entry_type', ['CREDIT', 'HOLD', 'RELEASE', 'DEBIT', 'FORFEIT', 'EXPIRE', 'ADJUST']);
            $table->decimal('amount', 16, 3);
            $table->nullableMorphs('source');
            $table->string('period', 32)->nullable();
            $table->text('reason');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['user_id', 'leave_type', 'entry_type', 'period'], 'leave_ledger_period_unique');
        });

        foreach (['update', 'delete'] as $operation) {
            $trigger = "CREATE TRIGGER leave_ledger_no_{$operation} BEFORE {$operation} ON leave_ledger FOR EACH ROW ";
            $statement = match (DB::getDriverName()) {
                'sqlite' => "BEGIN SELECT RAISE(ABORT, 'Leave ledger entries are immutable'); END",
                'mysql', 'mariadb' => "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Leave ledger entries are immutable'",
            };
            DB::unprepared($trigger.$statement);
        }
    }

    public function down(): void
    {
        Schema::table('coc_logs', function (Blueprint $table) {
            $table->integer('consumed')->default(0)->change();
        });

        Schema::dropIfExists('leave_ledger');
    }
};
