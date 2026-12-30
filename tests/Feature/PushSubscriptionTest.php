<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserPushSubscription;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PushSubscriptionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'cache.default' => 'array',
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        $this->artisan('migrate:fresh', ['--force' => true]);
    }

    private function account(string $label): array
    {
        $suffix = bin2hex(random_bytes(5));
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'RAVEN23 Push '.$label,
            'email' => 'push-'.$suffix.'@example.test',
            'username' => 'push_'.$suffix,
            'password' => 'Raven-Push-Test-Password-42!',
        ])->assertCreated();

        return [
            'id' => (int) $response->json('user.id'),
            'token' => (string) $response->json('token'),
        ];
    }

    public function test_fcm_registration_is_authenticated_encrypted_and_idempotent(): void
    {
        $owner = $this->account('FCM');
        $fcmToken = 'synthetic-fcm-token-0123456789abcdef';

        $this->withToken($owner['token'])
            ->postJson('/api/v1/devices/register', [
                'fcm_token' => $fcmToken,
                'platform' => 'android',
                'app_version' => '4.4.0+12',
                'device_id' => '11111111-2222-4333-8444-555555555555',
                'device_fingerprint' => str_repeat('a', 64),
                'device_name' => 'Honor Android',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $stored = UserPushSubscription::query()->sole();
        $this->assertSame($owner['id'], (int) $stored->user_id);
        $this->assertSame('fcm', $stored->provider);
        $this->assertSame($fcmToken, $stored->token);
        $this->assertSame('android', $stored->platform);
        $this->assertSame('11111111-2222-4333-8444-555555555555', $stored->device_id);
        $this->assertSame(str_repeat('a', 64), $stored->device_fingerprint);
        $this->assertSame('Honor Android', $stored->device_name);
        $this->assertDatabaseHas('user_devices', [
            'user_id' => $owner['id'],
            'device_id' => '11111111-2222-4333-8444-555555555555',
            'device_fingerprint' => str_repeat('a', 64),
        ]);
        $this->assertDatabaseHas('personal_access_tokens', [
            'tokenable_id' => $owner['id'],
            'device_id' => '11111111-2222-4333-8444-555555555555',
            'device_fingerprint' => str_repeat('a', 64),
        ]);
        $this->assertNotSame($fcmToken, DB::table('user_push_subscriptions')->value('token'));
        $this->assertSame(
            hash_hmac('sha256', 'fcm:'.$fcmToken, (string) config('app.key')),
            $stored->token_hash
        );

        Auth::forgetGuards();
        $this->withToken($owner['token'])
            ->postJson('/api/v1/devices/register', [
                'fcm_token' => $fcmToken,
                'platform' => 'android',
                'app_version' => '4.4.1',
                'device_id' => '11111111-2222-4333-8444-555555555555',
                'device_fingerprint' => str_repeat('a', 64),
                'device_name' => 'Honor Android',
            ])
            ->assertOk();

        $this->assertDatabaseCount('user_push_subscriptions', 1);
        $this->assertSame('4.4.1', UserPushSubscription::query()->sole()->app_version);
    }

    public function test_fcm_registration_enriches_an_existing_installation_and_current_session_identity(): void
    {
        $owner = $this->account('identity refresh');
        $deviceId = '33333333-4444-4555-8666-777777777777';
        $fingerprint = hash('sha256', 'refreshed-device-identity');

        $this->withToken($owner['token'])
            ->postJson('/api/v1/devices/register', [
                'fcm_token' => 'synthetic-fcm-registration-identity-0123456789',
                'platform' => 'android',
                'app_version' => '5.0.0',
                'device_id' => $deviceId,
                'device_fingerprint' => $fingerprint,
                'device_name' => 'Honor Android',
            ])
            ->assertOk();

        $this->assertDatabaseHas('user_devices', [
            'user_id' => $owner['id'],
            'device_id' => $deviceId,
            'device_fingerprint' => $fingerprint,
            'device_name' => 'Honor Android',
        ]);
        $this->assertDatabaseHas('personal_access_tokens', [
            'tokenable_id' => $owner['id'],
            'device_id' => $deviceId,
            'device_fingerprint' => $fingerprint,
            'device_name' => 'Honor Android',
        ]);
        $this->assertDatabaseHas('user_push_subscriptions', [
            'user_id' => $owner['id'],
            'device_id' => $deviceId,
            'device_fingerprint' => $fingerprint,
            'device_name' => 'Honor Android',
        ]);
    }

    public function test_onesignal_subscription_matches_flutter_contract_and_is_owner_scoped(): void
    {
        $first = $this->account('OneSignal owner');
        $second = $this->account('OneSignal next owner');
        $subscriptionId = '11111111-1111-4111-8111-111111111111';

        $this->withToken($first['token'])
            ->postJson('/api/v1/push/subscriptions', [
                'subscription_id' => $subscriptionId,
                'platform' => 'tv',
                'app_version' => '4.4.0',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        Auth::forgetGuards();
        $this->withToken($first['token'])
            ->postJson('/api/v1/push/subscriptions', [
                'subscription_id' => $subscriptionId,
                'platform' => 'tv',
                'app_version' => '4.4.1',
            ])
            ->assertOk();

        $this->assertDatabaseCount('user_push_subscriptions', 1);
        $this->assertSame('4.4.1', UserPushSubscription::query()->sole()->app_version);

        // OneSignal IDs are device-scoped; a new authenticated account claims
        // the same installation and the old account must no longer own it.
        Auth::forgetGuards();
        $this->withToken($second['token'])
            ->postJson('/api/v1/push/subscriptions', [
                'subscription_id' => $subscriptionId,
                'platform' => 'tv',
                'app_version' => '4.4.1',
            ])
            ->assertOk();

        $this->assertDatabaseCount('user_push_subscriptions', 1);
        $this->assertSame($second['id'], (int) UserPushSubscription::query()->sole()->user_id);

        Auth::forgetGuards();
        $this->withToken($first['token'])
            ->deleteJson('/api/v1/push/subscriptions/'.$subscriptionId)
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertDatabaseCount('user_push_subscriptions', 1);

        Auth::forgetGuards();
        $this->withToken($second['token'])
            ->deleteJson('/api/v1/push/subscriptions/'.$subscriptionId)
            ->assertOk();
        $this->assertDatabaseCount('user_push_subscriptions', 0);
    }

    public function test_push_registration_rejects_guests_without_auth_and_malformed_tokens(): void
    {
        $this->postJson('/api/v1/push/subscriptions', [
            'subscription_id' => 'not-a-uuid',
            'platform' => 'android',
        ])->assertUnauthorized();

        $owner = $this->account('validation');

        $this->withToken($owner['token'])
            ->postJson('/api/v1/devices/register', [
                'fcm_token' => 'too-short',
                'platform' => 'android',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('fcm_token');

        $this->withToken($owner['token'])
            ->postJson('/api/v1/push/subscriptions', [
                'subscription_id' => 'not-a-uuid',
                'platform' => 'android',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('subscription_id');
    }

    public function test_fcm_registration_rejects_an_eleventh_active_subscription_but_allows_idempotent_refresh(): void
    {
        $owner = $this->account('subscription cap');
        $tokens = [];

        for ($index = 1; $index <= 10; $index++) {
            $token = sprintf('synthetic-fcm-cap-%02d-0123456789abcdef', $index);
            $tokens[] = $token;
            Auth::forgetGuards();
            $this->withToken($owner['token'])
                ->postJson('/api/v1/devices/register', [
                    'fcm_token' => $token,
                    'platform' => 'android',
                    'app_version' => '5.0.0',
                ])
                ->assertOk();
        }

        $this->assertDatabaseCount('user_push_subscriptions', 10);

        Auth::forgetGuards();
        $this->withToken($owner['token'])
            ->postJson('/api/v1/devices/register', [
                'fcm_token' => $tokens[0],
                'platform' => 'android',
                'app_version' => '5.0.1',
            ])
            ->assertOk();

        Auth::forgetGuards();
        $this->withToken($owner['token'])
            ->postJson('/api/v1/devices/register', [
                'fcm_token' => 'TEST_ONLY_FCM_TOKEN_000000000000000000000000',
                'platform' => 'android',
                'app_version' => '5.0.0',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('fcm_token');

        $this->assertDatabaseCount('user_push_subscriptions', 10);
        $this->assertSame('5.0.1', UserPushSubscription::query()
            ->where('token_hash', hash_hmac('sha256', 'fcm:'.$tokens[0], (string) config('app.key')))
            ->value('app_version'));
    }

    public function test_account_deletion_cascades_push_subscriptions(): void
    {
        $owner = $this->account('delete');
        $subscriptionId = '22222222-2222-4222-8222-222222222222';

        $this->withToken($owner['token'])
            ->postJson('/api/v1/push/subscriptions', [
                'subscription_id' => $subscriptionId,
                'platform' => 'android',
            ])
            ->assertOk();

        Auth::forgetGuards();
        $this->withToken($owner['token'])->deleteJson('/api/v1/user/account')->assertOk();

        $this->assertDatabaseMissing('user_push_subscriptions', ['user_id' => $owner['id']]);
        $this->assertDatabaseMissing('users', ['id' => $owner['id']]);
    }
}
