<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('queue_worker_attempt_metrics')) {
            return;
        }

        Schema::create('queue_worker_attempt_metrics', function (Blueprint $table): void {
            $table->id();
            $table->uuid('worker_id');
            $table->string('connection_name', 64);
            $table->string('queue_name', 120);
            $table->unsignedSmallInteger('attempt_number');
            $table->boolean('first_attempt');
            $table->timestamp('enqueued_at')->nullable();
            $table->unsignedBigInteger('enqueue_to_attempt_age_ms')->nullable();
            $table->timestamp('started_at');
            $table->unsignedInteger('duration_ms')->nullable();
            $table->boolean('successful');
            $table->timestamps();

            $table->foreign('worker_id', 'queue_worker_attempt_metrics_worker_fk')
                ->references('worker_id')
                ->on('queue_worker_heartbeats')
                ->cascadeOnDelete();

            $table->index(
                ['created_at', 'queue_name'],
                'queue_worker_attempt_metrics_window_queue_idx'
            );
            $table->index(
                ['worker_id', 'created_at'],
                'queue_worker_attempt_metrics_worker_time_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('queue_worker_attempt_metrics');
    }
};
