<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('admin_releases')) {
            return;
        }

        Schema::create('admin_releases', function (Blueprint $table): void {
            $table->id();
            $table->string('platform', 20);
            $table->string('channel', 20);
            $table->string('version', 40);
            $table->unsignedBigInteger('build_number');
            $table->unsignedBigInteger('minimum_supported_build')->nullable();
            $table->text('download_url');
            $table->text('release_notes')->nullable();
            $table->string('status', 16)->default('draft');
            $table->boolean('force_update')->default(false);
            $table->timestamp('published_at')->nullable();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['platform', 'channel', 'build_number'], 'admin_releases_platform_channel_build_unique');
            $table->index(['status', 'platform', 'channel']);
        });
    }

    public function down(): void
    {
        // Forward-only: release history must survive application rollback.
    }
};
