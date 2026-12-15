<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('notification_outbox')) {
            if (! Schema::hasColumn('notification_outbox', 'payload_redacted_at')) {
                Schema::table('notification_outbox', function (Blueprint $table): void {
                    $table->timestamp('payload_redacted_at')->nullable();
                });
            }

            Schema::table('notification_outbox', function (Blueprint $table): void {
                $table->index(
                    ['status', 'sent_at', 'payload_redacted_at'],
                    'notification_outbox_sent_payload_retention_idx'
                );
                $table->index(
                    ['status', 'updated_at', 'payload_redacted_at'],
                    'notification_outbox_failed_payload_retention_idx'
                );
            });
        }

        if (Schema::hasTable('user_push_subscriptions')) {
            Schema::table('user_push_subscriptions', function (Blueprint $table): void {
                $table->index(
                    ['user_id', 'provider', 'last_seen_at', 'id'],
                    'user_push_subscriptions_owner_last_seen_idx'
                );
                $table->index(
                    ['last_seen_at', 'id'],
                    'user_push_subscriptions_stale_cleanup_idx'
                );
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('notification_outbox')) {
            Schema::table('notification_outbox', function (Blueprint $table): void {
                $table->dropIndex('notification_outbox_sent_payload_retention_idx');
                $table->dropIndex('notification_outbox_failed_payload_retention_idx');
            });

            if (Schema::hasColumn('notification_outbox', 'payload_redacted_at')) {
                Schema::table('notification_outbox', function (Blueprint $table): void {
                    $table->dropColumn('payload_redacted_at');
                });
            }
        }

        if (Schema::hasTable('user_push_subscriptions')) {
            Schema::table('user_push_subscriptions', function (Blueprint $table): void {
                $table->dropIndex('user_push_subscriptions_owner_last_seen_idx');
                $table->dropIndex('user_push_subscriptions_stale_cleanup_idx');
            });
        }
    }
};
