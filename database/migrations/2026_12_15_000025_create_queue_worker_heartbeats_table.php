<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('queue_worker_heartbeats')) {
            return;
        }

        Schema::create('queue_worker_heartbeats', function (Blueprint $table): void {
            $table->uuid('worker_id')->primary();
            $table->string('display_name', 120);
            $table->string('connection_name', 64);
            $table->json('queues');
            $table->timestamp('started_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('stopped_at')->nullable();
            $table->integer('exit_status')->nullable();
            $table->string('stop_reason_code', 32)->nullable();
            $table->timestamp('current_job_started_at')->nullable();
            $table->unsignedInteger('last_attempt_duration_ms')->nullable();
            $table->unsignedBigInteger('successful_attempts')->default(0);
            $table->unsignedBigInteger('failed_attempts')->default(0);
            $table->timestamps();

            $table->index(['stopped_at', 'last_seen_at'], 'queue_worker_heartbeat_liveness_idx');
            $table->index(['last_seen_at', 'worker_id'], 'queue_worker_heartbeat_retention_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('queue_worker_heartbeats');
    }
};
