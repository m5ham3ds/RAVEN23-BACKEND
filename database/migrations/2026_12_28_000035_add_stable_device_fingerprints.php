<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_devices') && ! Schema::hasColumn('user_devices', 'device_fingerprint')) {
            Schema::table('user_devices', function (Blueprint $table): void {
                $table->char('device_fingerprint', 64)->nullable();
                $table->index('device_fingerprint', 'user_devices_device_fingerprint_index');
            });
        }

        if (Schema::hasTable('personal_access_tokens') && ! Schema::hasColumn('personal_access_tokens', 'device_fingerprint')) {
            Schema::table('personal_access_tokens', function (Blueprint $table): void {
                $table->char('device_fingerprint', 64)->nullable();
                $table->index(
                    ['tokenable_type', 'tokenable_id', 'device_fingerprint'],
                    'personal_access_tokens_stable_device_lookup',
                );
            });
        }

        if (Schema::hasTable('device_access_controls') && ! Schema::hasColumn('device_access_controls', 'device_fingerprint')) {
            Schema::table('device_access_controls', function (Blueprint $table): void {
                $table->char('device_fingerprint', 64)->nullable()->unique();
            });
        }
    }

    public function down(): void
    {
        // Forward-only: stable device identity is security state and historical metadata.
    }
};
