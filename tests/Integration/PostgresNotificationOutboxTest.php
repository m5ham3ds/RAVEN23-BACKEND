<?php

namespace Tests\Integration;

use App\Jobs\DeliverNotificationOutboxJob;
use App\Models\User;
use App\Models\UserPushSubscription;
use App\Services\Notifications\NotificationOutboxService;
use App\Services\QueueWorkerTelemetry;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Queue\WorkerStopReason;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class PostgresNotificationOutboxTest extends TestCase
{
    private array $createdUsers = [];

    protected function setUp(): void
    {
        parent::setUp();

        $databaseUrl = trim((string) (getenv('NEON_DB_URL') ?: getenv('DB_URL')));
        if ($databaseUrl === '') {
            $this->markTestSkipped('DB_URL is not configured for PostgreSQL integration tests.');
        }

        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql.driver' => 'pgsql',
            'database.connections.pgsql.url' => $databaseUrl,
            'database.connections.pgsql.host' => null,
            'database.connections.pgsql.port' => null,
            'database.connections.pgsql.database' => null,
            'database.connections.pgsql.username' => null,
            'database.connections.pgsql.password' => null,
            'database.connections.pgsql.sslmode' => 'disable',
            'cache.default' => 'array',
        ]);
        DB::purge('pgsql');
        Queue::fake();

        $this->assertSame('pgsql', DB::connection()->getDriverName());
        DB::connection()->selectOne('select 1');
    }

    private function createAccount(string $label): User
    {
        $suffix = Str::lower(Str::random(12));
        $user = User::query()->create([
            'name' => 'RAVEN23 Outbox '.$label,
            'email' => 'outbox-'.$suffix.'@example.test',
            'username' => 'outbox_'.$suffix,
            'password' => 'Raven-Outbox-Postgres-42!',
        ]);

        $this->createdUsers[] = (int) $user->getKey();

        return $user;
    }

    public function test_postgresql_outbox_uses_unique_encrypted_idempotent_events(): void
    {
        $user = $this->createAccount('dedupe');
        $token = 'postgres-outbox-never-store-token';
        $service = app(NotificationOutboxService::class);

        $firstId = $service->queuePasswordReset($user, $token);
        $secondId = $service->queuePasswordReset($user, $token);

        $this->assertSame($firstId, $secondId);
        $this->assertSame(1, DB::table('notification_outbox')->where('user_id', $user->getKey())->count());
        $record = DB::table('notification_outbox')->where('id', $firstId)->first();

        $this->assertSame('pending', $record->status);
        $this->assertSame(64, strlen($record->idempotency_key));
        $this->assertStringNotContainsString($token, $record->encrypted_payload);
        Queue::assertPushedOn('mail', DeliverNotificationOutboxJob::class);
        $this->assertCount(1, Queue::pushed(DeliverNotificationOutboxJob::class));
    }

    public function test_postgresql_outbox_dispatch_is_deferred_until_the_outer_transaction_commits(): void
    {
        $user = $this->createAccount('rollback');
        $token = 'postgres-outbox-rollback-token';

        DB::beginTransaction();
        try {
            $outboxId = app(NotificationOutboxService::class)->queuePasswordReset($user, $token);
            $this->assertDatabaseHas('notification_outbox', ['id' => $outboxId]);
            DB::rollBack();
        } catch (\Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }

        Queue::assertNothingPushed();
        $this->assertDatabaseMissing('notification_outbox', [
            'user_id' => $user->getKey(),
            'notification_type' => 'password_reset',
        ]);
    }

    public function test_postgresql_outbox_relay_recovers_expired_worker_claims_but_preserves_active_claims(): void
    {
        $expiredUser = $this->createAccount('expired-claim');
        $activeUser = $this->createAccount('active-claim');

        $service = app(NotificationOutboxService::class);
        $expiredId = $service->queuePasswordReset($expiredUser, 'postgres-expired-claim-token');
        $activeId = $service->queuePasswordReset($activeUser, 'postgres-active-claim-token');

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

    public function test_postgresql_push_outbox_is_encrypted_idempotent_and_queued_after_commit(): void
    {
        config([
            'services.raven23_push.enabled' => true,
            'services.raven23_push.provider' => 'fcm',
        ]);
        $user = $this->createAccount('push-outbox');
        $token = 'postgres-fcm-synthetic-token-0123456789abcdef';
        UserPushSubscription::query()->create([
            'user_id' => $user->getKey(),
            'provider' => 'fcm',
            'token_hash' => hash_hmac('sha256', 'fcm:'.$token, (string) config('app.key')),
            'token' => $token,
            'platform' => 'android',
            'last_seen_at' => now(),
        ]);

        DB::beginTransaction();
        try {
            $ids = app(NotificationOutboxService::class)->queuePush($user, 'postgres-media-ready:'.$user->getKey(), 'Media ready', 'Your media is available.');
            $this->assertCount(1, $ids);
            $this->assertDatabaseHas('notification_outbox', ['id' => $ids[0], 'notification_type' => 'push_delivery']);
            DB::rollBack();
        } catch (\Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }

        Queue::assertNothingPushed();
        $ids = app(NotificationOutboxService::class)->queuePush($user, 'postgres-media-ready:'.$user->getKey(), 'Media ready', 'Your media is available.');

        $this->assertCount(1, $ids);
        $record = DB::table('notification_outbox')->where('id', $ids[0])->first();
        $this->assertSame('push_delivery', $record->notification_type);
        $this->assertSame('pending', $record->status);
        $this->assertStringNotContainsString('Media ready', $record->encrypted_payload);
        $this->assertStringNotContainsString($token, $record->encrypted_payload);
        $this->assertDatabaseCount('notification_outbox', 1);
        Queue::assertPushedOn('push', DeliverNotificationOutboxJob::class);
    }

    public function test_postgresql_outbox_retention_redacts_expired_terminal_payloads_and_preserves_pending_rows(): void
    {
        $user = $this->createAccount('retention');
        $service = app(NotificationOutboxService::class);
        $sentId = $service->queuePasswordReset($user, 'pg-sent-retention-token');
        $failedId = $service->queuePasswordReset($user, 'pg-failed-retention-token');
        $pendingId = $service->queuePasswordReset($user, 'pg-pending-retention-token');
        $processingId = $service->queuePasswordReset($user, 'pg-processing-retention-token');

        $now = now();
        DB::table('notification_outbox')->where('id', $sentId)->update([
            'status' => 'sent',
            'sent_at' => $now->copy()->subDays(8),
        ]);
        DB::table('notification_outbox')->where('id', $failedId)->update([
            'status' => 'failed',
            'updated_at' => $now->copy()->subDays(31),
        ]);
        DB::table('notification_outbox')->where('id', $pendingId)->update([
            'created_at' => $now->copy()->subDays(100),
            'updated_at' => $now->copy()->subDays(100),
            'available_at' => $now->copy()->subDays(99),
        ]);
        DB::table('notification_outbox')->where('id', $processingId)->update([
            'status' => 'processing',
            'claimed_at' => $now->copy()->subDays(50),
            'updated_at' => $now->copy()->subDays(50),
        ]);

        $originalKey = DB::table('notification_outbox')->where('id', $sentId)->value('idempotency_key');
        $this->assertSame(0, Artisan::call('notifications:outbox-prune'));

        $sent = DB::table('notification_outbox')->where('id', $sentId)->first();
        $failed = DB::table('notification_outbox')->where('id', $failedId)->first();
        $this->assertSame('sent', $sent->status);
        $this->assertSame('failed', $failed->status);
        $this->assertSame([], json_decode(Crypt::decryptString($sent->encrypted_payload), true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame([], json_decode(Crypt::decryptString($failed->encrypted_payload), true, 512, JSON_THROW_ON_ERROR));
        $this->assertNotNull($sent->payload_redacted_at);
        $this->assertNotNull($failed->payload_redacted_at);
        $this->assertSame($originalKey, $sent->idempotency_key);
        $this->assertNull(DB::table('notification_outbox')->where('id', $pendingId)->value('payload_redacted_at'));
        $this->assertNull(DB::table('notification_outbox')->where('id', $processingId)->value('payload_redacted_at'));
    }

    public function test_postgresql_worker_heartbeat_persists_unique_process_identity_and_graceful_stop(): void
    {
        $displayName = 'pg-worker-test-'.Str::lower(Str::random(10));
        $telemetry = app(QueueWorkerTelemetry::class);

        try {
            $telemetry->onWorkerStarting(new WorkerStarting(
                'database',
                'mail,push',
                new WorkerOptions($displayName),
            ));

            $worker = DB::table('queue_worker_heartbeats')
                ->where('display_name', $displayName)
                ->sole();

            $this->assertNotEmpty($worker->worker_id);
            $this->assertSame(['mail', 'push'], json_decode($worker->queues, true, 512, JSON_THROW_ON_ERROR));
            $this->assertNull($worker->stopped_at);

            $telemetry->onWorkerStopping(new WorkerStopping(
                0,
                new WorkerOptions($displayName),
                WorkerStopReason::QueueEmpty,
            ));

            $stopped = DB::table('queue_worker_heartbeats')
                ->where('worker_id', $worker->worker_id)
                ->sole();
            $this->assertNotNull($stopped->stopped_at);
            $this->assertSame('empty', $stopped->stop_reason_code);
        } finally {
            DB::table('queue_worker_heartbeats')->where('display_name', $displayName)->delete();
        }
    }

    public function test_postgresql_worker_attempt_metrics_store_safe_first_attempt_age_and_duration(): void
    {
        $displayName = 'pg-worker-metrics-'.Str::lower(Str::random(10));
        $telemetry = app(QueueWorkerTelemetry::class);

        try {
            $telemetry->onWorkerStarting(new WorkerStarting(
                'database',
                'mail',
                new WorkerOptions($displayName),
            ));
            $worker = DB::table('queue_worker_heartbeats')
                ->where('display_name', $displayName)
                ->sole();

            $job = Mockery::mock(Job::class);
            $job->shouldReceive('getQueue')->andReturn('mail');
            $job->shouldReceive('attempts')->andReturn(1);
            $job->shouldReceive('payload')->andReturn([
                'createdAt' => now()->subSeconds(12)->timestamp,
                'commandName' => 'SyntheticPrivatePostgresJob',
            ]);
            $job->shouldReceive('hasFailed')->andReturn(false);

            $telemetry->onJobProcessing(new JobProcessing('database', $job));
            $telemetry->onJobAttempted(new JobAttempted('database', $job, null, 185.0, 22.0));

            $metric = DB::table('queue_worker_attempt_metrics')
                ->where('worker_id', $worker->worker_id)
                ->sole();

            $this->assertSame('mail', $metric->queue_name);
            $this->assertSame('database', $metric->connection_name);
            $this->assertSame(1, (int) $metric->attempt_number);
            $this->assertTrue(filter_var($metric->first_attempt, FILTER_VALIDATE_BOOLEAN));
            $this->assertGreaterThanOrEqual(12000, (int) $metric->enqueue_to_attempt_age_ms);
            $this->assertSame(185, (int) $metric->duration_ms);
            $this->assertTrue(filter_var($metric->successful, FILTER_VALIDATE_BOOLEAN));
            $this->assertArrayNotHasKey('job_id', (array) $metric);
            $this->assertArrayNotHasKey('payload', (array) $metric);
        } finally {
            DB::table('queue_worker_heartbeats')->where('display_name', $displayName)->delete();
        }
    }

    public function test_postgresql_outbox_status_reports_only_aggregate_counts(): void
    {
        $before = Artisan::call('notifications:outbox-status', ['--json' => true]);
        $this->assertSame(0, $before);
        $beforeSummary = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $user = $this->createAccount('status-summary');
        $token = 'postgres-status-secret-token';
        app(NotificationOutboxService::class)->queuePasswordReset($user, $token);

        $this->assertSame(0, Artisan::call('notifications:outbox-status', ['--json' => true]));
        $output = Artisan::output();
        $summary = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(
            $beforeSummary['pending_due_count'] + 1,
            $summary['pending_due_count'],
        );
        $this->assertStringNotContainsString($user->email, $output);
        $this->assertStringNotContainsString($token, $output);
        $this->assertStringNotContainsString('user_id', $output);
        $this->assertStringNotContainsString('encrypted_payload', $output);
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->createdUsers) as $userId) {
            try {
                DB::table('users')->where('id', $userId)->delete();
            } catch (\Throwable) {
                // Preserve the original test failure; user deletion cascades outbox records.
            }
        }

        parent::tearDown();
    }
}
