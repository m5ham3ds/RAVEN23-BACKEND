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
            throw new RuntimeException('RAVEN23 playlist sharing supports PostgreSQL and SQLite only.');
        }

        if (! Schema::hasTable('user_playlists')) {
            throw new RuntimeException('The playlist sync foundation must exist before playlist sharing.');
        }

        if (! Schema::hasColumn('user_playlists', 'is_public')) {
            Schema::table('user_playlists', static function (Blueprint $table): void {
                $table->boolean('is_public')->default(false);
            });
        }

        if (! Schema::hasColumn('user_playlists', 'share_code')) {
            Schema::table('user_playlists', static function (Blueprint $table): void {
                $table->string('share_code', 32)->nullable();
            });
        }

        $hasUniqueShareCode = collect(Schema::getIndexes('user_playlists'))->contains(
            static fn (array $index): bool => ($index['unique'] || $index['primary'])
                && $index['columns'] === ['share_code'],
        );

        if (! $hasUniqueShareCode) {
            Schema::table('user_playlists', static function (Blueprint $table): void {
                $table->unique('share_code', 'user_playlists_share_code_unique');
            });
        }

        $missing = array_values(array_diff(
            ['is_public', 'share_code'],
            Schema::getColumnListing('user_playlists'),
        ));
        if ($missing !== []) {
            throw new RuntimeException(
                'Existing user_playlists table is missing sharing columns: '.implode(', ', $missing),
            );
        }
    }

    public function down(): void
    {
        // Forward-only: rolling back must not discard share codes or visibility state.
    }
};
