<?php

namespace Tests\Feature;

use App\Contracts\Notifications\NotificationOutboxTransport;
use App\Models\User;
use App\Models\UserPushSubscription;
use App\Services\Notifications\CloudflareNotificationOutboxDeliveryService;
use App\Services\Notifications\CloudflareQueuePublisher;
use App\Services\Notifications\NotificationOutboxService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Fixtures\IdempotentNotificationOutboxTransportFake;
use Tests\Fixtures\TransientFailingNotificationOutboxTransportFake;
use Tests\TestCase;

class CloudflareNotificationQueueTest extends TestCase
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
            'services.raven23_push.enabled' => true,
            'services.raven23_push.provider' => 'fcm',
            'services.raven23_push.dispatch_driver' => 'database',
            'services.raven23_push.cloudflare_queue' => [
                'account_id' => '0123456789abcdef0123456789abcdef',
                'queue_id' => 'abcdef0123456789abcdef0123456789',
                'api_token' => 'synthetic-cloudflare-queues-edit-token',
                'delivery_secret' => $this->deliverySecret(),
            ],
        ]);

        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        $this->artisan('migrate:fresh', ['--force' => true]);
    }

    private function deliverySecret(): string
    {
        return 'raven23-cloudflare-delivery-secret-at-least-32-chars';
    }

    private function createUser(): User
    {
        $suffix = bin2hex(random_bytes(5));

        return User::query()->create([
            'name' => 'RAVEN23 Cloudflare Queue Test',
            'email' => 'cloudflare-'.$suffix.'@example.test',
            'username' => 'cf_'.$suffix,
            'password' => 'Cloudflare-Test-Password-42!',
        ]);
    }

    private function insertPushOutbox(User $user): string
    {
        $id = (string) Str::uuid();
        $now = now();
        $subscription = UserPushSubscription::query()->create([
            'user_id' => $user->getKey(),
            'provider' => 'fcm',
            'token_hash' => hash('sha256', 'synthetic-'.$id),
            'token' => 'synthetic-fcm-token-'.$id,
            'platform' => 'android',
            'last_seen_at' => $now,
        ]);
        $payload = [
            'subscription_id' => (int) $subscription->getKey(),
            'provider' => 'fcm',
            'message' => [
                'title' => 'RAVEN23 test',
                'body' => 'Synthetic queue message',
                'data' => ['type' => 'admin_push', 'event_id' => 'synthetic-event'],
            ],
        ];

        DB::table('notification_outbox')->insert([
            'id' => $id,
            'user_id' => $user->getKey(),
            'idempotency_key' => hash('sha256', 'cloudflare-test-'.$id),
            'notification_type' => 'push_delivery',
            'encrypted_payload' => Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR)),
            'status' => 'pending',
            'attempts' => 0,
            'available_at' => $now,
            'last_dispatched_at' => null,
            'claimed_at' => null,
            'sent_at' => null,
            'last_error_type' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $id;
    }

    public function test_cloudflare_publisher_sends_only_the_outbox_id_to_the_queue_http_api(): void
    {
        Http::fake(['https://api.cloudflare.com/*' => Http::response(['success' => true], 200)]);
        $id = (string) Str::uuid();

        app(CloudflareQueuePublisher::class)->publish($id);

        Http::assertSent(function ($request) use ($id): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://api.cloudflare.com/client/v4/accounts/0123456789abcdef0123456789abcdef/queues/abcdef0123456789abcdef0123456789/messages'
                && $request->hasHeader('Authorization', 'Bearer synthetic-cloudflare-queues-edit-token')
                && $request['body'] === ['outbox_id' => $id]
                && ! str_contains($request->body(), $this->deliverySecret());
        });
    }

    public function test_cloudflare_publisher_fails_closed_when_required_secrets_are_missing(): void
    {
        config(['services.raven23_push.cloudflare_queue.api_token' => '']);
        $publisher = app(CloudflareQueuePublisher::class);

        $this->assertFalse($publisher->isConfigured());
        $this->expectException(RuntimeException::class);
        $publisher->publish((string) Str::uuid());
    }

    public function test_push_outbox_uses_cloudflare_and_never_sends_device_tokens_to_the_queue(): void
    {
        Queue::fake();
        Http::fake(['https://api.cloudflare.com/*' => Http::response(['success' => true], 200)]);
        config(['services.raven23_push.dispatch_driver' => 'cloudflare']);

        $user = $this->createUser();
        UserPushSubscription::query()->create([
            'user_id' => $user->getKey(),
            'provider' => 'fcm',
            'token_hash' => hash('sha256', 'registered-device-token'),
            'token' => 'registered-device-token-never-send-to-cloudflare',
            'platform' => 'android',
            'last_seen_at' => now(),
        ]);

        $ids = app(NotificationOutboxService::class)->queuePush(
            $user,
            'cloudflare-queue-test-event',
            'RAVEN23 test',
            'Synthetic notification',
        );

        $this->assertCount(1, $ids);
        Queue::assertNothingPushed();
        Http::assertSent(fn ($request): bool => $request['body'] === ['outbox_id' => $ids[0]]
            && ! str_contains($request->body(), 'registered-device-token'));
        $record = DB::table('notification_outbox')->where('id', $ids[0])->first();
        $this->assertSame('pending', $record->status);
        $this->assertNotNull($record->last_dispatched_at);
        $this->assertStringNotContainsString('registered-device-token-never-send-to-cloudflare', $record->encrypted_payload);
    }

    public function test_delivery_claims_and_marks_the_push_outbox_as_sent(): void
    {
        $transport = new IdempotentNotificationOutboxTransportFake;
        $this->app->instance(NotificationOutboxTransport::class, $transport);
        $id = $this->insertPushOutbox($this->createUser());

        $result = app(CloudflareNotificationOutboxDeliveryService::class)->deliver($id);

        $this->assertSame(['status' => 'delivered'], $result);
        $this->assertCount(1, $transport->calls);
        $this->assertDatabaseHas('notification_outbox', ['id' => $id, 'status' => 'sent', 'attempts' => 1]);
    }

    public function test_delivery_is_idempotent_for_already_sent_outbox_rows(): void
    {
        $transport = new IdempotentNotificationOutboxTransportFake;
        $this->app->instance(NotificationOutboxTransport::class, $transport);
        $id = $this->insertPushOutbox($this->createUser());
        DB::table('notification_outbox')->where('id', $id)->update(['status' => 'sent']);

        $this->assertSame(
            ['status' => 'duplicate'],
            app(CloudflareNotificationOutboxDeliveryService::class)->deliver($id),
        );
        $this->assertCount(0, $transport->calls);
    }

    public function test_transient_delivery_failures_retry_and_eventually_become_terminal(): void
    {
        $transport = new TransientFailingNotificationOutboxTransportFake;
        $this->app->instance(NotificationOutboxTransport::class, $transport);
        $id = $this->insertPushOutbox($this->createUser());
        $delivery = app(CloudflareNotificationOutboxDeliveryService::class);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            DB::table('notification_outbox')->where('id', $id)->update(['available_at' => now()]);
            $result = $delivery->deliver($id);
            $this->assertSame($attempt === 5 ? 'failed' : 'retry', $result['status']);
        }

        $this->assertCount(5, $transport->calls);
        $this->assertDatabaseHas('notification_outbox', ['id' => $id, 'status' => 'failed', 'attempts' => 5]);
    }

    public function test_delivery_failure_logs_a_bounded_reason_for_diagnostics(): void
    {
        $transport = new TransientFailingNotificationOutboxTransportFake;
        $this->app->instance(NotificationOutboxTransport::class, $transport);
        $id = $this->insertPushOutbox($this->createUser());

        Log::shouldReceive('warning')
            ->once()
            ->with('RAVEN23 Cloudflare notification delivery attempt failed', \Mockery::on(
                static fn (array $context): bool => ($context['exception_type'] ?? null) === RuntimeException::class
                    && ($context['exception_message'] ?? null) === 'synthetic notification transport unavailable'
                    && ($context['root_cause_type'] ?? null) === null
            ));

        $result = app(CloudflareNotificationOutboxDeliveryService::class)->deliver($id);

        $this->assertSame('retry', $result['status']);
    }

    public function test_failed_push_replay_resets_attempts_and_uses_cloudflare_queue_in_production(): void
    {
        Http::fake(['https://api.cloudflare.com/*' => Http::response(['success' => true], 200)]);
        Queue::fake();
        config(['services.raven23_push.dispatch_driver' => 'cloudflare']);

        $id = $this->insertPushOutbox($this->createUser());
        DB::table('notification_outbox')->where('id', $id)->update([
            'status' => 'failed',
            'attempts' => 5,
            'updated_at' => now(),
        ]);

        $exitCode = Artisan::call('notifications:outbox-replay', ['id' => $id]);

        $this->assertSame(0, $exitCode);
        $record = DB::table('notification_outbox')->where('id', $id)->first();
        $this->assertSame('pending', $record->status);
        $this->assertSame(0, (int) $record->attempts);
        $this->assertNotNull($record->last_dispatched_at);
        Queue::assertNothingPushed();
        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_starts_with($request->url(), 'https://api.cloudflare.com/client/v4/accounts/')
            && $request['body'] === ['outbox_id' => $id]);
    }

    public function test_internal_delivery_endpoint_rejects_invalid_and_stale_signatures(): void
    {
        $body = json_encode(['outbox_id' => (string) Str::uuid()], JSON_THROW_ON_ERROR);
        $timestamp = (string) now()->timestamp;
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, $this->deliverySecret());

        $this->call('POST', '/api/v1/internal/notifications/outbox/deliver', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAVEN23_TIMESTAMP' => $timestamp,
            'HTTP_X_RAVEN23_SIGNATURE' => str_repeat('0', 64),
        ], $body)->assertUnauthorized();

        $this->call('POST', '/api/v1/internal/notifications/outbox/deliver', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAVEN23_TIMESTAMP' => (string) now()->subMinutes(10)->timestamp,
            'HTTP_X_RAVEN23_SIGNATURE' => $signature,
        ], $body)->assertUnauthorized();
    }

    public function test_signed_internal_endpoint_delivers_only_the_outbox_record(): void
    {
        $transport = new IdempotentNotificationOutboxTransportFake;
        $this->app->instance(NotificationOutboxTransport::class, $transport);
        $id = $this->insertPushOutbox($this->createUser());
        $body = json_encode(['outbox_id' => $id], JSON_THROW_ON_ERROR);
        $timestamp = (string) now()->timestamp;
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, $this->deliverySecret());

        $this->call('POST', '/api/v1/internal/notifications/outbox/deliver', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAVEN23_TIMESTAMP' => $timestamp,
            'HTTP_X_RAVEN23_SIGNATURE' => $signature,
        ], $body)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'delivered');

        $this->assertCount(1, $transport->calls);
        $this->assertDatabaseHas('notification_outbox', ['id' => $id, 'status' => 'sent']);
    }

    public function test_signed_internal_scheduler_endpoint_runs_laravel_schedule_once(): void
    {
        Artisan::shouldReceive('call')
            ->once()
            ->with('schedule:run', ['--no-interaction' => true])
            ->andReturn(0);

        $body = '{}';
        $timestamp = (string) now()->timestamp;
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, $this->deliverySecret());

        $this->call('POST', '/api/v1/internal/scheduler/run', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAVEN23_TIMESTAMP' => $timestamp,
            'HTTP_X_RAVEN23_SIGNATURE' => $signature,
        ], $body)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'completed');
    }

    public function test_internal_scheduler_endpoint_rejects_invalid_signatures(): void
    {
        $body = '{}';
        $timestamp = (string) now()->timestamp;

        $this->call('POST', '/api/v1/internal/scheduler/run', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAVEN23_TIMESTAMP' => $timestamp,
            'HTTP_X_RAVEN23_SIGNATURE' => str_repeat('0', 64),
        ], $body)->assertUnauthorized();
    }

    public function test_internal_scheduler_endpoint_does_not_overlap_an_active_run(): void
    {
        $lock = Cache::lock('raven23-internal-scheduler-run', 840);
        $this->assertTrue($lock->get());

        try {
            Artisan::shouldReceive('call')->never();

            $body = '{}';
            $timestamp = (string) now()->timestamp;
            $signature = hash_hmac('sha256', $timestamp.'.'.$body, $this->deliverySecret());

            $this->call('POST', '/api/v1/internal/scheduler/run', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_RAVEN23_TIMESTAMP' => $timestamp,
                'HTTP_X_RAVEN23_SIGNATURE' => $signature,
            ], $body)
                ->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('status', 'already_running');
        } finally {
            $lock->release();
        }
    }
}
