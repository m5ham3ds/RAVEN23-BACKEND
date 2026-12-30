<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('user_push_subscriptions')) {
            return;
        }

        if (! Schema::hasColumn('user_push_subscriptions', 'device_id')) {
            Schema::table('user_push_subscriptions', function (Blueprint $table): void {
                $table->string('device_id', 64)->nullable();
                $table->index('device_id', 'user_push_subscriptions_device_id_index');
            });
        }

        if (! Schema::hasColumn('user_push_subscriptions', 'device_fingerprint')) {
            Schema::table('user_push_subscriptions', function (Blueprint $table): void {
                $table->char('device_fingerprint', 64)->nullable();
                $table->index('device_fingerprint', 'user_push_subscriptions_device_fingerprint_index');
            });
        }

        if (! Schema::hasColumn('user_push_subscriptions', 'device_name')) {
            Schema::table('user_push_subscriptions', function (Blueprint $table): void {
                $table->string('device_name', 100)->nullable();
            });
        }
    }

    public function down(): void
    {
        // Forward-only: device association is operational ownership metadata.
    }
};
