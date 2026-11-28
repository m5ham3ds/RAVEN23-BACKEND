<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('private_media_migration_state')) {
            Schema::create('private_media_migration_state', function (Blueprint $table): void {
                $table->unsignedTinyInteger('id')->primary();
                $table->unsignedBigInteger('revision')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('private_media_migration_events')) {
            Schema::create('private_media_migration_events', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('revision')->unique();
                $table->uuid('event_uuid')->unique();
                $table->uuid('media_id')->index();
                $table->unsignedBigInteger('owner_id')->index();
                $table->string('event_type', 16);
                $table->string('object_key', 512);
                $table->string('original_name', 180);
                $table->string('purpose', 16);
                $table->string('mime_type', 127);
                $table->unsignedBigInteger('size_bytes');
                $table->timestamp('media_created_at');
                $table->timestamp('media_updated_at');
                $table->char('checksum_sha256', 64);
                $table->string('reason', 32)->nullable();
                $table->timestamp('recorded_at');
                $table->index(['media_id', 'revision']);
            });
        }

        DB::table('private_media_migration_state')->insertOrIgnore([
            'id' => 1,
            'revision' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Keep the journal and its high-water mark as durable migration evidence.
    }
};
