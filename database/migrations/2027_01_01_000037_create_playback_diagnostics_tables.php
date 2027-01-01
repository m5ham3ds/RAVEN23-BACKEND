<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('playback_diagnostic_consents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('consent_version');
            $table->timestamp('consented_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['revoked_at', 'updated_at'], 'playback_diagnostic_consents_state_idx');
        });

        Schema::create('playback_diagnostic_events', function (Blueprint $table): void {
            $table->uuid('event_id')->primary();
            $table->char('user_hash', 64);
            $table->string('event_type', 32);
            $table->string('media_type', 16);
            $table->string('surface', 16);
            $table->string('provider_key', 32);
            $table->string('failure_category', 24)->nullable();
            $table->string('reason_code', 24);
            $table->string('outcome', 16);
            $table->string('network_class', 16)->nullable();
            $table->unsignedInteger('startup_ms')->nullable();
            $table->unsignedInteger('watched_ms');
            $table->unsignedInteger('buffering_ms');
            $table->unsignedSmallInteger('buffer_count');
            $table->unsignedSmallInteger('error_count');
            $table->unsignedSmallInteger('source_switch_count');
            $table->string('app_version', 32);
            $table->string('app_build', 24);
            $table->string('platform', 16);
            $table->timestamp('occurred_at');
            $table->timestamp('created_at');

            $table->index(['user_hash', 'created_at'], 'playback_diag_user_time_idx');
            $table->index(['created_at', 'failure_category'], 'playback_diag_time_failure_idx');
            $table->index(['created_at', 'provider_key'], 'playback_diag_time_provider_idx');
            $table->index(['created_at', 'app_version', 'platform'], 'playback_diag_time_version_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('playback_diagnostic_events');
        Schema::dropIfExists('playback_diagnostic_consents');
    }
};
