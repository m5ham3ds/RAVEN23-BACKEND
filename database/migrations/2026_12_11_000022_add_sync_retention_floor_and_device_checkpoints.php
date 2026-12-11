<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('user_sync_revisions') || ! Schema::hasTable('user_devices')) {
            throw new RuntimeException('Sync revisions and registered devices must exist before checkpoint retention is added.');
        }

        if (! Schema::hasColumn('user_sync_revisions', 'minimum_retained_revision')) {
            Schema::table('user_sync_revisions', static function (Blueprint $table): void {
                $table->unsignedBigInteger('minimum_retained_revision')->default(0);
            });
        }

        if (! Schema::hasTable('user_device_sync_checkpoints')) {
            Schema::create('user_device_sync_checkpoints', static function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('user_device_id')->constrained('user_devices')->cascadeOnDelete();
                $table->string('domain', 32);
                $table->unsignedBigInteger('acknowledged_revision')->default(0);
                $table->unsignedBigInteger('issued_revision')->nullable();
                $table->boolean('issued_is_full_snapshot')->default(false);
                $table->unsignedBigInteger('last_full_snapshot_revision')->nullable();
                $table->timestamp('last_acknowledged_at')->nullable();
                $table->timestamps();
                $table->unique(['user_device_id', 'domain']);
                $table->index(['user_id', 'domain', 'acknowledged_revision']);
            });
        }

        $requiredColumns = [
            'id',
            'user_id',
            'user_device_id',
            'domain',
            'acknowledged_revision',
            'issued_revision',
            'issued_is_full_snapshot',
            'last_full_snapshot_revision',
            'last_acknowledged_at',
            'created_at',
            'updated_at',
        ];
        $missing = array_values(array_diff($requiredColumns, Schema::getColumnListing('user_device_sync_checkpoints')));
        if ($missing !== []) {
            throw new RuntimeException(
                'Existing user_device_sync_checkpoints table is missing required columns: '.implode(', ', $missing)
            );
        }

        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement(
                'CREATE INDEX IF NOT EXISTS user_device_sync_checkpoints_owner_domain_revision '
                .'ON user_device_sync_checkpoints (user_id, domain, acknowledged_revision)'
            );
        }
    }

    public function down(): void
    {
        // Forward-only: deleting synchronization checkpoints could make expired devices appear current.
    }
};
