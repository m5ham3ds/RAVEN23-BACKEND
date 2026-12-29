<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_app_config_revisions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedSmallInteger('schema_version')->default(1);
            $table->json('payload');
            $table->string('status', 16)->default('draft');
            $table->foreignId('created_by_membership_id')->nullable()
                ->constrained('admin_memberships')->nullOnDelete();
            $table->foreignId('published_by_membership_id')->nullable()
                ->constrained('admin_memberships')->nullOnDelete();
            $table->foreignId('rollback_of_revision_id')->nullable()
                ->constrained('admin_app_config_revisions')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'id']);
        });

        Schema::create('admin_app_config_state', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->foreignId('active_revision_id')->nullable()
                ->constrained('admin_app_config_revisions')->nullOnDelete();
            $table->foreignId('updated_by_membership_id')->nullable()
                ->constrained('admin_memberships')->nullOnDelete();
            $table->timestamps();
        });

        $now = now();
        DB::table('admin_app_config_state')->insert([
            'id' => 1,
            'active_revision_id' => null,
            'updated_by_membership_id' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_app_config_state');
        Schema::dropIfExists('admin_app_config_revisions');
    }
};
