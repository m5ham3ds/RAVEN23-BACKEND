<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('device_access_controls')) {
            return;
        }

        Schema::create('device_access_controls', function (Blueprint $table): void {
            $table->id();
            $table->string('device_id', 64)->unique();
            $table->string('status', 16)->default('blocked');
            $table->string('reason', 500)->nullable();
            $table->foreignId('blocked_by_membership_id')
                ->nullable()
                ->constrained('admin_memberships')
                ->nullOnDelete();
            $table->foreignId('restored_by_membership_id')
                ->nullable()
                ->constrained('admin_memberships')
                ->nullOnDelete();
            $table->timestamp('blocked_at')->nullable();
            $table->timestamp('restored_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'blocked_at']);
        });
    }

    public function down(): void
    {
        // Forward-only: device-ban history is an operational security record.
    }
};
