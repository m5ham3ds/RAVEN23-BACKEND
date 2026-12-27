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
            throw new RuntimeException('RAVEN23 shared subtitle storage supports PostgreSQL and SQLite only.');
        }

        if (! Schema::hasTable('shared_subtitle_files')) {
            Schema::create('shared_subtitle_files', static function (Blueprint $table): void {
                $table->id();
                $table->string('provider', 24);
                $table->unsignedBigInteger('provider_file_id');
                $table->longText('content_gzip');
                $table->char('sha256', 64);
                $table->unsignedInteger('size_bytes');
                $table->timestamp('expires_at');
                $table->timestamps();

                $table->unique(['provider', 'provider_file_id'], 'shared_subtitle_provider_file_unique');
                $table->index('expires_at', 'shared_subtitle_expires_index');
            });
        }

        $required = [
            'id',
            'provider',
            'provider_file_id',
            'content_gzip',
            'sha256',
            'size_bytes',
            'expires_at',
            'created_at',
            'updated_at',
        ];
        $missing = array_values(array_diff($required, Schema::getColumnListing('shared_subtitle_files')));
        if ($missing !== []) {
            throw new RuntimeException(
                'Existing shared_subtitle_files table is missing columns: '.implode(', ', $missing),
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('shared_subtitle_files');
    }
};
