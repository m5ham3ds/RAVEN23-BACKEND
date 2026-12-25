<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_memberships', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('role', 24)->default('administrator');
            $table->json('permissions');
            $table->string('status', 16)->default('active');
            $table->text('mfa_secret')->nullable();
            $table->boolean('mfa_enabled')->default(false);
            $table->timestamp('mfa_confirmed_at')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'role']);
        });

        Schema::create('admin_owner_registry', function (Blueprint $table): void {
            $table->unsignedSmallInteger('id')->primary();
            $table->foreignId('user_id')->nullable()->unique()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        DB::table('admin_owner_registry')->insert([
            'id' => 1,
            'user_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Schema::create('admin_login_challenges', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('membership_id')->constrained('admin_memberships')->cascadeOnDelete();
            $table->string('method', 16);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('expires_at')->index();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();
            $table->index(['membership_id', 'expires_at']);
        });

        Schema::create('admin_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('membership_id')->constrained('admin_memberships')->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at')->index();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable()->index();
            $table->char('ip_fingerprint', 64)->nullable();
            $table->char('user_agent_hash', 64)->nullable();
            $table->timestamps();
            $table->index(['membership_id', 'revoked_at']);
        });

        Schema::create('admin_audit_logs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('actor_membership_id')->nullable()->constrained('admin_memberships')->nullOnDelete();
            $table->string('event', 80);
            $table->foreignId('subject_membership_id')->nullable()->constrained('admin_memberships')->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->char('ip_fingerprint', 64)->nullable();
            $table->timestamp('created_at')->index();
            $table->index(['event', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_audit_logs');
        Schema::dropIfExists('admin_sessions');
        Schema::dropIfExists('admin_login_challenges');
        Schema::dropIfExists('admin_owner_registry');
        Schema::dropIfExists('admin_memberships');
    }
};
