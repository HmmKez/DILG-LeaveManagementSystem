<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedSmallInteger('mandatory_leave_year')->nullable();
            $table->decimal('mandatory_leave_balance', 8, 3)->default(5)->change();
        });
        Schema::table('leaves', function (Blueprint $table) {
            $table->unsignedSmallInteger('mandatory_approval_year')->nullable();
            $table->unsignedSmallInteger('mandatory_legacy_hold_year')->nullable();
        });
        Schema::table('leave_ledger', function (Blueprint $table) {
            $table->unsignedSmallInteger('allowance_year')->nullable();
            $table->boolean('affects_balance')->default(true);
        });

        // Preserve balances at cutover until HR reconciles them or the next allowance opens.
        DB::table('users')->update(['mandatory_leave_year' => now('Asia/Manila')->year]);
        DB::table('leaves')->where('leave_type', 'Mandatory Leave')
            ->whereIn('status', ['pending', 'approved', 'cancelled'])
            ->select('id', 'status', 'date_filing', 'created_at', 'hr_status', 'admin_status', 'supervisor_status')
            ->chunkById(250, function ($requests) {
                foreach ($requests as $leave) {
                    $year = (int) substr((string) ($leave->date_filing ?? $leave->created_at), 0, 4);
                    $rejected = in_array('rejected', array_map('strtolower', [(string) $leave->hr_status, (string) $leave->admin_status, (string) $leave->supervisor_status]), true);
                    if (!$year || $rejected) {
                        continue;
                    }
                    $approved = $leave->status === 'approved' || strtolower((string) $leave->hr_status) === 'approved';
                    DB::table('leaves')->where('id', $leave->id)->update([
                        'mandatory_approval_year' => $approved ? $year : null,
                        'mandatory_legacy_hold_year' => $leave->status === 'cancelled' ? null : $year,
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('leave_ledger', function (Blueprint $table) {
            $table->dropColumn(['allowance_year', 'affects_balance']);
        });
        Schema::table('leaves', function (Blueprint $table) {
            $table->dropColumn(['mandatory_approval_year', 'mandatory_legacy_hold_year']);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('mandatory_leave_year');
            $table->decimal('mandatory_leave_balance', 8, 3)->default(0)->change();
        });
    }
};
