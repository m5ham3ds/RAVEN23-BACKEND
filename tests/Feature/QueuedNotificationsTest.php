<?php

namespace Tests\Feature;

use App\Contracts\Notifications\NotificationOutboxTransport;
use App\Contracts\Notifications\PushNotificationTransport;
use App\Jobs\DeliverNotificationOutboxJob;
use App\Models\User;
use App\Models\UserPushSubscription;
use App\Notifications\EmailVerificationNotification;
use App\Notifications\PasswordResetNotification;
use App\Services\Notifications\NotificationOutboxService;
use App\Services\QueueWorkerTelemetry;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Queue\WorkerStopReason;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery;
use RuntimeException;
use Tests\Fixtures\FailingQueueJob;
use Tests\Fixtures\IdempotentNotificationOutboxTransportFake;
use Tests\Fixtures\PushNotificationTransportFake;
use Tests\Fixtures\SyntheticTelemetryQueueJob;
use Tests\Fixtures\TransientFailingNotificationOutboxTransportFake;
use Tests\TestCase;
use Throwable;

class QueuedNotificationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'cache.default' => 'array',
            'queue.default' => 'database',
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    private function createUser(): User
    {
        return User::query()->create([
            'name' => 'RAVEN23 Queue Test',
            'email' => 'queue-'.bin2hex(random_bytes(5)).'@example.test',
            'username' => 'queue_'.bin2hex(random_bytes(5)),
            'password' => 'Queue-Test-Password-42!',
        ]);
    }

    public function test_outbox_encrypts_tokens_and_deduplicates_the_same_business_event(): void
    {
        Queue::fake();
        $user = $this->createUser();
        $token = 'verification-outbox-token-never-store-in-plaintext';
        $service = app(NotificationOutboxService::class);

        $firstId = $service->queueEmailVerification($user, $token, 60);
        $secondId = $service->queueEmailVerification($user, $token, 60);

        $this->assertSame($firstId, $secondId);
        $this->assertDatabaseCount('notification_outbox', 1);
        $record = DB::table('notification_outbox')->where('id', $firstId)->first();

        $this->assertSame('email_verification', $record->notification_type);
        $this->assertSame('pending', $record->status);
        $this->assertSame(0, (int) $record->attempts);
        $this->assertSame(64, strlen($record->idempotency_key));
        $this->assertStringNotContainsString($token, $record->encrypted_payload);
        $this->assertNotNull($record->last_dispatched_at);
        Queue::assertPushedOn('mail', DeliverNotificationOutboxJob::class);
        $this->assertCount(1, Queue::pushed(DeliverNotificationOutboxJob::class));
    }

    public function test_password_reset_notification_is_persisted_in_the_encrypted_outbox(): void
    {
        Queue::fake();
        $user = $this->createUser();
        $token = 'password-reset-outbox-token-never-store-in-plaintext';

        $user->sendPasswordResetNotification($token);

        $record = DB::table('notification_outbox')->first();
        $this->assertNotNull($record);
        $this->assertSame('password_reset', $record->notification_type);
        $this->assertSame($user->id, (int) $record->user_id);
        $this->assertStringNotContainsString($token, $record->encrypted_payload);
        Queue::assertPushedOn('mail', DeliverNotificationOutboxJob::class);
    }

    public function test_verification_and_password_reset_templates_keep_the_existing_action_urls(): void
    {
        config(['services.raven23_auth.action_url' => 'https://links.raven23.test/auth/action']);
        $user = $this->createUser();

        $verification = (new EmailVerificationNotification(
            (int) $user->getKey(),
            'verification-render-token',
            60,
        ))->toMail($user);
        $verificationHtml = (string) $verification->render();

        $this->assertSame('Verify your RAVEN23 email address', $verification->subject);
        $this->assertStringContainsString('Verify email address', $verificationHtml);
        $this->assertStringContainsString('action=verify-email', $verificationHtml);
        $this->assertStringContainsString('verification-render-token', $verificationHtml);
        $this->assertStringContainsString('60 minutes', $verificationHtml);

        $passwordReset = (new PasswordResetNotification('password-reset-render-token'))->toMail($user);
        $passwordResetHtml = (string) $passwordReset->render();

        $this->assertSame('Reset your RAVEN23 password', $passwordReset->subject);
        $this->assertStringContainsString('Reset password', $passwordResetHtml);
        $this->assertStringContainsString('action=reset-password', $passwordResetHtml);
        $this->assertStringContainsString(rawurlencode($user->email), $passwordResetHtml);
        $this->assertStringContainsString('password-reset-render-token', $passwordResetHtml);
    }


    public function test_auth_action_urls_preserve_base_query_and_encode_recovery_email(): void
    {
        config([
            'services.raven23_auth.action_url' => 'https://links.raven23.test/auth/action?source=mobile&campaign=account-recovery',
        ]);

        $user = $this->createUser();
        $user->forceFill(['email' => 'queue+recovery@example.test'])->save();

        $verification = (new EmailVerificationNotification(
            (int) $user->getKey(),
            'verification-query-token',
            60,
        ))->toMail($user);
        $verificationQuery = [];
        parse_str((string) parse_url((string) $verification->actionUrl, PHP_URL_QUERY), $verificationQuery);

        $this->assertSame('mobile', $verificationQuery['source']);
        $this->assertSame('account-recovery', $verificationQuery['campaign']);
        $this->assertSame('verify-email', $verificationQuery['action']);
        $this->assertSame((string) $user->getKey(), (string) $verificationQuery['user_id']);
        $this->assertSame('verification-query-token', $verificationQuery['token']);

        $passwordReset = (new PasswordResetNotification('password-reset-query-token'))->toMail($user);
        $passwordResetQuery = [];
        parse_str((string) parse_url((string) $passwordReset->actionUrl, PHP_URL_QUERY), $passwordResetQuery);

        $this->assertSame('mobile', $passwordResetQuery['source']);
        $this->assertSame('account-recovery', $passwordResetQuery['campaign']);
        $this->assertSame('reset-password', $passwordResetQuery['action']);
        $this->assertSame('queue+recovery@example.test', $passwordResetQuery['email']);
        $this->assertSame('password-reset-query-token', $passwordResetQuery['token']);
    }

    public function test_database_worker_delivers_an_outbox_notification_through_the_local_array_mailer(): void
    {
        config([
            'mail.default' => 'array',
            'services.raven23_auth.action_url' => 'https://links.raven23.test/auth/action',
        ]);

        $sentMessages = [];
        Event::listen(MessageSent::class, function (MessageSent $event) use (&$sentMessages): void {
            $sentMessages[] = $event;
        });

        $user = $this->createUser();
        $token = 'worker-password-reset-token';
        $user->sendPasswordResetNotification($token);

        $record = DB::table('notification_outbox')->first();
        $this->assertNotNull($record);
        $this->assertStringNotContainsString($token, $record->encrypted_payload);
        $queuePayload = (string) DB::table('jobs')->value('payload');
        $this->assertStringNotContainsString($token, $queuePayload);

        $exitCode = Artisan::call('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--queue' => 'mail',
            '--sleep' => 0,
            '--tries' => 1,
            '--timeout' => 10,
            '--quiet' => true,
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertCount(1, $sentMessages);

        $email = $sentMessages[0]->sent->getSymfonySentMessage()->getOriginalMessage();
        $this->assertSame('Reset your RAVEN23 password', $email->getSubject());
        $this->assertSame($user->email, $email->getTo()[0]->getAddress());
        $this->assertStringContainsString('action=reset-password', (string) $email->getHtmlBody());
        $this->assertStringContainsString($token, (string) $email->getHtmlBody());
        $this->assertDatabaseHas('notification_outbox', ['id' => $record->id, 'status' => 'sent']);
        $this->assertNotNull(DB::table('notification_outbox')->where('id', $record->id)->value('sent_at'));
    }

    public function test_provider_replay_after_accept_then_worker_crash_reuses_the_same_idempotency_key(): void
    {
        $transport = new IdempotentNotificationOutboxTransportFake;
        $transport->crashAfterFirstAcceptance = true;
        $this->app->instance(NotificationOutboxTransport::class, $transport);

        $user = $this->createUser();
        $outboxId = app(NotificationOutboxService::class)->queuePasswordReset($user, 'crash-replay-token');
        $job = new DeliverNotificationOutboxJob($outboxId);

        try {
            $job->handle($transport);
            $this->fail('The synthetic transport should simulate a worker crash after acceptance.');
        } catch (RuntimeException $exception) {
            $this->assertSame('synthetic crash after provider acceptance', $exception->getMessage());
        }

        $this->assertDatabaseHas('notification_outbox', ['id' => $outboxId, 'status' => 'pending']);
        DB::table('notification_outbox')->where('id', $outboxId)->update(['available_at' => now()]);
        $job->handle($transport);

        $this->assertCount(2, $transport->calls);
        $this->assertSame($transport->calls[0]['idempotency_key'], $transport->calls[1]['idempotency_key']);
        $this->assertCount(1, $transport->accepted);
        $this->assertDatabaseHas('notification_outbox', [
            'id' => $outboxId,
            'status' => 'sent',
            'attempts' => 2,
        ]);
    }

    public function test_pending_outbox_relay_requeues_rows_when_the_first_dispatch_was_lost(): void
    {
        Queue::fake();
        $user = $this->createUser();
        $outboxId = app(NotificationOutboxService::class)->queuePasswordReset($user, 'relay-recovery-token');

        DB::table('notification_outbox')->where('id', $outboxId)->update([
            'last_dispatched_at' => now()->subMinutes(6),
        ]);

        Artisan::call('notifications:outbox-dispatch', ['--limit' => 10]);

        $this->assertCount(2, Queue::pushed(DeliverNotificationOutboxJob::class));
        $this->assertDatabaseHas('notification_outbox', ['id' => $outboxId, 'status' => 'pending']);
    }

    public function test_pending_outbox_relay_recovers_expired_worker_claims_without_requeueing_active_claims(): void
    {
        Queue::fake();

        $user = $this->createUser();
        $expiredId = app(NotificationOutboxService::class)->queuePasswordReset($user, 'expired-lease-token');
        $activeUser = User::query()->create([
            'name' => 'RAVEN23 Active Lease',
            'email' => 'active-'.bin2hex(random_bytes(5)).'@example.test',
            'username' => 'active_'.bin2hex(random_bytes(5)),
            'password' => 'Queue-Test-Password-42!',
        ]);
        $activeId = app(NotificationOutboxService::class)->queuePasswordReset($activeUser, 'active-lease-token');

        DB::table('notification_outbox')->where('id', $expiredId)->update([
            'status' => 'processing',
            'claimed_at' => now()->subMinutes(2),
            'last_dispatched_at' => now(),
        ]);
        DB::table('notification_outbox')->where('id', $activeId)->update([
            'status' => 'processing',
            'claimed_at' => now(),
            'last_dispatched_at' => now(),
        ]);

        Artisan::call('notifications:outbox-dispatch', ['--limit' => 10]);

        $this->assertCount(3, Queue::pushed(DeliverNotificationOutboxJob::class));
        $this->assertDatabaseHas('notification_outbox', [
            'id' => $expiredId,
            'status' => 'pending',
            'claimed_at' => null,
        ]);
        $this->assertDatabaseHas('notification_outbox', [
            'id' => $activeId,
            'status' => 'processing',
        ]);
    }

    public function test_push_outbox_is_disabled_by_default_and_does_not_create_delivery_events(): void
    {
        Queue::fake();
        $user = $this->createUser();
        UserPushSubscription::query()->create([
            'user_id' => $user->getKey(),
            'provider' => 'fcm',
            'token_hash' => hash_hmac('sha256', 'fcm:synthetic-fcm-token', (string) config('app.key')),
            'token' => 'synthetic-fcm-token-0123456789abcdef',
            'platform' => 'android',
            'last_seen_at' => now(),
        ]);

        $ids = app(NotificationOutboxService::class)->queuePush(
            $user,
            'media-ready:'.$user->getKey(),
            'Media ready',
            'Your upload has finished.',
        );

        $this->assertSame([], $ids);
        $this->assertDatabaseCount('notification_outbox', 0);
        Queue::assertNothingPushed();
    }

    public function test_push_outbox_encrypts_and_deduplicates_one_event_per_selected_subscription(): void
    {
        Queue::fake();
        config([
            'services.raven23_push.enabled' => true,
            'services.raven23_push.provider' => 'fcm',
        ]);
        $user = $this->createUser();
        $fcmToken = 'synthetic-fcm-token-0123456789abcdef';
        UserPushSubscription::query()->create([
            'user_id' => $user->getKey(),
            'provider' => 'fcm',
            'token_hash' => hash_hmac('sha256', 'fcm:'.$fcmToken, (string) config('app.key')),
            'token' => $fcmToken,
            'platform' => 'android',
            'last_seen_at' => now(),
        ]);
        $oneSignalId = '11111111-1111-4111-8111-111111111111';
        UserPushSubscription::query()->create([
            'user_id' => $user->getKey(),
            'provider' => 'onesignal',
            'token_hash' => hash_hmac('sha256', 'onesignal:'.$oneSignalId, (string) config('app.key')),
            'token' => $oneSignalId,
            'platform' => 'tv',
            'last_seen_at' => now(),
        ]);

        $service = app(NotificationOutboxService::class);
        $first = $service->queuePush($user, 'media-ready:'.$user->getKey(), 'Media ready', 'Your upload has finished.', ['media_id' => 'test-media-42']);
        $second = $service->queuePush($user, 'media-ready:'.$user->getKey(), 'Media ready', 'Your upload has finished.', ['media_id' => 'test-media-42']);

        $this->assertCount(1, $first);
        $this->assertSame($first, $second);
        $this->assertDatabaseCount('notification_outbox', 1);
        $record = DB::table('notification_outbox')->where('id', $first[0])->first();
        $this->assertSame('push_delivery', $record->notification_type);
        $this->assertSame('pending', $record->status);
        $this->assertStringNotContainsString('Media ready', $record->encrypted_payload);
        $this->assertStringNotContainsString($fcmToken, $record->encrypted_payload);
        Queue::assertPushedOn('push', DeliverNotificationOutboxJob::class);
        $this->assertCount(1, Queue::pushed(DeliverNotificationOutboxJob::class));
    }

    public function test_push_outbox_pages_all_subscriptions_without_dropping_rows_at_chunk_boundaries(): void
    {
        Queue::fake();
        config([
            'services.raven23_push.enabled' => true,
            'services.raven23_push.provider' => 'fcm',
        ]);
        $user = $this->createUser();

        // Cross multiple 100-row query chunks. This verifies an internal
        // database fetch size, not a per-account subscription/fan-out cap.
        for ($index = 1; $index <= 205; $index++) {
            $token = sprintf('synthetic-fcm-token-%04d-0123456789abcdef', $index);
            UserPushSubscription::query()->create([
                'user_id' => $user->getKey(),
                'provider' => 'fcm',
                'token_hash' => hash_hmac('sha256', 'fcm:'.$token, (string) config('app.key')),
                'token' => $token,
                'platform' => 'android',
                'last_seen_at' => now(),
            ]);
        }

        $ids = app(NotificationOutboxService::class)->queuePush(
            $user,
            'chunked-fan-out:'.$user->getKey(),
            'Media ready',
            'Your upload has finished.',
        );

        $this->assertCount(205, $ids);
        $this->assertCount(205, array_unique($ids));
        $this->assertDatabaseCount('notification_outbox', 205);
        $this->assertCount(205, Queue::pushed(DeliverNotificationOutboxJob::class));
    }

    public function test_push_outbox_uses_the_provider_transport_and_replays_with_the_same_idempotency_key(): void
    {
        Queue::fake();
        config([
            'services.raven23_push.enabled' => true,
            'services.raven23_push.provider' => 'fcm',
        ]);
        $user = $this->createUser();
        $token = 'synthetic-fcm-token-replay-0123456789abcdef';
        UserPushSubscription::query()->create([
            'user_id' => $user->getKey(),
            'provider' => 'fcm',
            'token_hash' => hash_hmac('sha256', 'fcm:'.$token, (string) config('app.key')),
            'token' => $token,
            'platform' => 'android',
            'last_seen_at' => now(),
        ]);

        $fake = new PushNotificationTransportFake;
        $fake->crashAfterFirstAcceptance = true;
        $this->app->instance(PushNotificationTransport::class, $fake);
        $transport = app(NotificationOutboxTransport::class);
        $ids = app(NotificationOutboxService::class)->queuePush(
            $user,
            'release-ready:'.$user->getKey(),
            'Release ready',
            'A new release is ready.',
            ['release_id' => '42'],
        );
        $this->assertCount(1, $ids);
        $outboxId = $ids[0];
        // Provider selection may change after enqueue; queued events retain their original target.
        config(['services.raven23_push.provider' => 'onesignal']);
        $job = new DeliverNotificationOutboxJob($outboxId, 'push');

        try {
            $job->handle($transport);
            $this->fail('The synthetic push transport should crash after provider acceptance.');
        } catch (RuntimeException $exception) {
            $this->assertSame('synthetic push transport crash after acceptance', $exception->getMessage());
        }

        $this->assertDatabaseHas('notification_outbox', ['id' => $outboxId, 'status' => 'pending']);
        DB::table('notification_outbox')->where('id', $outboxId)->update(['available_at' => now()]);
        $job->handle($transport);

        $this->assertCount(2, $fake->calls);
        $this->assertSame($token, $fake->calls[0]['token']);
        $this->assertSame('fcm', $fake->calls[0]['provider']);
        $this->assertSame($fake->calls[0]['idempotency_key'], $fake->calls[1]['idempotency_key']);
        $this->assertCount(1, $fake->accepted);
        $this->assertSame('Release ready', $fake->calls[0]['message']['title']);
        $this->assertDatabaseHas('notification_outbox', ['id' => $outboxId, 'status' => 'sent', 'attempts' => 2]);
    }

    public function test_push_outbox_does_not_send_to_a_subscription_removed_before_delivery(): void
    {
        Queue::fake();
        config([
            'services.raven23_push.enabled' => true,
            'services.raven23_push.provider' => 'fcm',
        ]);
        $user = $this->createUser();
        $subscription = UserPushSubscription::query()->create([
            'user_id' => $user->getKey(),
            'provider' => 'fcm',
            'token_hash' => hash_hmac('sha256', 'fcm:revoked-token', (string) config('app.key')),
            'token' => 'revoked-token-synthetic',
            'platform' => 'android',
            'last_seen_at' => now(),
        ]);
        $fake = new PushNotificationTransportFake;
        $this->app->instance(PushNotificationTransport::class, $fake);
        $transport = app(NotificationOutboxTransport::class);
        $ids = app(NotificationOutboxService::class)->queuePush($user, 'security-alert:'.$user->getKey(), 'Security alert', 'Review your account activity.');
        $this->assertCount(1, $ids);

        $subscription->delete();
        (new DeliverNotificationOutboxJob($ids[0], 'push'))->handle($transport);

        $this->assertSame([], $fake->calls);
        $this->assertDatabaseHas('notification_outbox', ['id' => $ids[0], 'status' => 'sent']);
    }

    public function test_outbox_relay_preserves_due_push_when_global_delivery_is_disabled(): void
    {
        Queue::fake();
        config([
            'services.raven23_push.enabled' => true,
            'services.raven23_push.provider' => 'fcm',
        ]);
        $user = $this->createUser();
        $token = 'synthetic-fcm-paused-relay-0123456789abcdef';
        UserPushSubscription::query()->create([
            'user_id' => $user->getKey(),
            'provider' => 'fcm',
            'token_hash' => hash_hmac('sha256', 'fcm:'.$token, (string) config('app.key')),
            'token' => $token,
            'platform' => 'android',
            'last_seen_at' => now(),
        ]);

        $ids = app(NotificationOutboxService::class)->queuePush(
            $user,
            'paused-relay:'.$user->getKey(),
            'Paused delivery',
            'This push must remain queued.',
        );
        $this->assertCount(1, $ids);
        $outboxId = $ids[0];
        $this->assertCount(1, Queue::pushed(DeliverNotificationOutboxJob::class));

        $staleDispatch = now()->subMinutes(6);
        DB::table('notification_outbox')->where('id', $outboxId)->update([
            'last_dispatched_at' => $staleDispatch,
        ]);
        config(['services.raven23_push.enabled' => false]);

        $this->assertSame(0, Artisan::call('notifications:outbox-dispatch', ['--limit' => 10]));

        $this->assertCount(1, Queue::pushed(DeliverNotificationOutboxJob::class));
        $this->assertDatabaseHas('notification_outbox', [
            'id' => $outboxId,
            'notification_type' => 'push_delivery',
            'status' => 'pending',
        ]);
        $lastDispatch = DB::table('notification_outbox')->where('id', $outboxId)->value('last_dispatched_at');
        $this->assertSame($staleDispatch->timestamp, strtotime((string) $lastDispatch));
    }

    public function test_push_delivery_obeys_the_global_disable_switch_after_enqueue(): void
    {
        Queue::fake();
        config([
            'services.raven23_push.enabled' => true,
            'services.raven23_push.provider' => 'fcm',
        ]);
        $user = $this->createUser();
        $token = 'synthetic-fcm-disable-switch-0123456789abcdef';
        UserPushSubscription::query()->create([
            'user_id' => $user->getKey(),
            'provider' => 'fcm',
            'token_hash' => hash_hmac('sha256', 'fcm:'.$token, (string) config('app.key')),
            'token' => $token,
            'platform' => 'android',
            'last_seen_at' => now(),
        ]);
        $fake = new PushNotificationTransportFake;
        $this->app->instance(PushNotificationTransport::class, $fake);
        $ids = app(NotificationOutboxService::class)->queuePush(
            $user,
            'disable-switch:'.$user->getKey(),
            'Security update',
            'A security update is available.',
        );
        $this->assertCount(1, $ids);

        config(['services.raven23_push.enabled' => false]);
        $transport = app(NotificationOutboxTransport::class);
        (new DeliverNotificationOutboxJob($ids[0], 'push'))->handle($transport);

        $this->assertSame([], $fake->calls);
        $this->assertDatabaseHas('notification_outbox', [
            'id' => $ids[0],
            'status' => 'pending',
            'attempts' => 0,
            'claimed_at' => null,
        ]);
        $this->assertNull(DB::table('notification_outbox')->where('id', $ids[0])->value('last_error_type'));
    }

    public function test_previously_queued_push_pauses_without_consuming_attempts_and_resumes_after_reenable(): void
    {
        config([
            'services.raven23_push.enabled' => true,
            'services.raven23_push.provider' => 'fcm',
        ]);
        $user = $this->createUser();
        $token = 'synthetic-fcm-pause-resume-0123456789abcdef';
        UserPushSubscription::query()->create([
            'user_id' => $user->getKey(),
            'provider' => 'fcm',
            'token_hash' => hash_hmac('sha256', 'fcm:'.$token, (string) config('app.key')),
            'token' => $token,
            'platform' => 'android',
            'last_seen_at' => now(),
        ]);

        $fake = new PushNotificationTransportFake;
        $this->app->instance(PushNotificationTransport::class, $fake);
        $ids = app(NotificationOutboxService::class)->queuePush(
            $user,
            'pause-resume:'.$user->getKey(),
            'Security update',
            'A security update is available.',
        );
        $this->assertCount(1, $ids);
        $outboxId = $ids[0];
        $idempotencyKey = DB::table('notification_outbox')->where('id', $outboxId)->value('idempotency_key');
        $this->assertDatabaseCount('jobs', 1);
        DB::table('notification_outbox')->where('id', $outboxId)->update([
            'status' => 'processing',
            'attempts' => 2,
            'claimed_at' => now()->subMinutes(2),
            'last_dispatched_at' => now()->subSeconds(301),
        ]);

        config(['services.raven23_push.enabled' => false]);
        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--queue' => 'push',
            '--sleep' => 0,
            '--tries' => 5,
            '--timeout' => 10,
            '--quiet' => true,
        ]);

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertSame([], $fake->calls);
        $this->assertDatabaseHas('notification_outbox', [
            'id' => $outboxId,
            'status' => 'pending',
            'attempts' => 2,
            'claimed_at' => null,
        ]);

        $this->travel(301)->seconds();
        config(['services.raven23_push.enabled' => true]);
        $this->assertSame(0, Artisan::call('notifications:outbox-dispatch'));
        $this->assertDatabaseCount('jobs', 1);

        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--queue' => 'push',
            '--sleep' => 0,
            '--tries' => 5,
            '--timeout' => 10,
            '--quiet' => true,
        ]);

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseHas('notification_outbox', [
            'id' => $outboxId,
            'status' => 'sent',
            'attempts' => 3,
        ]);
        $this->assertCount(1, $fake->calls);
        $this->assertSame($idempotencyKey, $fake->calls[0]['idempotency_key']);
    }

    public function test_push_outbox_does_not_fan_out_to_subscriptions_stale_for_more_than_ninety_days(): void
    {
        Queue::fake();
        config([
            'services.raven23_push.enabled' => true,
            'services.raven23_push.provider' => 'fcm',
        ]);
        $user = $this->createUser();
        $activeToken = 'synthetic-fcm-active-0123456789abcdef';
        $staleToken = 'TEST_ONLY_STALE_FCM_TOKEN_000000000000000000000000';
        foreach ([[$activeToken, now()], [$staleToken, now()->subDays(91)]] as [$token, $lastSeen]) {
            UserPushSubscription::query()->create([
                'user_id' => $user->getKey(),
                'provider' => 'fcm',
                'token_hash' => hash_hmac('sha256', 'fcm:'.$token, (string) config('app.key')),
                'token' => $token,
                'platform' => 'android',
                'last_seen_at' => $lastSeen,
            ]);
        }

        $ids = app(NotificationOutboxService::class)->queuePush(
            $user,
            'active-only:'.$user->getKey(),
            'Media ready',
            'Your upload has finished.',
        );
        $this->assertCount(1, $ids);
        $record = DB::table('notification_outbox')->where('id', $ids[0])->first();
        $payload = json_decode(Crypt::decryptString($record->encrypted_payload), true, 512, JSON_THROW_ON_ERROR);
        $expected = UserPushSubscription::query()
            ->where('token_hash', hash_hmac('sha256', 'fcm:'.$activeToken, (string) config('app.key')))
            ->value('id');
        $this->assertSame((int) $expected, (int) $payload['subscription_id']);
    }

    public function test_outbox_retention_redacts_sent_and_failed_payloads_but_preserves_pending_and_processing(): void
    {
        $user = $this->createUser();
        $ids = [];
        foreach (['sent-old', 'failed-old', 'pending-old', 'processing-old', 'sent-boundary', 'failed-boundary'] as $token) {
            $ids[$token] = app(NotificationOutboxService::class)->queuePasswordReset($user, $token.'-secret');
        }

        $now = now();
        DB::table('notification_outbox')->where('id', $ids['sent-old'])->update([
            'status' => 'sent',
            'sent_at' => $now->copy()->subDays(8),
        ]);
        DB::table('notification_outbox')->where('id', $ids['failed-old'])->update([
            'status' => 'failed',
            'updated_at' => $now->copy()->subDays(31),
            'last_error_type' => RuntimeException::class,
        ]);
        DB::table('notification_outbox')->where('id', $ids['pending-old'])->update([
            'created_at' => $now->copy()->subDays(100),
            'updated_at' => $now->copy()->subDays(100),
            'available_at' => $now->copy()->subDays(99),
        ]);
        DB::table('notification_outbox')->where('id', $ids['processing-old'])->update([
            'status' => 'processing',
            'claimed_at' => $now->copy()->subDays(50),
            'updated_at' => $now->copy()->subDays(50),
        ]);
        DB::table('notification_outbox')->where('id', $ids['sent-boundary'])->update([
            'status' => 'sent',
            'sent_at' => $now->copy()->subDays(7)->addSecond(),
        ]);
        DB::table('notification_outbox')->where('id', $ids['failed-boundary'])->update([
            'status' => 'failed',
            'updated_at' => $now->copy()->subDays(30)->addSecond(),
        ]);

        $originalKey = DB::table('notification_outbox')->where('id', $ids['sent-old'])->value('idempotency_key');
        $originalPending = DB::table('notification_outbox')->where('id', $ids['pending-old'])->value('encrypted_payload');
        $this->assertSame(0, Artisan::call('notifications:outbox-prune'));

        $sent = DB::table('notification_outbox')->where('id', $ids['sent-old'])->first();
        $failed = DB::table('notification_outbox')->where('id', $ids['failed-old'])->first();
        $this->assertSame('sent', $sent->status);
        $this->assertSame('failed', $failed->status);
        $this->assertSame([], json_decode(Crypt::decryptString($sent->encrypted_payload), true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame([], json_decode(Crypt::decryptString($failed->encrypted_payload), true, 512, JSON_THROW_ON_ERROR));
        $this->assertNotNull($sent->payload_redacted_at);
        $this->assertNotNull($failed->payload_redacted_at);
        $this->assertSame($originalKey, $sent->idempotency_key);
        $this->assertSame($originalPending, DB::table('notification_outbox')->where('id', $ids['pending-old'])->value('encrypted_payload'));
        $this->assertNull(DB::table('notification_outbox')->where('id', $ids['pending-old'])->value('payload_redacted_at'));
        $this->assertNull(DB::table('notification_outbox')->where('id', $ids['processing-old'])->value('payload_redacted_at'));
        $this->assertNull(DB::table('notification_outbox')->where('id', $ids['sent-boundary'])->value('payload_redacted_at'));
        $this->assertNull(DB::table('notification_outbox')->where('id', $ids['failed-boundary'])->value('payload_redacted_at'));
    }

    public function test_outbox_retention_cleanup_respects_batch_limit_for_each_terminal_state(): void
    {
        $user = $this->createUser();
        $ids = [];
        for ($index = 0; $index < 4; $index++) {
            $ids[] = app(NotificationOutboxService::class)->queuePasswordReset($user, 'batch-retention-'.$index);
        }

        $old = now()->subDays(40);
        DB::table('notification_outbox')->whereIn('id', [$ids[0], $ids[1]])->update([
            'status' => 'sent',
            'sent_at' => $old,
        ]);
        DB::table('notification_outbox')->whereIn('id', [$ids[2], $ids[3]])->update([
            'status' => 'failed',
            'updated_at' => $old,
        ]);

        $this->assertSame(0, Artisan::call('notifications:outbox-prune', ['--limit' => 1]));
        $this->assertSame(1, DB::table('notification_outbox')->where('status', 'sent')->whereNotNull('payload_redacted_at')->count());
        $this->assertSame(1, DB::table('notification_outbox')->where('status', 'failed')->whereNotNull('payload_redacted_at')->count());
    }

    public function test_stale_push_cleanup_deletes_only_subscriptions_older_than_ninety_days(): void
    {
        $user = $this->createUser();
        $stale = UserPushSubscription::query()->create([
            'user_id' => $user->getKey(),
            'provider' => 'fcm',
            'token_hash' => hash_hmac('sha256', 'fcm:stale-policy-token', (string) config('app.key')),
            'token' => 'stale-policy-token-encrypted',
            'platform' => 'android',
            'last_seen_at' => now()->subDays(91),
        ]);
        $boundary = UserPushSubscription::query()->create([
            'user_id' => $user->getKey(),
            'provider' => 'fcm',
            'token_hash' => hash_hmac('sha256', 'fcm:boundary-policy-token', (string) config('app.key')),
            'token' => 'boundary-policy-token-encrypted',
            'platform' => 'android',
            'last_seen_at' => now()->subDays(90),
        ]);
        $unknown = UserPushSubscription::query()->create([
            'user_id' => $user->getKey(),
            'provider' => 'onesignal',
            'token_hash' => hash_hmac('sha256', 'onesignal:unknown-policy-token', (string) config('app.key')),
            'token' => 'unknown-policy-token-encrypted',
            'platform' => 'tv',
            'last_seen_at' => null,
        ]);

        $this->assertSame(0, Artisan::call('notifications:push-subscriptions-prune'));
        $this->assertDatabaseMissing('user_push_subscriptions', ['id' => $stale->getKey()]);
        $this->assertDatabaseHas('user_push_subscriptions', ['id' => $boundary->getKey()]);
        $this->assertDatabaseHas('user_push_subscriptions', ['id' => $unknown->getKey()]);
    }

    public function test_outbox_status_reports_aggregate_health_without_exposing_private_fields(): void
    {
        config(['notifications.worker_queues' => ['mail', 'push', 'default']]);
        $user = $this->createUser();
        $service = app(NotificationOutboxService::class);
        $ids = [];
        for ($index = 0; $index < 6; $index++) {
            $ids[] = $service->queuePasswordReset($user, 'outbox-status-secret-token-'.$index);
        }

        $now = now();
        DB::table('notification_outbox')->where('id', $ids[0])->update([
            'created_at' => $now->copy()->subSeconds(90),
            'available_at' => $now->copy()->subSeconds(30),
        ]);
        DB::table('notification_outbox')->where('id', $ids[1])->update([
            'created_at' => $now->copy()->subSeconds(10),
            'available_at' => $now->copy()->addMinutes(5),
        ]);
        DB::table('notification_outbox')->where('id', $ids[2])->update([
            'created_at' => $now->copy()->subMinutes(2),
            'status' => 'processing',
            'claimed_at' => $now->copy()->subSeconds(120),
        ]);
        DB::table('notification_outbox')->where('id', $ids[3])->update([
            'created_at' => $now->copy()->subSeconds(20),
            'status' => 'processing',
            'claimed_at' => $now->copy()->subSeconds(5),
        ]);
        DB::table('notification_outbox')->where('id', $ids[4])->update([
            'status' => 'sent',
            'sent_at' => $now,
        ]);
        DB::table('notification_outbox')->where('id', $ids[5])->update([
            'status' => 'failed',
            'last_error_type' => RuntimeException::class,
        ]);

        Queue::pushOn('push', new FailingQueueJob);

        $mailJobIds = DB::table('jobs')->where('queue', 'mail')->orderBy('id')->pluck('id')->all();
        $this->assertCount(6, $mailJobIds);
        DB::table('jobs')->where('id', $mailJobIds[0])->update([
            'available_at' => $now->copy()->addMinutes(5)->timestamp,
        ]);
        DB::table('jobs')->where('id', $mailJobIds[1])->update([
            'reserved_at' => $now->timestamp,
        ]);
        DB::table('jobs')->where('id', $mailJobIds[2])->update([
            'available_at' => $now->copy()->subSeconds(95)->timestamp,
        ]);

        $failedProvider = app('queue.failer');
        $failedProvider->log(
            'database',
            'mail',
            json_encode([
                'uuid' => (string) Str::uuid(),
                'displayName' => 'private-failed-mail-job-name',
                'data' => ['secret' => 'private-failed-mail-payload'],
            ], JSON_THROW_ON_ERROR),
            new RuntimeException('private-failed-mail-exception'),
        );
        $failedProvider->log(
            'database',
            'push',
            json_encode([
                'uuid' => (string) Str::uuid(),
                'displayName' => 'private-failed-push-job-name',
            ], JSON_THROW_ON_ERROR),
            new RuntimeException('private-failed-push-exception'),
        );

        $this->assertSame(0, Artisan::call('notifications:outbox-status', ['--json' => true]));
        $output = Artisan::output();
        $summary = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('database', $summary['queue_connection']);
        $queues = collect($summary['queue_depth_by_queue'])->keyBy('queue');
        $this->assertSame(6, $queues['mail']['reported_size']);
        $this->assertSame(4, $queues['mail']['driver_reported_pending_size']);
        $this->assertSame('available', $queues['mail']['pending_size_status']);
        $this->assertSame(1, $queues['mail']['driver_reported_delayed_size']);
        $this->assertSame(1, $queues['mail']['driver_reported_reserved_size']);
        $this->assertGreaterThanOrEqual(95, $queues['mail']['oldest_pending_reference_age_seconds']);
        $this->assertSame('available', $queues['mail']['oldest_pending_reference_status']);
        $this->assertSame(1, $queues['push']['reported_size']);
        $this->assertSame(1, $queues['push']['driver_reported_pending_size']);
        $this->assertSame(0, $queues['push']['driver_reported_delayed_size']);
        $this->assertSame(0, $queues['push']['driver_reported_reserved_size']);
        $this->assertSame('available', $queues['push']['oldest_pending_reference_status']);
        $this->assertSame(0, $queues['default']['reported_size']);
        $this->assertSame(0, $queues['default']['driver_reported_pending_size']);
        $this->assertNull($queues['default']['oldest_pending_reference_age_seconds']);
        $this->assertSame('empty', $queues['default']['oldest_pending_reference_status']);

        $failedJobs = collect($summary['failed_jobs_by_queue'])->keyBy('queue');
        $this->assertSame(1, $failedJobs['mail']['failed_job_count']);
        $this->assertSame('available', $failedJobs['mail']['status']);
        $this->assertSame(1, $failedJobs['push']['failed_job_count']);
        $this->assertSame(0, $failedJobs['default']['failed_job_count']);
        $this->assertSame(1, $summary['pending_due_count']);
        $this->assertSame(1, $summary['pending_scheduled_count']);
        $this->assertSame(2, $summary['processing_count']);
        $this->assertSame(1, $summary['expired_claim_count']);
        $this->assertSame(1, $summary['failed_count']);
        $this->assertSame(1, $summary['sent_count']);
        $this->assertGreaterThanOrEqual(90, $summary['oldest_due_pending_age_seconds']);
        $this->assertNotEmpty($summary['by_type_and_status']);
        $this->assertStringNotContainsString($user->email, $output);
        $this->assertStringNotContainsString('outbox-status-secret-token', $output);
        $this->assertStringNotContainsString('user_id', $output);
        $this->assertStringNotContainsString('encrypted_payload', $output);
        $this->assertStringNotContainsString('last_error_type', $output);
        $this->assertStringNotContainsString('private-failed-mail-job-name', $output);
        $this->assertStringNotContainsString('private-failed-mail-payload', $output);
        $this->assertStringNotContainsString('private-failed-mail-exception', $output);
        $this->assertStringNotContainsString('private-failed-push-job-name', $output);
        $this->assertStringNotContainsString('private-failed-push-exception', $output);
        $this->assertArrayNotHasKey('failed_job_id', $summary);
        $this->assertArrayNotHasKey('exception', $summary);
    }

    public function test_outbox_status_does_not_guess_oldest_age_or_failed_job_count_for_unsupported_driver_capabilities(): void
    {
        config([
            'notifications.worker_queues' => ['mail'],
            'queue.failed.driver' => 'dynamodb',
        ]);

        $queueConnection = new class
        {
            public function size($queue = null): int
            {
                return 1;
            }

            public function pendingSize($queue = null): int
            {
                return 1;
            }

            public function delayedSize($queue = null): int
            {
                return 0;
            }

            public function reservedSize($queue = null): int
            {
                return 0;
            }

            public function creationTimeOfOldestPendingJob($queue = null): ?int
            {
                return null;
            }
        };

        Queue::shouldReceive('connection')
            ->once()
            ->with('database')
            ->andReturn($queueConnection);

        $this->assertSame(0, Artisan::call('notifications:outbox-status', ['--json' => true]));
        $summary = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $mail = $summary['queue_depth_by_queue'][0];
        $failed = $summary['failed_jobs_by_queue'][0];

        $this->assertSame(1, $mail['driver_reported_pending_size']);
        $this->assertNull($mail['oldest_pending_reference_age_seconds']);
        $this->assertSame('not_reported_by_driver', $mail['oldest_pending_reference_status']);
        $this->assertNull($failed['failed_job_count']);
        $this->assertSame('unsupported', $failed['status']);
    }

    public function test_outbox_status_marks_failed_job_counts_disabled_when_null_provider_is_configured(): void
    {
        config([
            'notifications.worker_queues' => ['mail'],
            'queue.failed.driver' => 'null',
        ]);
        $this->app->forgetInstance('queue.failer');

        $this->assertSame(0, Artisan::call('notifications:outbox-status', ['--json' => true]));
        $summary = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $failed = $summary['failed_jobs_by_queue'][0];

        $this->assertNull($failed['failed_job_count']);
        $this->assertSame('disabled', $failed['status']);
    }

    public function test_database_worker_retries_transient_outbox_delivery_failures_and_dead_letters_after_three_exceptions(): void
    {
        $transport = new TransientFailingNotificationOutboxTransportFake;
        $this->app->instance(NotificationOutboxTransport::class, $transport);

        $user = $this->createUser();
        $outboxId = app(NotificationOutboxService::class)->queuePasswordReset(
            $user,
            'transient-worker-failure-token',
        );

        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseHas('notification_outbox', [
            'id' => $outboxId,
            'status' => 'pending',
            'attempts' => 0,
        ]);

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                Artisan::call('queue:work', [
                    'connection' => 'database',
                    '--once' => true,
                    '--queue' => 'mail',
                    '--sleep' => 0,
                    '--tries' => 5,
                    '--timeout' => 10,
                    '--quiet' => true,
                ]);
            } catch (Throwable) {
                // Laravel may rethrow the terminal queue exception after recording it.
            }

            $this->assertCount($attempt, $transport->calls);

            if ($attempt < 3) {
                $this->assertDatabaseHas('notification_outbox', [
                    'id' => $outboxId,
                    'status' => 'pending',
                    'attempts' => $attempt,
                ]);
                $this->assertDatabaseCount('jobs', 1);

                // Advance past the job and outbox backoff without sleeping in CI.
                $this->travel($attempt === 1 ? 11 : 31)->seconds();
            }
        }

        $this->assertDatabaseHas('notification_outbox', [
            'id' => $outboxId,
            'status' => 'failed',
            'attempts' => 3,
            'last_error_type' => RuntimeException::class,
            'claimed_at' => null,
            'sent_at' => null,
        ]);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertSame(
            $transport->calls[0]['idempotency_key'],
            $transport->calls[1]['idempotency_key'],
        );
        $this->assertSame(
            $transport->calls[1]['idempotency_key'],
            $transport->calls[2]['idempotency_key'],
        );
        $this->assertStringNotContainsString(
            'transient-worker-failure-token',
            (string) DB::table('failed_jobs')->value('payload'),
        );
    }

    private function insertFailedOutboxRecord(User $user, string $token, int $daysOld, bool $redacted = false): string
    {
        $id = (string) Str::uuid();
        $now = now();
        $payload = Crypt::encryptString(json_encode(
            $redacted ? [] : ['token' => $token],
            JSON_THROW_ON_ERROR,
        ));

        DB::table('notification_outbox')->insert([
            'id' => $id,
            'user_id' => $user->getKey(),
            'idempotency_key' => hash_hmac('sha256', 'manual-replay-test:'.$id, (string) config('app.key')),
            'notification_type' => 'password_reset',
            'encrypted_payload' => $payload,
            'status' => 'failed',
            'attempts' => 3,
            'available_at' => $now,
            'claimed_at' => null,
            'last_dispatched_at' => null,
            'sent_at' => null,
            'last_error_type' => RuntimeException::class,
            'payload_redacted_at' => $redacted ? $now : null,
            'created_at' => $now->copy()->subDays($daysOld),
            'updated_at' => $now->copy()->subDays($daysOld),
        ]);

        return $id;
    }

    public function test_failed_notification_can_be_manually_replayed_before_the_thirty_day_redaction_window(): void
    {
        Queue::fake();
        $user = $this->createUser();
        $token = 'manual-replay-token-retained';
        $outboxId = $this->insertFailedOutboxRecord($user, $token, 29);
        $original = DB::table('notification_outbox')->where('id', $outboxId)->first();

        $this->assertSame(0, Artisan::call('notifications:outbox-replay', ['id' => $outboxId]));
        $replayed = DB::table('notification_outbox')->where('id', $outboxId)->first();

        $this->assertSame('pending', $replayed->status);
        $this->assertSame(3, (int) $replayed->attempts);
        $this->assertSame($original->idempotency_key, $replayed->idempotency_key);
        $this->assertSame($token, json_decode(Crypt::decryptString($replayed->encrypted_payload), true, 512, JSON_THROW_ON_ERROR)['token']);
        $this->assertNull($replayed->payload_redacted_at);
        Queue::assertPushedOn('mail', DeliverNotificationOutboxJob::class);
        $this->assertCount(1, Queue::pushed(DeliverNotificationOutboxJob::class));
    }

    public function test_failed_notification_replay_rejects_expired_or_redacted_payloads(): void
    {
        Queue::fake();
        $user = $this->createUser();
        $expiredId = $this->insertFailedOutboxRecord($user, 'expired-replay-token', 31);
        $redactedId = $this->insertFailedOutboxRecord($user, 'redacted-replay-token', 31, true);

        $this->assertSame(1, Artisan::call('notifications:outbox-replay', ['id' => $expiredId]));
        $this->assertSame(1, Artisan::call('notifications:outbox-replay', ['id' => $redactedId]));
        $this->assertDatabaseHas('notification_outbox', ['id' => $expiredId, 'status' => 'failed']);
        $this->assertDatabaseHas('notification_outbox', ['id' => $redactedId, 'status' => 'failed']);
        Queue::assertNothingPushed();
    }

    public function test_queue_worker_telemetry_tracks_worker_lifecycle_and_job_attempts_without_job_identifiers(): void
    {
        $telemetry = app(QueueWorkerTelemetry::class);
        $telemetry->onWorkerStarting(new WorkerStarting(
            'database',
            'mail,push,default',
            new WorkerOptions('default'),
        ));

        $worker = DB::table('queue_worker_heartbeats')->sole();
        $this->assertSame('default', $worker->display_name);
        $this->assertSame('database', $worker->connection_name);
        $this->assertSame(['mail', 'push', 'default'], json_decode($worker->queues, true, 512, JSON_THROW_ON_ERROR));
        $this->assertNull($worker->stopped_at);

        $job = Mockery::mock(Job::class);
        $job->shouldReceive('hasFailed')->andReturn(false);
        $telemetry->onJobProcessing(new JobProcessing('database', $job));
        $this->assertNotNull(DB::table('queue_worker_heartbeats')->value('current_job_started_at'));

        $telemetry->onJobAttempted(new JobAttempted('database', $job, null, 123.6, 18.0));
        $worker = DB::table('queue_worker_heartbeats')->sole();
        $this->assertNull($worker->current_job_started_at);
        $this->assertSame(124, (int) $worker->last_attempt_duration_ms);
        $this->assertSame(1, (int) $worker->successful_attempts);
        $this->assertSame(0, (int) $worker->failed_attempts);

        $failedJob = Mockery::mock(Job::class);
        $failedJob->shouldReceive('hasFailed')->andReturn(true);
        $telemetry->onJobProcessing(new JobProcessing('database', $failedJob));
        $telemetry->onJobAttempted(new JobAttempted('database', $failedJob, new RuntimeException('synthetic'), 42.0, 20.0));

        $telemetry->onWorkerStopping(new WorkerStopping(
            0,
            new WorkerOptions('default'),
            WorkerStopReason::QueueEmpty,
        ));

        $worker = DB::table('queue_worker_heartbeats')->sole();
        $this->assertNotNull($worker->stopped_at);
        $this->assertSame(0, (int) $worker->exit_status);
        $this->assertSame('empty', $worker->stop_reason_code);
        $this->assertSame(1, (int) $worker->successful_attempts);
        $this->assertSame(1, (int) $worker->failed_attempts);
        $this->assertSame(42, (int) $worker->last_attempt_duration_ms);
        $this->assertStringNotContainsString('synthetic', json_encode($worker, JSON_THROW_ON_ERROR));
    }

    public function test_two_worker_processes_with_the_same_display_name_receive_distinct_uuids(): void
    {
        $first = new QueueWorkerTelemetry;
        $second = new QueueWorkerTelemetry;
        $options = new WorkerOptions('default');

        $first->onWorkerStarting(new WorkerStarting('database', 'mail,push,default', $options));
        $second->onWorkerStarting(new WorkerStarting('database', 'mail,push,default', $options));

        $workers = DB::table('queue_worker_heartbeats')->orderBy('worker_id')->get();
        $this->assertCount(2, $workers);
        $this->assertCount(2, $workers->pluck('worker_id')->unique());
        $this->assertSame(['default', 'default'], $workers->pluck('display_name')->all());
    }

    public function test_queue_worker_heartbeat_is_throttled_to_the_configured_sixty_second_interval(): void
    {
        $telemetry = app(QueueWorkerTelemetry::class);
        $telemetry->onWorkerStarting(new WorkerStarting('database', 'mail', new WorkerOptions('default')));
        $before = strtotime((string) DB::table('queue_worker_heartbeats')->value('last_seen_at'));

        $this->travel(59)->seconds();
        $telemetry->onLooping(new Looping('database', 'mail', new WorkerOptions('default')));
        $this->assertSame($before, strtotime((string) DB::table('queue_worker_heartbeats')->value('last_seen_at')));

        $this->travel(2)->seconds();
        $telemetry->onLooping(new Looping('database', 'mail', new WorkerOptions('default')));
        $after = strtotime((string) DB::table('queue_worker_heartbeats')->value('last_seen_at'));
        $this->assertGreaterThanOrEqual(60, $after - $before);
    }

    public function test_queue_worker_telemetry_fails_open_when_its_database_table_is_unavailable(): void
    {
        $telemetry = app(QueueWorkerTelemetry::class);
        $telemetry->onWorkerStarting(new WorkerStarting('database', 'mail', new WorkerOptions('default')));
        Schema::dropIfExists('queue_worker_heartbeats');

        $this->travel(61)->seconds();
        $telemetry->onLooping(new Looping('database', 'mail', new WorkerOptions('default')));
        $this->assertTrue(true);
    }

    public function test_queue_worker_status_reports_first_attempt_enqueue_age_and_execution_percentiles_without_job_data(): void
    {
        $this->travelTo(now()->startOfSecond());
        $telemetry = app(QueueWorkerTelemetry::class);
        $telemetry->onWorkerStarting(new WorkerStarting('database', 'mail', new WorkerOptions('default')));

        $firstJob = Mockery::mock(Job::class);
        $firstJob->shouldReceive('getQueue')->andReturn('mail');
        $firstJob->shouldReceive('attempts')->andReturn(1);
        $firstJob->shouldReceive('payload')->andReturn([
            'createdAt' => now()->subSeconds(10)->timestamp,
            'commandName' => 'SyntheticPrivateJobName',
        ]);
        $firstJob->shouldReceive('hasFailed')->andReturn(false);
        $telemetry->onJobProcessing(new JobProcessing('database', $firstJob));
        $telemetry->onJobAttempted(new JobAttempted('database', $firstJob, null, 120.0, 18.0));

        $retryJob = Mockery::mock(Job::class);
        $retryJob->shouldReceive('getQueue')->andReturn('mail');
        $retryJob->shouldReceive('attempts')->andReturn(2);
        $retryJob->shouldReceive('payload')->andReturn([
            'createdAt' => now()->subSeconds(40)->timestamp,
            'commandName' => 'SyntheticPrivateJobName',
        ]);
        $retryJob->shouldReceive('hasFailed')->andReturn(true);
        $telemetry->onJobProcessing(new JobProcessing('database', $retryJob));
        $telemetry->onJobAttempted(new JobAttempted('database', $retryJob, new RuntimeException('private synthetic exception'), 420.0, 21.0));

        $samples = DB::table('queue_worker_attempt_metrics')->orderBy('attempt_number')->get();
        $this->assertCount(2, $samples);
        $this->assertTrue((bool) $samples[0]->first_attempt);
        $this->assertSame(1, (int) $samples[0]->attempt_number);
        $this->assertSame(10000, (int) $samples[0]->enqueue_to_attempt_age_ms);
        $this->assertSame(120, (int) $samples[0]->duration_ms);
        $this->assertTrue(filter_var($samples[0]->successful, FILTER_VALIDATE_BOOLEAN));
        $this->assertFalse(filter_var($samples[1]->first_attempt, FILTER_VALIDATE_BOOLEAN));
        $this->assertNull($samples[1]->enqueue_to_attempt_age_ms);
        $this->assertSame(420, (int) $samples[1]->duration_ms);
        $this->assertFalse(filter_var($samples[1]->successful, FILTER_VALIDATE_BOOLEAN));

        $this->assertSame(0, Artisan::call('queue-workers:status', ['--json' => true]));
        $output = Artisan::output();
        $status = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $mail = $status['attempt_metrics_by_queue']['mail'];
        $this->assertSame(2, $mail['attempt_count']);
        $this->assertSame(1, $mail['successful_attempt_count']);
        $this->assertSame(1, $mail['failed_attempt_count']);
        $this->assertSame(1, $mail['first_attempt_count']);
        $this->assertSame(10000, $mail['first_attempt_enqueue_age_p50_ms']);
        $this->assertSame(10000, $mail['first_attempt_enqueue_age_p95_ms']);
        $this->assertSame(10000, $mail['first_attempt_enqueue_age_p99_ms']);
        $this->assertSame(120, $mail['execution_duration_p50_ms']);
        $this->assertSame(420, $mail['execution_duration_p95_ms']);
        $this->assertSame(420, $mail['execution_duration_p99_ms']);
        $this->assertSame(2, $status['attempt_metrics_available_count']);
        $this->assertFalse($status['attempt_metrics_sample_truncated']);
        $this->assertStringNotContainsString('SyntheticPrivateJobName', $output);
        $this->assertStringNotContainsString('private synthetic exception', $output);
        $this->assertStringNotContainsString('job_id', $output);
        $this->assertStringNotContainsString('user_id', $output);
        $this->assertStringNotContainsString('payload', $output);
    }

    public function test_queue_worker_attempt_metrics_are_pruned_after_the_thirty_day_retention_window(): void
    {
        $telemetry = app(QueueWorkerTelemetry::class);
        $telemetry->onWorkerStarting(new WorkerStarting('database', 'mail', new WorkerOptions('default')));
        $workerId = (string) DB::table('queue_worker_heartbeats')->value('worker_id');

        $job = Mockery::mock(Job::class);
        $job->shouldReceive('getQueue')->andReturn('mail');
        $job->shouldReceive('attempts')->andReturn(1);
        $job->shouldReceive('payload')->andReturn(['createdAt' => now()->subSeconds(3)->timestamp]);
        $job->shouldReceive('hasFailed')->andReturn(false);
        $telemetry->onJobProcessing(new JobProcessing('database', $job));
        $telemetry->onJobAttempted(new JobAttempted('database', $job, null, 35.0, 16.0));

        $metricId = DB::table('queue_worker_attempt_metrics')->value('id');
        DB::table('queue_worker_attempt_metrics')->where('id', $metricId)->update([
            'created_at' => now()->subDays(31),
            'updated_at' => now()->subDays(31),
        ]);

        $this->assertSame(0, Artisan::call('queue-workers:prune', ['--limit' => 1]));
        $this->assertDatabaseMissing('queue_worker_attempt_metrics', ['id' => $metricId]);
        $this->assertDatabaseHas('queue_worker_heartbeats', ['worker_id' => $workerId]);
    }

    public function test_queue_worker_status_is_aggregate_and_pruning_respects_thirty_day_retention(): void
    {
        $telemetry = app(QueueWorkerTelemetry::class);
        $telemetry->onWorkerStarting(new WorkerStarting('database', 'mail', new WorkerOptions('default')));
        $activeId = DB::table('queue_worker_heartbeats')->value('worker_id');

        DB::table('queue_worker_heartbeats')->where('worker_id', $activeId)->update([
            'last_seen_at' => now()->subSeconds(181),
        ]);

        $expiredWorkerId = (string) Str::uuid();
        $expiredTimestamp = now()->subDays(31);
        DB::table('queue_worker_heartbeats')->insert([
            'worker_id' => $expiredWorkerId,
            'display_name' => 'default',
            'connection_name' => 'database',
            'queues' => json_encode(['mail'], JSON_THROW_ON_ERROR),
            'started_at' => $expiredTimestamp,
            'last_seen_at' => $expiredTimestamp,
            'stopped_at' => $expiredTimestamp,
            'exit_status' => 0,
            'stop_reason_code' => 'empty',
            'current_job_started_at' => null,
            'last_attempt_duration_ms' => null,
            'successful_attempts' => 2,
            'failed_attempts' => 1,
            'created_at' => $expiredTimestamp,
            'updated_at' => $expiredTimestamp,
        ]);

        $this->assertSame(0, Artisan::call('queue-workers:status', ['--json' => true]));
        $status = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(2, $status['worker_count']);
        $this->assertSame(1, $status['unclosed_instance_count']);
        $this->assertSame(1, $status['stale_unclosed_instance_count']);
        $this->assertSame(2, $status['successful_attempt_count']);
        $this->assertSame(1, $status['failed_attempt_count']);
        $this->assertArrayNotHasKey('worker_id', $status);
        $this->assertArrayNotHasKey('display_name', $status);

        $this->assertSame(0, Artisan::call('queue-workers:prune', ['--limit' => 1]));
        $this->assertDatabaseMissing('queue_worker_heartbeats', ['worker_id' => $expiredWorkerId]);
        $this->assertDatabaseHas('queue_worker_heartbeats', ['worker_id' => $activeId]);
    }

    public function test_database_worker_executes_a_synthetic_success_and_records_real_attempt_telemetry(): void
    {
        Queue::pushOn('synthetic-telemetry', new SyntheticTelemetryQueueJob);
        $this->assertDatabaseCount('jobs', 1);

        $this->assertSame(0, Artisan::call('queue:work', [
            'connection' => 'database',
            '--stop-when-empty' => true,
            '--queue' => 'synthetic-telemetry',
            '--sleep' => 0,
            '--tries' => 1,
            '--timeout' => 10,
            '--quiet' => true,
        ]));

        $this->assertDatabaseCount('jobs', 0);

        $worker = DB::table('queue_worker_heartbeats')->sole();
        $this->assertSame('database', $worker->connection_name);
        $this->assertSame(['synthetic-telemetry'], json_decode($worker->queues, true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame(1, (int) $worker->successful_attempts);
        $this->assertSame(0, (int) $worker->failed_attempts);
        $this->assertNull($worker->current_job_started_at);

        $metric = DB::table('queue_worker_attempt_metrics')->sole();
        $this->assertSame('synthetic-telemetry', $metric->queue_name);
        $this->assertSame(1, (int) $metric->attempt_number);
        $this->assertTrue((bool) $metric->first_attempt);
        $this->assertNotNull($metric->enqueue_to_attempt_age_ms);
        $this->assertGreaterThanOrEqual(0, (int) $metric->enqueue_to_attempt_age_ms);
        $this->assertNotNull($metric->duration_ms);
        $this->assertGreaterThanOrEqual(0, (int) $metric->duration_ms);
        $this->assertTrue((bool) $metric->successful);

        $this->assertSame(0, Artisan::call('queue-workers:status', ['--json' => true]));
        $output = Artisan::output();
        $status = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $summary = $status['attempt_metrics_by_queue']['synthetic-telemetry'];
        $this->assertSame(1, $summary['attempt_count']);
        $this->assertSame(1, $summary['successful_attempt_count']);
        $this->assertSame(0, $summary['failed_attempt_count']);
        $this->assertSame(1, $summary['first_attempt_count']);
        $this->assertSame((int) $metric->enqueue_to_attempt_age_ms, $summary['first_attempt_enqueue_age_p50_ms']);
        $this->assertSame((int) $metric->enqueue_to_attempt_age_ms, $summary['first_attempt_enqueue_age_p99_ms']);
        $this->assertSame((int) $metric->duration_ms, $summary['execution_duration_p99_ms']);
        $this->assertStringNotContainsString(SyntheticTelemetryQueueJob::class, $output);
        $this->assertStringNotContainsString('job_id', $output);
        $this->assertStringNotContainsString('user_id', $output);
        $this->assertStringNotContainsString('payload', $output);
    }

    public function test_database_worker_records_unrelated_terminal_queue_failures_in_failed_jobs(): void
    {
        Queue::pushOn('mail', new FailingQueueJob);
        $this->assertDatabaseCount('jobs', 1);

        try {
            Artisan::call('queue:work', [
                'connection' => 'database',
                '--stop-when-empty' => true,
                '--queue' => 'mail',
                '--sleep' => 0,
                '--tries' => 1,
                '--timeout' => 10,
                '--quiet' => true,
            ]);
        } catch (Throwable) {
            // The worker may rethrow the synthetic job exception after recording it.
        }

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 1);
        $failedJob = DB::table('failed_jobs')->first();
        $this->assertStringContainsString('synthetic queue worker failure', $failedJob->exception);
        $payload = json_decode($failedJob->payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(FailingQueueJob::class, $payload['data']['commandName']);

        $worker = DB::table('queue_worker_heartbeats')->sole();
        $this->assertSame(0, (int) $worker->successful_attempts);
        $this->assertSame(1, (int) $worker->failed_attempts);

        $metric = DB::table('queue_worker_attempt_metrics')->sole();
        $this->assertSame('mail', $metric->queue_name);
        $this->assertSame(1, (int) $metric->attempt_number);
        $this->assertTrue((bool) $metric->first_attempt);
        $this->assertFalse((bool) $metric->successful);

        $this->assertSame(0, Artisan::call('queue-workers:status', ['--json' => true]));
        $status = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $status['attempt_metrics_by_queue']['mail']['attempt_count']);
        $this->assertSame(1, $status['attempt_metrics_by_queue']['mail']['failed_attempt_count']);
        $this->assertSame(1, $status['failed_attempt_count']);
    }
}
