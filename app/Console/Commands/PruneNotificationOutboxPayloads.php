<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class PruneNotificationOutboxPayloads extends Command
{
    protected $signature = 'notifications:outbox-prune {--limit= : Maximum rows to redact per status in this run.}';

    protected $description = 'Redact expired sent and failed notification payloads while preserving outbox audit rows.';

    public function handle(): int
    {
        $limit = (int) ($this->option('limit') ?: config('notifications.outbox_retention.cleanup_batch', 500));
        if ($limit < 1 || $limit > 5000) {
            $this->error('The outbox cleanup limit must be between 1 and 5000.');

            return self::INVALID;
        }

        $now = now();
        $sentCutoff = $now->copy()->subDays(
            max(1, (int) config('notifications.outbox_retention.sent_payload_days', 7))
        );
        $failedCutoff = $now->copy()->subDays(
            max(1, (int) config('notifications.outbox_retention.failed_payload_days', 30))
        );

        $sentIds = DB::table('notification_outbox')
            ->where('status', 'sent')
            ->whereNotNull('sent_at')
            ->where('sent_at', '<', $sentCutoff)
            ->whereNull('payload_redacted_at')
            ->orderBy('sent_at')
            ->limit($limit)
            ->pluck('id');

        $failedIds = DB::table('notification_outbox')
            ->where('status', 'failed')
            ->where('updated_at', '<', $failedCutoff)
            ->whereNull('payload_redacted_at')
            ->orderBy('updated_at')
            ->limit($limit)
            ->pluck('id');

        $redactedPayload = Crypt::encryptString('{}');
        $sentCount = 0;
        $failedCount = 0;

        DB::transaction(function () use (
            $sentIds,
            $failedIds,
            $redactedPayload,
            $sentCutoff,
            $failedCutoff,
            $now,
            &$sentCount,
            &$failedCount,
        ): void {
            if ($sentIds->isNotEmpty()) {
                $sentCount = DB::table('notification_outbox')
                    ->whereIn('id', $sentIds)
                    ->where('status', 'sent')
                    ->whereNotNull('sent_at')
                    ->where('sent_at', '<', $sentCutoff)
                    ->whereNull('payload_redacted_at')
                    ->update([
                        'encrypted_payload' => $redactedPayload,
                        'payload_redacted_at' => $now,
                        'updated_at' => $now,
                    ]);
            }

            if ($failedIds->isNotEmpty()) {
                $failedCount = DB::table('notification_outbox')
                    ->whereIn('id', $failedIds)
                    ->where('status', 'failed')
                    ->where('updated_at', '<', $failedCutoff)
                    ->whereNull('payload_redacted_at')
                    ->update([
                        'encrypted_payload' => $redactedPayload,
                        'payload_redacted_at' => $now,
                        'updated_at' => $now,
                    ]);
            }
        });

        $this->info(sprintf(
            'Redacted %d sent and %d failed notification payload(s); audit records were retained.',
            $sentCount,
            $failedCount,
        ));

        return self::SUCCESS;
    }
}
