<?php

namespace App\Services\Notifications;

use App\Contracts\Notifications\NotificationOutboxTransport;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class CloudflareNotificationOutboxDeliveryService
{
    private const CLAIM_LEASE_SECONDS = 60;

    private const MAX_ATTEMPTS = 5;

    private const BACKOFF_SECONDS = [10, 30, 90, 180];

    public function __construct(
        private readonly NotificationOutboxTransport $transport,
    ) {}

    /** @return array{status: string, retry_after_seconds?: int} */
    public function deliver(string $outboxId): array
    {
        $claim = DB::transaction(function () use ($outboxId): array {
            $record = DB::table('notification_outbox')
                ->where('id', $outboxId)
                ->lockForUpdate()
                ->first();

            if ($record === null) {
                return ['status' => 'skipped'];
            }

            if ($record->status === 'sent') {
                return ['status' => 'duplicate'];
            }

            if ($record->status === 'failed') {
                return ['status' => 'failed'];
            }

            if ($record->notification_type !== 'push_delivery') {
                return ['status' => 'skipped'];
            }

            if (! (bool) config('services.raven23_push.enabled', false)
                || (string) config('services.raven23_push.provider', 'none') !== 'fcm') {
                return ['status' => 'retry', 'retry_after_seconds' => 300];
            }

            $now = now();
            $availableAt = Carbon::parse($record->available_at);
            if ($now->lessThan($availableAt)) {
                return [
                    'status' => 'retry',
                    'retry_after_seconds' => max(1, min(300, (int) $now->diffInSeconds($availableAt, false))),
                ];
            }

            if ($record->status === 'processing' && $record->claimed_at !== null) {
                $claimedAt = Carbon::parse($record->claimed_at);
                $leaseUntil = $claimedAt->copy()->addSeconds(self::CLAIM_LEASE_SECONDS);
                if ($now->lessThan($leaseUntil)) {
                    return [
                        'status' => 'retry',
                        'retry_after_seconds' => max(1, min(300, (int) $now->diffInSeconds($leaseUntil, false))),
                    ];
                }
            }

            $attempt = ((int) $record->attempts) + 1;
            DB::table('notification_outbox')
                ->where('id', $record->id)
                ->update([
                    'status' => 'processing',
                    'claimed_at' => $now,
                    'attempts' => $attempt,
                    'updated_at' => $now,
                ]);

            return ['status' => 'claimed', 'record' => $record, 'attempt' => $attempt];
        });

        if ($claim['status'] !== 'claimed') {
            return $claim;
        }

        $record = $claim['record'];
        $attempt = (int) $claim['attempt'];

        try {
            $user = User::query()->find((int) $record->user_id);
            if ($user === null) {
                DB::table('notification_outbox')->where('id', $outboxId)->delete();

                return ['status' => 'skipped'];
            }

            $payload = json_decode(
                Crypt::decryptString((string) $record->encrypted_payload),
                true,
                512,
                JSON_THROW_ON_ERROR,
            );

            $this->transport->deliver(
                $user,
                (string) $record->notification_type,
                $payload,
                (string) $record->idempotency_key,
            );

            DB::table('notification_outbox')
                ->where('id', $outboxId)
                ->where('status', 'processing')
                ->update([
                    'status' => 'sent',
                    'sent_at' => now(),
                    'claimed_at' => null,
                    'last_error_type' => null,
                    'updated_at' => now(),
                ]);

            return ['status' => 'delivered'];
        } catch (Throwable $exception) {
            $terminal = $attempt >= self::MAX_ATTEMPTS;
            $delay = self::BACKOFF_SECONDS[min($attempt - 1, count(self::BACKOFF_SECONDS) - 1)];

            DB::table('notification_outbox')
                ->where('id', $outboxId)
                ->where('status', 'processing')
                ->update([
                    'status' => $terminal ? 'failed' : 'pending',
                    'claimed_at' => null,
                    'available_at' => now()->addSeconds($delay),
                    'last_error_type' => get_class($exception),
                    'updated_at' => now(),
                ]);

            $rootCause = $exception;
            while ($rootCause->getPrevious() !== null) {
                $rootCause = $rootCause->getPrevious();
            }
            $exceptionMessage = preg_replace('/\\s+/', ' ', trim($exception->getMessage())) ?: 'Unspecified delivery failure';

            Log::warning('RAVEN23 Cloudflare notification delivery attempt failed', [
                'exception_type' => get_class($exception),
                'exception_message' => mb_substr($exceptionMessage, 0, 180),
                'root_cause_type' => $rootCause === $exception ? null : get_class($rootCause),
                'root_cause_code' => $rootCause === $exception ? null : (string) $rootCause->getCode(),
                'attempt' => $attempt,
            ]);

            return $terminal
                ? ['status' => 'failed']
                : ['status' => 'retry', 'retry_after_seconds' => $delay];
        }
    }
}
