<?php

namespace App\Services\Notifications;

use App\Jobs\DeliverNotificationOutboxJob;
use App\Services\Notifications\CloudflareQueuePublisher;
use App\Models\User;
use App\Models\UserPushSubscription;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class NotificationOutboxService
{
    public function queueEmailVerification(User $user, string $token, int $expiresInMinutes): string
    {
        $tokenHash = hash('sha256', $token);

        return $this->enqueue(
            $user,
            'email_verification',
            ['token' => $token, 'expires_in_minutes' => max(1, $expiresInMinutes)],
            'email-verification:'.$user->getKey().':'.$tokenHash,
        );
    }

    /**
     * Reserve one encrypted outbox event per subscription owned by the account.
     * No event is created unless a provider has been explicitly selected and enabled.
     *
     * @return array<int, string> Outbox IDs, one per current provider subscription.
     */
    public function queuePush(
        User $user,
        string $eventKey,
        string $title,
        string $body,
        array $data = [],
    ): array {
        if (! (bool) config('services.raven23_push.enabled', false)) {
            return [];
        }

        $provider = (string) config('services.raven23_push.provider', 'none');
        if (! in_array($provider, ['fcm', 'onesignal'], true)) {
            throw new RuntimeException('Push delivery requires an approved provider selection.');
        }

        $eventKey = trim($eventKey);
        $title = trim($title);
        $body = trim($body);
        if ($eventKey === '' || Str::length($eventKey) > 180) {
            throw new RuntimeException('The push business event key is invalid.');
        }
        if ($title === '' || Str::length($title) > 100 || $body === '' || Str::length($body) > 1000) {
            throw new RuntimeException('The push notification title or body is invalid.');
        }

        $message = ['title' => $title, 'body' => $body, 'data' => $data];
        if (strlen(json_encode($message, JSON_THROW_ON_ERROR)) > 4096) {
            throw new RuntimeException('The push notification payload exceeds the 4 KiB limit.');
        }

        // Capture a high-water mark so subscriptions registered after this
        // fan-out starts are not pulled into a later chunk of the same event.
        $staleCutoff = now()->subDays(
            max(1, (int) config('notifications.push_subscription_stale_days', 90))
        );
        $subscriptionsQuery = UserPushSubscription::query()
            ->where('user_id', $user->getKey())
            ->where('provider', $provider)
            ->where(static function ($query) use ($staleCutoff): void {
                $query->whereNull('last_seen_at')
                    ->orWhere('last_seen_at', '>=', $staleCutoff);
            });

        $maxSubscriptionId = (clone $subscriptionsQuery)->max('id');

        if ($maxSubscriptionId === null) {
            return [];
        }

        $outboxIds = [];
        $subscriptionsQuery
            ->where('id', '<=', $maxSubscriptionId)
            ->chunkById(100, function ($subscriptions) use ($user, $provider, $message, $eventKey, &$outboxIds): void {
                foreach ($subscriptions as $subscription) {
                    $outboxIds[] = $this->enqueue(
                        $user,
                        'push_delivery',
                        [
                            'subscription_id' => (int) $subscription->getKey(),
                            'provider' => $provider,
                            'message' => $message,
                        ],
                        'push-delivery:'.$user->getKey().':'.$subscription->getKey().':'.$eventKey,
                    );
                }
            }, 'id');

        return $outboxIds;
    }

    public function queuePasswordReset(User $user, string $token): string
    {
        $tokenHash = hash('sha256', $token);

        return $this->enqueue(
            $user,
            'password_reset',
            ['token' => $token],
            'password-reset:'.$user->getKey().':'.$tokenHash,
        );
    }

    private function enqueue(User $user, string $notificationType, array $payload, string $eventKey): string
    {
        if (! in_array($notificationType, ['email_verification', 'password_reset', 'push_delivery'], true)) {
            throw new RuntimeException('Unsupported notification outbox type.');
        }

        $idempotencyKey = hash_hmac('sha256', $eventKey, (string) config('app.key'));
        $outboxId = (string) Str::uuid();
        $encryptedPayload = Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($user, $notificationType, $idempotencyKey, $outboxId, $encryptedPayload): string {
            DB::table('notification_outbox')->insertOrIgnore([
                'id' => $outboxId,
                'user_id' => $user->getKey(),
                'idempotency_key' => $idempotencyKey,
                'notification_type' => $notificationType,
                'encrypted_payload' => $encryptedPayload,
                'status' => 'pending',
                'attempts' => 0,
                'available_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $record = DB::table('notification_outbox')
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($record === null) {
                throw new RuntimeException('The notification outbox record could not be persisted.');
            }

            if (
                $record->status === 'pending'
                && (
                    $record->last_dispatched_at === null
                    || now()->subMinutes(5)->greaterThanOrEqualTo($record->last_dispatched_at)
                )
            ) {
                DB::table('notification_outbox')
                    ->where('id', $record->id)
                    ->update(['last_dispatched_at' => now(), 'updated_at' => now()]);

                $id = (string) $record->id;
                DB::afterCommit(fn () => $this->pushReserved($id));
            }

            return (string) $record->id;
        });
    }

    private function pushReserved(string $outboxId): void
    {
        try {
            $notificationType = DB::table('notification_outbox')->where('id', $outboxId)->value('notification_type');
            if ($notificationType === null) {
                return;
            }
            $queue = $notificationType === 'push_delivery' ? 'push' : 'mail';
            if (
                $queue === 'push'
                && (string) config('services.raven23_push.dispatch_driver', 'database') === 'cloudflare'
            ) {
                app(CloudflareQueuePublisher::class)->publish($outboxId);
            } else {
                Queue::pushOn($queue, new DeliverNotificationOutboxJob($outboxId, $queue));
            }
        } catch (Throwable $exception) {
            DB::table('notification_outbox')
                ->where('id', $outboxId)
                ->where('status', 'pending')
                ->update(['last_dispatched_at' => null, 'updated_at' => now()]);

            Log::warning('RAVEN23 notification outbox dispatch deferred', [
                'exception_type' => get_class($exception),
            ]);
        }
    }
}
