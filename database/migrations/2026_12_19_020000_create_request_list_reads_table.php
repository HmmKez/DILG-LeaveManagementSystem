<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('request_list_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 20);
            $table->string('request_type', 20);
            $table->unsignedBigInteger('request_id');
            $table->string('request_version', 32);
            $table->timestamp('read_at');
            $table->unique(['user_id', 'role', 'request_type', 'request_id', 'request_version'], 'request_list_reads_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_list_reads');
    }
};
