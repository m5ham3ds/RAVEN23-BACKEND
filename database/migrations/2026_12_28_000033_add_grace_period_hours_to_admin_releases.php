<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('admin_releases') || Schema::hasColumn('admin_releases', 'grace_period_hours')) {
            return;
        }

        Schema::table('admin_releases', function (Blueprint $table): void {
            $table->unsignedSmallInteger('grace_period_hours')->default(168)->after('minimum_supported_build');
        });
    }

    public function down(): void
    {
        // Forward-only: the publication policy must remain stable across rollback.
    }
};
