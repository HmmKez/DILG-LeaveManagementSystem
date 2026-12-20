<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coc_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('activity_name');
            $table->date('activity_date');
            $table->string('issuance');
            $table->json('attachments')->nullable();
            $table->timestamps();
        });

        Schema::table('coc_logs', function (Blueprint $table) {
            $table->foreignId('coc_activity_id')->nullable()->constrained('coc_activities')->nullOnDelete();
            $table->unique(['coc_activity_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::table('coc_logs', function (Blueprint $table) {
            $table->dropUnique(['coc_activity_id', 'user_id']);
            $table->dropConstrainedForeignId('coc_activity_id');
        });

        Schema::dropIfExists('coc_activities');
    }
};
