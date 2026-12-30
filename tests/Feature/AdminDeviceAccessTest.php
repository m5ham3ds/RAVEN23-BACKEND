<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AdminDeviceAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'cache.default' => 'array',
            'queue.default' => 'sync',
        ]);

        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        $this->artisan('migrate:fresh', ['--force' => true])
            ->assertExitCode(0);
    }

    private function user(string $email): User
    {
        return User::query()->forceCreate([
            'name' => 'Device Test',
            'email' => $email,
            'username' => 'device_'.Str::lower(Str::random(10)),
            'password' => Hash::make('Strong-test-password-123!'),
            'provider' => 'email',
            'email_verified_at' => now(),
            'is_verified' => true,
            'is_account_verified' => true,
            'is_guest' => false,
            'profile_id' => 0,
        ]);
    }

    private function adminToken(array $permissions = []): string
    {
        $user = $this->user('device-owner-'.Str::lower(Str::random(8)).'@example.test');
        $membershipId = DB::table('admin_memberships')->insertGetId([
            'user_id' => $user->id,
            'role' => $permissions === [] ? 'owner' : 'administrator',
            'permissions' => json_encode($permissions, JSON_THROW_ON_ERROR),
            'status' => 'active',
            'mfa_enabled' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($permissions === []) {
            DB::table('admin_owner_registry')->where('id', 1)->update(['user_id' => $user->id]);
        }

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

    private function registerDevice(
        User $user,
        string $deviceId,
        ?string $fingerprint = null,
    ): void {
        DB::table('user_devices')->insert([
            'user_id' => $user->id,
            'device_id' => $deviceId,
            'device_fingerprint' => $fingerprint,
            'device_name' => 'Honor Android',
            'platform' => 'android',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_device_block_is_global_across_accounts_and_can_be_restored_without_revoking_the_user(): void
    {
        $ownerToken = $this->adminToken();
        $firstUser = $this->user('device-first@example.test');
        $secondUser = $this->user('device-second@example.test');
        $deviceId = (string) Str::uuid();

        $this->registerDevice($firstUser, $deviceId);
        $this->registerDevice($secondUser, $deviceId);

        $userToken = $firstUser->createToken('existing-phone')->plainTextToken;
        DB::table('personal_access_tokens')
            ->where('tokenable_id', $firstUser->id)
            ->update(['device_id' => $deviceId, 'device_name' => 'Honor Android', 'platform' => 'android']);

        $this->withToken($ownerToken)
            ->getJson('/api/v1/admin/devices')
            ->assertOk()
            ->assertJsonPath('data.items.0.device_id', $deviceId)
            ->assertJsonPath('data.items.0.linked_accounts', 2)
            ->assertJsonPath('data.items.0.access_status', 'active');

        $this->withToken($ownerToken)
            ->postJson('/api/v1/admin/devices/'.$deviceId.'/block', [
                'reason' => 'Repeated abuse reports',
            ])
            ->assertOk()
            ->assertJsonPath('data.access_status', 'blocked');

        $this->postJson('/api/v1/auth/login', [
            'email' => $secondUser->email,
            'password' => 'Strong-test-password-123!',
            'device_id' => $deviceId,
            'device_name' => 'Honor Android',
            'platform' => 'android',
        ])->assertForbidden()
            ->assertJsonPath('code', 'device_blocked');

        $this->withToken($userToken)
            ->getJson('/api/v1/user/profile')
            ->assertForbidden()
            ->assertJsonPath('code', 'device_blocked');

        $this->withToken($ownerToken)
            ->getJson('/api/v1/admin/devices')
            ->assertOk()
            ->assertJsonPath('data.items.0.access_status', 'blocked');

        $this->withToken($ownerToken)
            ->postJson('/api/v1/admin/devices/'.$deviceId.'/restore')
            ->assertOk()
            ->assertJsonPath('data.access_status', 'active');

        $this->withToken($userToken)
            ->getJson('/api/v1/user/profile')
            ->assertOk();

        $this->assertDatabaseHas('users', ['id' => $firstUser->id]);
        $this->assertDatabaseHas('users', ['id' => $secondUser->id]);
        $this->assertDatabaseHas('device_access_controls', [
            'device_id' => $deviceId,
            'status' => 'active',
            'restored_by_membership_id' => DB::table('admin_memberships')->where('role', 'owner')->value('id'),
        ]);
        $this->assertDatabaseHas('admin_audit_logs', ['event' => 'admin.device.blocked']);
        $this->assertDatabaseHas('admin_audit_logs', ['event' => 'admin.device.restored']);
    }

    public function test_successful_android_login_persists_stable_fingerprint_to_device_and_session(): void
    {
        $user = $this->user('stable-device-login@example.test');
        $deviceId = (string) Str::uuid();
        $fingerprint = hash('sha256', 'android-id-derived-login-test');

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'Strong-test-password-123!',
            'device_id' => $deviceId,
            'device_fingerprint' => $fingerprint,
            'device_name' => 'Honor Android',
            'platform' => 'android',
        ])->assertOk()
            ->assertJsonPath('success', true);

        $plainToken = (string) $response->json('token');
        $tokenParts = explode('|', $plainToken, 2);
        $this->assertCount(2, $tokenParts);

        $storedToken = DB::table('personal_access_tokens')
            ->where('id', (int) $tokenParts[0])
            ->first();

        $this->assertNotNull($storedToken);
        $this->assertSame(hash('sha256', $tokenParts[1]), $storedToken->token);
        $this->assertSame($fingerprint, $storedToken->device_fingerprint);

        $this->assertDatabaseHas('user_devices', [
            'user_id' => $user->id,
            'device_id' => $deviceId,
            'device_fingerprint' => $fingerprint,
            'device_name' => 'Honor Android',
            'platform' => 'android',
        ]);

        $ownerToken = $this->adminToken();
        $this->withToken($ownerToken)
            ->getJson('/api/v1/admin/devices')
            ->assertOk()
            ->assertJsonFragment([
                'device_id' => $deviceId,
                'stable_identity_available' => true,
            ]);
    }

    public function test_stable_android_fingerprint_blocks_reinstalled_alias_and_restores_existing_sessions(): void
    {
        $ownerToken = $this->adminToken();
        $firstUser = $this->user('stable-device-first@example.test');
        $secondUser = $this->user('stable-device-second@example.test');
        $originalInstallId = (string) Str::uuid();
        $reinstalledInstallId = (string) Str::uuid();
        $fingerprint = hash('sha256', 'android-id-derived-test-value');

        $this->registerDevice($firstUser, $originalInstallId, $fingerprint);
        $this->registerDevice($secondUser, $reinstalledInstallId, $fingerprint);
        DB::table('user_devices')->where('device_id', $originalInstallId)
            ->update(['first_seen_at' => now()->subMinute()]);
        DB::table('user_devices')->where('device_id', $reinstalledInstallId)
            ->update(['first_seen_at' => now()]);

        $existingToken = $firstUser->createToken('before-reinstall')->plainTextToken;
        DB::table('personal_access_tokens')
            ->where('tokenable_id', $firstUser->id)
            ->update([
                'device_id' => $originalInstallId,
                'device_fingerprint' => $fingerprint,
                'device_name' => 'Honor Android',
                'platform' => 'android',
            ]);

        $this->withToken($ownerToken)
            ->postJson('/api/v1/admin/devices/'.$originalInstallId.'/block', [
                'reason' => 'Repeated abuse reports',
            ])
            ->assertOk()
            ->assertJsonPath('data.stable_identity_available', true);

        // The reinstalled copy has a different transient UUID and a different
        // account, but the stable app-scoped fingerprint remains the same.
        $this->postJson('/api/v1/auth/login', [
            'email' => $secondUser->email,
            'password' => 'Strong-test-password-123!',
            'device_id' => $reinstalledInstallId,
            'device_fingerprint' => $fingerprint,
            'device_name' => 'Honor Android',
            'platform' => 'android',
        ])->assertForbidden()
            ->assertJsonPath('code', 'device_blocked');

        // A pre-existing token is also denied using its persisted fingerprint.
        $this->withToken($existingToken)
            ->getJson('/api/v1/user/profile')
            ->assertForbidden()
            ->assertJsonPath('code', 'device_blocked');

        $this->withToken($ownerToken)
            ->getJson('/api/v1/admin/devices')
            ->assertOk()
            ->assertJsonFragment([
                'device_id' => $originalInstallId,
                'access_status' => 'blocked',
                'stable_identity_available' => true,
            ]);

        // The same global control record is restorable through a different
        // installation UUID that represents the same stable Android identity.
        $this->withToken($ownerToken)
            ->postJson('/api/v1/admin/devices/'.$reinstalledInstallId.'/restore')
            ->assertOk()
            ->assertJsonPath('data.access_status', 'active')
            ->assertJsonPath('data.stable_identity_available', true);

        $this->withToken($existingToken)
            ->getJson('/api/v1/user/profile')
            ->assertOk();

        $this->assertDatabaseHas('device_access_controls', [
            'device_id' => $originalInstallId,
            'device_fingerprint' => $fingerprint,
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('admin_audit_logs', ['event' => 'admin.device.blocked']);
        $this->assertDatabaseHas('admin_audit_logs', ['event' => 'admin.device.restored']);
    }

    public function test_admin_device_index_groups_reinstall_aliases_by_stable_fingerprint(): void
    {
        $ownerToken = $this->adminToken();
        $firstUser = $this->user('stable-index-first@example.test');
        $secondUser = $this->user('stable-index-second@example.test');
        $firstInstall = (string) Str::uuid();
        $secondInstall = (string) Str::uuid();
        $fingerprint = hash('sha256', 'one-physical-android-device');

        $this->registerDevice($firstUser, $firstInstall, $fingerprint);
        $this->registerDevice($secondUser, $secondInstall, $fingerprint);
        DB::table('user_devices')->where('device_id', $firstInstall)
            ->update(['first_seen_at' => now()->subMinute()]);
        DB::table('user_devices')->where('device_id', $secondInstall)
            ->update(['first_seen_at' => now()]);

        $this->withToken($ownerToken)
            ->getJson('/api/v1/admin/devices')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.device_id', $firstInstall)
            ->assertJsonPath('data.items.0.linked_accounts', 2)
            ->assertJsonPath('data.items.0.installation_count', 2)
            ->assertJsonPath('data.items.0.stable_identity_available', true);
    }

    public function test_admin_device_delete_removes_stable_aliases_sessions_and_push_subscriptions_only_after_unblock(): void
    {
        $ownerToken = $this->adminToken();
        $firstUser = $this->user('device-delete-first@example.test');
        $secondUser = $this->user('device-delete-second@example.test');
        $firstInstall = (string) Str::uuid();
        $secondInstall = (string) Str::uuid();
        $fingerprint = hash('sha256', 'one-device-to-delete');

        $this->registerDevice($firstUser, $firstInstall, $fingerprint);
        $this->registerDevice($secondUser, $secondInstall, $fingerprint);

        $firstUser->createToken('first-device-session');
        $secondUser->createToken('second-device-session');
        foreach ([[$firstUser, $firstInstall], [$secondUser, $secondInstall]] as [$user, $install]) {
            DB::table('personal_access_tokens')
                ->where('tokenable_id', $user->id)
                ->update([
                    'device_id' => $install,
                    'device_fingerprint' => $fingerprint,
                    'device_name' => 'Honor Android',
                    'platform' => 'android',
                ]);
        }
        DB::table('user_push_subscriptions')->insert([
            'user_id' => $firstUser->id,
            'provider' => 'fcm',
            'token_hash' => hash('sha256', 'synthetic-delete-push-token'),
            'token' => 'encrypted-test-push-token',
            'platform' => 'android',
            'app_version' => '5.0.0',
            'device_id' => $firstInstall,
            'device_fingerprint' => $fingerprint,
            'device_name' => 'Honor Android',
            'last_seen_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withToken($ownerToken)
            ->postJson('/api/v1/admin/devices/'.$firstInstall.'/block', [
                'reason' => 'Test blocked-state protection',
            ])
            ->assertOk();

        $this->withToken($ownerToken)
            ->deleteJson('/api/v1/admin/devices/'.$firstInstall)
            ->assertStatus(409)
            ->assertJsonPath('code', 'device_blocked');

        $this->assertDatabaseCount('user_devices', 2);
        $this->assertDatabaseCount('user_push_subscriptions', 1);

        $this->withToken($ownerToken)
            ->postJson('/api/v1/admin/devices/'.$secondInstall.'/restore')
            ->assertOk();

        $this->withToken($ownerToken)
            ->deleteJson('/api/v1/admin/devices/'.$firstInstall)
            ->assertOk()
            ->assertJsonPath('data.installation_count', 2)
            ->assertJsonPath('data.deleted_device_records', 2)
            ->assertJsonPath('data.revoked_sessions', 2)
            ->assertJsonPath('data.deleted_push_subscriptions', 1);

        $this->assertDatabaseMissing('user_devices', ['device_fingerprint' => $fingerprint]);
        $this->assertDatabaseMissing('personal_access_tokens', ['device_fingerprint' => $fingerprint]);
        $this->assertDatabaseMissing('user_push_subscriptions', ['device_fingerprint' => $fingerprint]);
        $this->assertDatabaseMissing('device_access_controls', ['device_fingerprint' => $fingerprint]);
        $this->assertDatabaseHas('admin_audit_logs', ['event' => 'admin.device.deleted']);
    }

    public function test_device_controls_require_separate_read_block_and_restore_permissions(): void
    {
        $ownerToken = $this->adminToken();
        $user = $this->user('device-permissions@example.test');
        $deviceId = (string) Str::uuid();
        $this->registerDevice($user, $deviceId);

        $readOnly = $this->adminToken(['devices.read']);
        $blockOnly = $this->adminToken(['devices.block']);
        $restoreOnly = $this->adminToken(['devices.restore']);

        $this->withToken($readOnly)
            ->getJson('/api/v1/admin/devices')
            ->assertOk();

        $this->withToken($readOnly)
            ->postJson('/api/v1/admin/devices/'.$deviceId.'/block', ['reason' => 'Not allowed'])
            ->assertForbidden();

        $this->withToken($blockOnly)
            ->getJson('/api/v1/admin/devices')
            ->assertForbidden();

        $this->withToken($blockOnly)
            ->postJson('/api/v1/admin/devices/'.$deviceId.'/block', ['reason' => 'Policy violation'])
            ->assertOk();

        $this->withToken($restoreOnly)
            ->postJson('/api/v1/admin/devices/'.$deviceId.'/restore')
            ->assertOk();

        $this->assertDatabaseHas('device_access_controls', [
            'device_id' => $deviceId,
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('admin_audit_logs', ['event' => 'admin.device.blocked']);
        $this->assertDatabaseHas('admin_audit_logs', ['event' => 'admin.device.restored']);

        $this->withToken($ownerToken)
            ->getJson('/api/v1/admin/auth/me')
            ->assertOk();
    }

    public function test_unknown_or_already_blocked_devices_cannot_be_changed(): void
    {
        $ownerToken = $this->adminToken();
        $unknown = (string) Str::uuid();

        $this->withToken($ownerToken)
            ->postJson('/api/v1/admin/devices/'.$unknown.'/block', ['reason' => 'Unknown'])
            ->assertNotFound();

        $user = $this->user('device-repeat@example.test');
        $this->registerDevice($user, $unknown);

        $this->withToken($ownerToken)
            ->postJson('/api/v1/admin/devices/'.$unknown.'/block', ['reason' => 'Abuse'])
            ->assertOk();

        $this->withToken($ownerToken)
            ->postJson('/api/v1/admin/devices/'.$unknown.'/block', ['reason' => 'Duplicate'])
            ->assertStatus(409);

        $this->withToken($ownerToken)
            ->postJson('/api/v1/admin/devices/'.$unknown.'/restore')
            ->assertOk();

        $this->withToken($ownerToken)
            ->postJson('/api/v1/admin/devices/'.$unknown.'/restore')
            ->assertStatus(409);
    }
}
