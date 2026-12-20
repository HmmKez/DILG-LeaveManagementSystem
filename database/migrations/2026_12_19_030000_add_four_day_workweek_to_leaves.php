<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leaves', function (Blueprint $table) {
            $table->boolean('four_day_workweek')->default(false);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->decimal('special_privilege_leave', 8, 3)->default(0)->change();
        });
    }

    public function down(): void
    {
        Schema::table('leaves', function (Blueprint $table) {
            $table->dropColumn('four_day_workweek');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->integer('special_privilege_leave')->default(0)->change();
        });
    }
};
