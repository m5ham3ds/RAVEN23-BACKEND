<?php

namespace Tests\Feature;

use App\Jobs\DeliverNotificationOutboxJob;
use App\Models\User;
use App\Models\UserPushSubscription;
use App\Services\Admin\AdminPushCampaignService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AdminPushNotificationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'cache.default' => 'array',
            'queue.default' => 'database',
            'services.raven23_push.enabled' => true,
            'services.raven23_push.provider' => 'fcm',
            'services.raven23_push.dispatch_driver' => 'database',
            'services.raven23_push.fcm_service_account_json' => json_encode([
                'type' => 'service_account',
                'project_id' => 'raven23-test-project',
                'client_email' => 'firebase-admin@example.test',
                'private_key' => 'test-private-key',
            ], JSON_THROW_ON_ERROR),
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
    }

    private function user(string $email): User
    {
        return User::query()->forceCreate([
            'name' => 'Push Test User',
            'email' => $email,
            'username' => 'push_'.Str::lower(Str::random(10)),
            'password' => Hash::make('Strong-test-password-123!'),
            'provider' => 'email',
            'email_verified_at' => now(),
            'is_verified' => true,
            'is_account_verified' => true,
            'is_guest' => false,
            'profile_id' => 0,
        ]);
    }

    private function tokenFor(array $permissions): string
    {
        $user = $this->user('admin-'.Str::lower(Str::random(10)).'@example.test');
        $membershipId = DB::table('admin_memberships')->insertGetId([
            'user_id' => $user->id,
            'role' => 'administrator',
            'permissions' => json_encode($permissions, JSON_THROW_ON_ERROR),
            'status' => 'active',
            'mfa_enabled' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $token = bin2hex(random_bytes(32));
        DB::table('admin_sessions')->insert([
            'id' => (string) Str::uuid(),
            'membership_id' => $membershipId,
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addHour(),
            'last_used_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $token;
    }

    private function subscribe(User $user, string $token): UserPushSubscription
    {
        return UserPushSubscription::query()->create([
            'user_id' => $user->id,
            'provider' => 'fcm',
            'token_hash' => hash_hmac('sha256', 'fcm:'.$token, (string) config('app.key')),
            'token' => $token,
            'platform' => 'android',
            'app_version' => '4.4.0',
            'last_seen_at' => now(),
        ]);
    }

    public function test_push_campaign_requires_the_dedicated_push_permission(): void
    {
        $token = $this->tokenFor(['notifications.publish']);

        $this->withToken($token)
            ->postJson('/api/v1/admin/notifications/push', [
                'title' => 'Service notice',
                'body' => 'A new release is ready.',
                'audience' => 'all',
            ])
            ->assertForbidden();
    }

    public function test_admin_can_queue_a_broadcast_push_without_exposing_device_tokens(): void
    {
        Queue::fake();
        $token = $this->tokenFor(['notifications.read', 'notifications.push']);
        $first = $this->user('first-push@example.test');
        $second = $this->user('second-push@example.test');
        $this->subscribe($first, 'fcm-device-token-first-private');
        $this->subscribe($second, 'fcm-device-token-second-private');

        $response = $this->withToken($token)
            ->postJson('/api/v1/admin/notifications/push', [
                'title' => 'Service notice',
                'body' => 'A new release is ready.',
                'audience' => 'all',
            ])
            ->assertAccepted()
            ->assertJsonPath('data.status', 'queued')
            ->assertJsonPath('data.queued_accounts', 2)
            ->assertJsonPath('data.queued_devices', 2);

        $this->assertStringNotContainsString('fcm-device-token', $response->getContent());
        $this->assertDatabaseCount('notification_outbox', 2);
        Queue::assertPushedOn('push', DeliverNotificationOutboxJob::class);
    }

    public function test_admin_can_target_one_verified_raven23_account_by_email(): void
    {
        Queue::fake();
        $token = $this->tokenFor(['notifications.push']);
        $target = $this->user('target-push@example.test');
        $other = $this->user('other-push@example.test');
        $this->subscribe($target, 'fcm-target-private-device-token');
        $this->subscribe($other, 'fcm-other-private-device-token');

        $this->withToken($token)
            ->postJson('/api/v1/admin/notifications/push', [
                'title' => 'Account notice',
                'body' => 'Please review your account.',
                'audience' => 'user',
                'target_email' => 'target-push@example.test',
            ])
            ->assertAccepted()
            ->assertJsonPath('data.queued_accounts', 1)
            ->assertJsonPath('data.queued_devices', 1);

        $this->assertDatabaseCount('notification_outbox', 1);
        $this->assertDatabaseHas('notification_outbox', ['user_id' => $target->id, 'notification_type' => 'push_delivery']);
        $this->assertDatabaseMissing('notification_outbox', ['user_id' => $other->id]);
    }

    public function test_app_config_refresh_campaign_includes_the_client_refresh_hint(): void
    {
        Queue::fake();
        $user = $this->user('config-refresh@example.test');
        $this->subscribe($user, 'fcm-config-refresh-private-device-token');

        $result = app(AdminPushCampaignService::class)->queueAppConfigRefresh(73);

        $this->assertSame(1, $result['queued_accounts']);
        $this->assertSame(1, $result['queued_devices']);
        $record = DB::table('notification_outbox')
            ->where('user_id', $user->id)
            ->where('notification_type', 'push_delivery')
            ->first();
        $this->assertNotNull($record);
        $payload = json_decode(
            Crypt::decryptString((string) $record->encrypted_payload),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $this->assertSame('config_refresh', $payload['message']['data']['type']);
        $this->assertTrue($payload['message']['data']['refresh_config']);
    }

    public function test_push_readiness_report_lists_missing_configuration_without_exposing_secrets(): void
    {
        $token = $this->tokenFor(['notifications.read']);
        config([
            'services.raven23_push.enabled' => false,
            'services.raven23_push.provider' => 'none',
            'services.raven23_push.fcm_service_account_json' => '',
        ]);

        $response = $this->withToken($token)
            ->getJson('/api/v1/admin/notifications')
            ->assertOk();

        $readiness = $response->json('data.push_readiness');
        $this->assertFalse($readiness['ready']);
        $this->assertContains('push_enabled', $readiness['missing']);
        $this->assertContains('provider_fcm', $readiness['missing']);
        $this->assertContains('service_account_json_present', $readiness['missing']);
        $this->assertStringNotContainsString('private_key', $response->getContent());
        $this->assertStringNotContainsString('firebase-admin@example.test', $response->getContent());
    }

    public function test_production_push_requires_cloudflare_queue_dispatch(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');

        config(['services.raven23_push.dispatch_driver' => 'database']);

        $readiness = app(AdminPushCampaignService::class)->readinessStatus();

        $this->assertFalse($readiness['ready']);
        $this->assertContains('dispatch_driver_supported', $readiness['missing']);
    }

    public function test_push_endpoint_rejects_requests_until_fcm_credentials_are_configured(): void
    {
        $token = $this->tokenFor(['notifications.push']);
        config(['services.raven23_push.fcm_service_account_json' => '']);

        $this->withToken($token)
            ->postJson('/api/v1/admin/notifications/push', [
                'title' => 'Service notice',
                'body' => 'A new release is ready.',
                'audience' => 'all',
            ])
            ->assertStatus(503);

        $this->assertDatabaseCount('notification_outbox', 0);
        $this->assertDatabaseHas('admin_audit_logs', [
            'event' => 'admin.push_campaign.rejected',
        ]);
    }
}
