<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('shared_subtitle_files')) {
            throw new RuntimeException('The shared subtitle file table must be created before adding its language column.');
        }

        if (! Schema::hasColumn('shared_subtitle_files', 'language')) {
            Schema::table('shared_subtitle_files', static function (Blueprint $table): void {
                // Existing pre-policy rows are not shared until re-fetched with
                // a signed language; the default deliberately fails closed.
                $table->string('language', 8)->default('und');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('shared_subtitle_files')
            && Schema::hasColumn('shared_subtitle_files', 'language')) {
            Schema::table('shared_subtitle_files', static function (Blueprint $table): void {
                $table->dropColumn('language');
            });
        }
    }
};
