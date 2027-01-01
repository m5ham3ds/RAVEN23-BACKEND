<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('playback_diagnostic_events', function (Blueprint $table): void {
            // Historical rows predate client event timestamps.
            $table->timestamp('occurred_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('playback_diagnostic_events', function (Blueprint $table): void {
            $table->dropColumn('occurred_at');
        });
    }
};
