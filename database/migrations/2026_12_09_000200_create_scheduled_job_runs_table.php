<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scheduled_job_runs', function (Blueprint $table) {
            $table->id();
            $table->string('job');
            $table->string('status', 24);
            $table->string('period', 7)->nullable();
            $table->integer('exit_code')->nullable();
            $table->timestamp('finished_at');
            $table->index(['job', 'status', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_job_runs');
    }
};
