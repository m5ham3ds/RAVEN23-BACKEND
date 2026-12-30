<?php

namespace App\Console\Commands;

use App\Jobs\DeliverNotificationOutboxJob;
use App\Services\Notifications\CloudflareQueuePublisher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Throwable;

class ReplayFailedNotificationOutbox extends Command
{
    protected $signature = 'notifications:outbox-replay {id : Failed notification outbox UUID}';

    protected $description = 'Manually replay an unredacted failed notification within its approved retention window.';

    public function handle(): int
    {
        $id = trim((string) $this->argument('id'));
        $result = DB::transaction(function () use ($id): array {
            $record = DB::table('notification_outbox')
                ->where('id', $id)
                ->lockForUpdate()
                ->first();

            if ($record === null) {
                return ['state' => 'missing'];
            }

            if ($record->status !== 'failed') {
                return ['state' => 'not_failed'];
            }

            if ($record->payload_redacted_at !== null) {
                return ['state' => 'redacted'];
            }

            $failedRetentionDays = max(
                1,
                (int) config('notifications.outbox_retention.failed_payload_days', 30)
            );
            if (now()->subDays($failedRetentionDays)->greaterThan($record->updated_at)) {
                return ['state' => 'expired'];
            }

            $isPush = $record->notification_type === 'push_delivery';
            $pushPaused = $isPush && ! (bool) config('services.raven23_push.enabled', false);
            $queue = $isPush ? 'push' : 'mail';
            $now = now();

            DB::table('notification_outbox')
                ->where('id', $id)
                ->update([
                    'status' => 'pending',
                    'attempts' => 0,
                    'available_at' => $now,
                    'last_dispatched_at' => $pushPaused ? null : $now,
                    'claimed_at' => null,
                    'last_error_type' => null,
                    'updated_at' => $now,
                ]);

            return [
                'state' => $pushPaused ? 'paused' : 'queued',
                'queue' => $queue,
            ];
        });

        if ($result['state'] !== 'queued') {
            if ($result['state'] === 'paused') {
                $this->warn('Push replay is pending; the relay will queue it after Push is enabled.');

                return self::SUCCESS;
            }

            $messages = [
                'missing' => 'The notification outbox record was not found.',
                'not_failed' => 'Only failed notification outbox records can be replayed.',
                'redacted' => 'The notification payload has been redacted and cannot be replayed.',
                'expired' => 'The manual replay retention window has expired.',
            ];
            $this->error($messages[$result['state']] ?? 'The notification outbox record cannot be replayed.');

            return self::FAILURE;
        }

        try {
            if (
                $result['queue'] === 'push'
                && (string) config('services.raven23_push.dispatch_driver', 'database') === 'cloudflare'
            ) {
                app(CloudflareQueuePublisher::class)->publish($id);
            } else {
                Queue::pushOn($result['queue'], new DeliverNotificationOutboxJob($id, $result['queue']));
            }
        } catch (Throwable $exception) {
            DB::table('notification_outbox')
                ->where('id', $id)
                ->where('status', 'pending')
                ->update(['last_dispatched_at' => null, 'updated_at' => now()]);

            Log::warning('RAVEN23 manual notification outbox replay dispatch failed', [
                'exception_type' => get_class($exception),
            ]);
            $this->error('The record remains pending and can be picked up by the normal relay.');

            return self::FAILURE;
        }

        $this->warn('Notification replay was queued. External delivery remains at-least-once unless the selected provider supports native idempotency.');
        $this->info('Replayed notification outbox record '.$id.'.');

        return self::SUCCESS;
    }
}
