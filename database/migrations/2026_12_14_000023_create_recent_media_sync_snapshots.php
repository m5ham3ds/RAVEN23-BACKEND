<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['pgsql', 'sqlite'], true)) {
            throw new RuntimeException('RecentlyWatched snapshot storage supports PostgreSQL and SQLite only.');
        }
        if (! Schema::hasTable('user_device_sync_checkpoints')) {
            throw new RuntimeException('Device sync checkpoints must exist before bounded sync snapshots are added.');
        }
        if (! Schema::hasColumn('user_device_sync_checkpoints', 'issued_snapshot_id')) {
            Schema::table('user_device_sync_checkpoints', static function (Blueprint $table): void {
                $table->uuid('issued_snapshot_id')->nullable();
            });
        }

        $checkpointIndex = 'device_sync_checkpoints_issued_snapshot';
        $hasIndex = collect(Schema::getIndexes('user_device_sync_checkpoints'))->contains(
            static fn (array $index): bool => ($index['name'] ?? null) === $checkpointIndex,
        );
        if (! $hasIndex) {
            Schema::table('user_device_sync_checkpoints', static function (Blueprint $table) use ($checkpointIndex): void {
                $table->index('issued_snapshot_id', $checkpointIndex);
            });
        }

        if (! Schema::hasTable('user_recent_media_sync_snapshots')) {
            Schema::create('user_recent_media_sync_snapshots', static function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('user_device_id')->constrained('user_devices')->cascadeOnDelete();
                $table->string('domain', 32);
                $table->unsignedBigInteger('since_revision');
                $table->unsignedBigInteger('snapshot_revision');
                $table->unsignedBigInteger('server_time_utc');
                $table->boolean('is_full_snapshot')->default(false);
                $table->boolean('requires_full_sync')->default(false);
                $table->unsignedBigInteger('minimum_retained_revision')->default(0);
                $table->unsignedSmallInteger('page_limit');
                $table->timestamp('completed_at')->nullable();
                $table->timestamp('expires_at');
                $table->timestamps();
                $table->index(['user_id', 'user_device_id', 'domain', 'expires_at'], 'recent_sync_snapshots_owner_device_expiry');
                $table->index('expires_at', 'recent_sync_snapshots_expiry');
            });
        }
        if (! Schema::hasTable('user_recent_media_sync_snapshot_rows')) {
            Schema::create('user_recent_media_sync_snapshot_rows', static function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->foreignUuid('snapshot_id')->references('id')->on('user_recent_media_sync_snapshots')->cascadeOnDelete();
                $table->string('media_type', 16);
                $table->unsignedBigInteger('media_id');
                $table->json('metadata');
                $table->unsignedBigInteger('elapsed')->default(0);
                $table->unsignedBigInteger('remaining')->default(0);
                $table->unsignedBigInteger('updated_at_utc');
                $table->unsignedBigInteger('deleted_at_utc')->nullable();
                $table->unsignedBigInteger('revision');
                $table->unique(['snapshot_id', 'media_type', 'media_id'], 'recent_sync_snapshot_rows_unique_media');
                $table->index(['snapshot_id', 'revision', 'media_type', 'media_id'], 'recent_sync_snapshot_rows_page_order');
            });
        }
    }

    public function down(): void
    {
        // Forward-only: dropping snapshots or checkpoint pointers can invalidate clients mid-sync.
    }
};
