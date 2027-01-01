<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AdminOperationsTest extends TestCase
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
            'name' => 'Ops Test',
            'email' => $email,
            'username' => 'u_'.Str::lower(Str::random(10)),
            'password' => Hash::make('Strong-test-password-123!'),
            'provider' => 'email',
            'email_verified_at' => now(),
            'is_verified' => true,
            'is_account_verified' => true,
            'is_guest' => false,
            'profile_id' => 0,
        ]);
    }

    private function adminToken(): string
    {
        $user = $this->user('owner-ops@example.test');

        $membershipId = DB::table('admin_memberships')->insertGetId([
            'user_id' => $user->id,
            'role' => 'owner',
            'permissions' => '[]',
            'status' => 'active',
            'mfa_enabled' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('admin_owner_registry')
            ->where('id', 1)
            ->update(['user_id' => $user->id]);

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

    public function test_suspend_revokes_sessions_blocks_login_and_protected_routes_then_restore_allows_login(): void
    {
        $adminToken = $this->adminToken();
        $user = $this->user('suspend-ops@example.test');

        $user->createToken('device');

        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/users/'.$user->id.'/suspend', [
                'reason' => 'Abuse',
            ])
            ->assertOk()
            ->assertJsonPath('data.account_status', 'suspended')
            ->assertJsonPath('data.revoked_sessions', 1);

        $this->assertDatabaseCount('personal_access_tokens', 0);

        $newToken = $user->createToken('post-suspend')->plainTextToken;

        $this->withToken($newToken)
            ->getJson('/api/v1/user/profile')
            ->assertForbidden()
            ->assertJsonPath('code', 'account_suspended');

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'Strong-test-password-123!',
        ])->assertForbidden();

        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/users/'.$user->id.'/restore')
            ->assertOk();

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'Strong-test-password-123!',
        ])->assertOk();
    }

    public function test_ad_free_grant_and_revoke_append_events(): void
    {
        $adminToken = $this->adminToken();
        $user = $this->user('sub-ops@example.test');

        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/users/'.$user->id.'/entitlement', [
                'action' => 'grant',
                'days' => 30,
            ])
            ->assertOk()
            ->assertJsonPath('data.projection_status', 'applied');

        $this->assertDatabaseHas('subscription_events', [
            'user_id' => $user->id,
            'event_type' => 'granted',
            'source' => 'administrative',
        ]);

        $this->withToken($adminToken)
            ->getJson('/api/v1/admin/users/'.$user->id)
            ->assertOk()
            ->assertJsonPath('data.entitlements.0.active', true);

        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/users/'.$user->id.'/entitlement', [
                'action' => 'revoke',
            ])
            ->assertOk()
            ->assertJsonPath('data.event_type', 'revoked');

        $this->assertDatabaseCount('subscription_events', 2);
    }

    public function test_announcement_can_be_read_and_deleted(): void
    {
        $adminToken = $this->adminToken();
        $user = $this->user('notice-ops@example.test');
        $userToken = $user->createToken('inbox')->plainTextToken;

        $announcement = $this->withToken($adminToken)
            ->postJson('/api/v1/admin/notifications/announcements', [
                'title' => 'Service update',
                'body' => 'Planned maintenance',
                'category' => 'update',
            ])
            ->assertCreated()
            ->json('data');

        $this->withToken($userToken)
            ->getJson('/api/v1/user/announcements')
            ->assertOk()
            ->assertJsonPath('data.items.0.title', 'Service update');

        $this->withToken($userToken)
            ->postJson('/api/v1/user/announcements/'.$announcement['id'].'/read')
            ->assertOk();

        $this->assertDatabaseHas('admin_announcement_reads', [
            'announcement_id' => $announcement['id'],
            'user_id' => $user->id,
        ]);

        $this->withToken($adminToken)
            ->deleteJson('/api/v1/admin/notifications/announcements/'.$announcement['id'])
            ->assertOk();

        $this->withToken($userToken)
            ->getJson('/api/v1/user/announcements')
            ->assertOk()
            ->assertJsonPath('data.items', []);
    }

    public function test_maintenance_mode_can_be_toggled_without_locking_out_admin_or_health(): void
    {
        $adminToken = $this->adminToken();

        $this->withToken($adminToken)
            ->putJson('/api/v1/admin/runtime-config', [
                'maintenance_mode' => true,
                'maintenance_message' => 'Maintenance window',
            ])
            ->assertOk();

        $this->getJson('/api/v1/health')->assertOk();

        $this->withToken($adminToken)
            ->getJson('/api/v1/admin/auth/me')
            ->assertOk();

        $this->postJson('/api/v1/auth/guest')
            ->assertStatus(503)
            ->assertJsonPath('code', 'maintenance_mode');

        $this->withToken($adminToken)
            ->putJson('/api/v1/admin/runtime-config', [
                'maintenance_mode' => false,
            ])
            ->assertOk();

        $this->postJson('/api/v1/auth/guest')->assertOk();
    }

    public function test_account_delete_requires_acknowledgement_of_positive_wallet_balance(): void
    {
        $adminToken = $this->adminToken();
        $user = $this->user('delete-ops@example.test');

        DB::table('user_wallets')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'currency' => 'USD',
            'balance_cents' => 2500,
            'spendable_cents' => 2500,
            'status' => 'active',
            'frozen' => false,
            'revision' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withToken($adminToken)
            ->deleteJson('/api/v1/admin/users/'.$user->id, [
                'confirm_email' => $user->email,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'wallet_credit_acknowledgement_required');

        $this->withToken($adminToken)
            ->deleteJson('/api/v1/admin/users/'.$user->id, [
                'confirm_email' => $user->email,
                'acknowledge_wallet_credit' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.deleted', true);

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    public function test_in_app_announcement_can_be_edited_and_change_is_visible_to_users(): void
    {
        $adminToken = $this->adminToken();
        $user = $this->user('announcement-edit@example.test');
        $userToken = $user->createToken('inbox')->plainTextToken;

        $announcement = $this->withToken($adminToken)
            ->postJson('/api/v1/admin/notifications/announcements', [
                'title' => 'Original title',
                'body' => 'Original message',
                'category' => 'info',
            ])
            ->assertCreated()
            ->json('data');

        $this->withToken($adminToken)
            ->patchJson('/api/v1/admin/notifications/announcements/'.$announcement['id'], [
                'title' => 'Updated title',
                'body' => 'Updated message',
                'category' => 'security',
            ])
            ->assertOk()
            ->assertJsonPath('data.title', 'Updated title')
            ->assertJsonPath('data.category', 'security');

        $this->withToken($userToken)
            ->getJson('/api/v1/user/announcements')
            ->assertOk()
            ->assertJsonPath('data.items.0.title', 'Updated title')
            ->assertJsonPath('data.items.0.body', 'Updated message');
    }

    public function test_draft_published_and_blocked_releases_can_be_edited_without_changing_their_status(): void
    {
        $adminToken = $this->adminToken();

        $release = $this->withToken($adminToken)
            ->postJson('/api/v1/admin/releases', [
                'platform' => 'android',
                'channel' => 'stable',
                'version' => '1.0.0',
                'build_number' => 100,
                'minimum_supported_build' => 1,
                'download_url' => 'https://downloads.example.test/raven23.apk',
                'release_notes' => 'Initial draft',
                'force_update' => false,
            ])
            ->assertCreated()
            ->json('data');

        $this->withToken($adminToken)
            ->putJson('/api/v1/admin/releases/'.$release['id'], [
                'platform' => 'android',
                'channel' => 'beta',
                'version' => '1.0.1',
                'build_number' => 101,
                'minimum_supported_build' => 100,
                'download_url' => 'https://downloads.example.test/raven23-beta.apk',
                'release_notes' => 'Revised draft',
                'force_update' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.version', '1.0.1')
            ->assertJsonPath('data.channel', 'beta')
            ->assertJsonPath('data.force_update', true);

        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/releases/'.$release['id'].'/publish')
            ->assertOk();

        $publishedAt = DB::table('admin_releases')
            ->where('id', $release['id'])
            ->value('published_at');

        $this->withToken($adminToken)
            ->putJson('/api/v1/admin/releases/'.$release['id'], [
                'platform' => 'android',
                'channel' => 'stable',
                'version' => '1.0.2',
                'build_number' => 102,
                'minimum_supported_build' => 100,
                'grace_period_hours' => 72,
                'download_url' => 'https://downloads.example.test/raven23-next.apk',
                'release_notes' => 'Published release corrected',
                'force_update' => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.version', '1.0.2')
            ->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.force_update', false);

        $this->assertDatabaseHas('admin_releases', [
            'id' => $release['id'],
            'status' => 'published',
            'published_at' => $publishedAt,
            'build_number' => 102,
            'grace_period_hours' => 72,
        ]);

        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/releases/'.$release['id'].'/block')
            ->assertOk();

        $this->withToken($adminToken)
            ->putJson('/api/v1/admin/releases/'.$release['id'], [
                'platform' => 'android',
                'channel' => 'stable',
                'version' => '1.0.3',
                'build_number' => 103,
                'minimum_supported_build' => 100,
                'grace_period_hours' => 168,
                'download_url' => 'https://downloads.example.test/raven23-fixed.apk',
                'release_notes' => 'Corrected while blocked',
                'force_update' => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.version', '1.0.3')
            ->assertJsonPath('data.status', 'blocked');

        $this->assertDatabaseHas('admin_audit_logs', ['event' => 'admin.release.updated']);
    }

    public function test_release_delete_requires_dedicated_permission_and_keeps_an_audit_snapshot(): void
    {
        $ownerToken = $this->adminToken();
        $release = $this->withToken($ownerToken)
            ->postJson('/api/v1/admin/releases', [
                'platform' => 'android',
                'channel' => 'stable',
                'version' => '2.0.0',
                'build_number' => 200,
                'minimum_supported_build' => 100,
                'download_url' => 'https://downloads.example.test/raven23-2.apk',
                'release_notes' => 'Delete permission fixture',
                'force_update' => false,
            ])
            ->assertCreated()
            ->json('data');

        $readOnlyToken = $this->limitedAdminToken(['releases.read']);
        $this->withToken($readOnlyToken)
            ->deleteJson('/api/v1/admin/releases/'.$release['id'])
            ->assertForbidden();

        $publishOnlyToken = $this->limitedAdminToken(['releases.publish']);
        $this->withToken($publishOnlyToken)
            ->deleteJson('/api/v1/admin/releases/'.$release['id'])
            ->assertForbidden();

        $deleteToken = $this->limitedAdminToken(['releases.delete']);
        $this->withToken($deleteToken)
            ->deleteJson('/api/v1/admin/releases/'.$release['id'])
            ->assertOk()
            ->assertJsonPath('data.deleted', true)
            ->assertJsonPath('data.id', (string) $release['id']);

        $this->assertDatabaseMissing('admin_releases', ['id' => $release['id']]);
        $audit = DB::table('admin_audit_logs')
            ->where('event', 'admin.release.deleted')
            ->orderByDesc('created_at')
            ->first();
        $this->assertNotNull($audit);
        $metadata = json_decode((string) $audit->metadata, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame((string) $release['id'], (string) $metadata['release_id']);
        $this->assertSame('2.0.0', $metadata['version']);
    }

    public function test_system_health_reports_verified_checks_and_unmeasured_services_honestly(): void
    {
        config([
            'services.raven23_push.enabled' => false,
            'services.raven23_push.provider' => 'none',
        ]);
        $adminToken = $this->adminToken();

        $response = $this->withToken($adminToken)
            ->getJson('/api/v1/admin/system-health')
            ->assertOk()
            ->assertJsonPath('data.overall_status', 'unmeasured');

        $checks = collect($response->json('data.checks'))->keyBy('key');
        $this->assertSame('healthy', $checks['application']['status']);
        $this->assertSame('healthy', $checks['database']['status']);
        $this->assertSame('healthy', $checks['schema']['status']);
        $this->assertSame('healthy', $checks['cache']['status']);
        $this->assertSame('healthy', $checks['queue']['status']);
        $this->assertSame('not_applicable', $checks['queue_worker']['status']);
        $this->assertSame('unmeasured', $checks['scheduler']['status']);
        $this->assertSame('healthy', $checks['notifications']['status']);
        $this->assertSame('disabled', $checks['push']['status']);
        $this->assertSame('unmeasured', $checks['external_services']['status']);
        $this->assertArrayNotHasKey('service_account_json', $checks['push']['metrics']);
        $this->assertArrayNotHasKey('private_key', $checks['push']['metrics']);
    }

    public function test_system_health_requires_its_dedicated_read_permission(): void
    {
        $dashboardOnlyToken = $this->limitedAdminToken(['dashboard.read']);
        $this->withToken($dashboardOnlyToken)
            ->getJson('/api/v1/admin/system-health')
            ->assertForbidden();

        $healthReaderToken = $this->limitedAdminToken(['system.health.read']);
        $this->withToken($healthReaderToken)
            ->getJson('/api/v1/admin/system-health')
            ->assertOk()
            ->assertJsonPath('data.checks.0.key', 'application');
    }

    private function limitedAdminToken(array $permissions): string
    {
        $user = $this->user('limited-'.Str::lower(Str::random(10)).'@example.test');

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

    public function test_user_lifecycle_mutations_require_their_exact_permissions(): void
    {
        $adminToken = $this->limitedAdminToken(['users.read']);
        $user = $this->user('permission-target@example.test');
        $user->createToken('device');

        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/users/'.$user->id.'/suspend', ['reason' => 'Test'])
            ->assertForbidden();

        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/users/'.$user->id.'/restore')
            ->assertForbidden();

        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/users/'.$user->id.'/sessions/revoke')
            ->assertForbidden();

        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/users/'.$user->id.'/entitlement', [
                'action' => 'grant',
                'days' => 30,
            ])
            ->assertForbidden();

        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/users/'.$user->id.'/warning', [
                'title' => 'Account warning',
                'body' => 'Please review your account activity.',
            ])
            ->assertForbidden();

        $this->withToken($adminToken)
            ->deleteJson('/api/v1/admin/users/'.$user->id, [
                'confirm_email' => $user->email,
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseMissing('user_account_statuses', ['user_id' => $user->id]);
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->assertDatabaseCount('subscription_events', 0);
        $this->assertDatabaseCount('admin_announcements', 0);
    }

    public function test_announcement_publish_and_delete_are_separately_permission_gated(): void
    {
        $ownerToken = $this->adminToken();
        $announcement = $this->withToken($ownerToken)
            ->postJson('/api/v1/admin/notifications/announcements', [
                'title' => 'Original title',
                'body' => 'Original body',
                'category' => 'info',
            ])
            ->assertCreated()
            ->json('data');

        $readOnlyToken = $this->limitedAdminToken(['notifications.read']);

        $this->withToken($readOnlyToken)
            ->postJson('/api/v1/admin/notifications/announcements', [
                'title' => 'Unauthorized title',
                'body' => 'Unauthorized body',
            ])
            ->assertForbidden();

        $this->withToken($readOnlyToken)
            ->patchJson('/api/v1/admin/notifications/announcements/'.$announcement['id'], [
                'title' => 'Unauthorized edit',
            ])
            ->assertForbidden();

        $this->withToken($readOnlyToken)
            ->deleteJson('/api/v1/admin/notifications/announcements/'.$announcement['id'])
            ->assertForbidden();

        $publisherToken = $this->limitedAdminToken(['notifications.publish']);

        $this->withToken($publisherToken)
            ->patchJson('/api/v1/admin/notifications/announcements/'.$announcement['id'], [
                'title' => 'Authorized publisher edit',
            ])
            ->assertOk();

        $this->withToken($publisherToken)
            ->deleteJson('/api/v1/admin/notifications/announcements/'.$announcement['id'])
            ->assertForbidden();

        $this->assertDatabaseHas('admin_announcements', [
            'id' => $announcement['id'],
            'title' => 'Authorized publisher edit',
            'status' => 'published',
            'deleted_at' => null,
        ]);
    }

    public function test_runtime_configuration_write_requires_config_write_permission(): void
    {
        $adminToken = $this->limitedAdminToken(['config.read']);

        $this->withToken($adminToken)
            ->putJson('/api/v1/admin/runtime-config', [
                'maintenance_mode' => true,
                'maintenance_message' => 'Unauthorized maintenance',
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('admin_runtime_settings', [
            'setting_key' => 'maintenance_mode',
        ]);
        $this->assertDatabaseMissing('admin_runtime_settings', [
            'setting_key' => 'maintenance_message',
        ]);
    }

    public function test_release_writes_require_publish_block_and_restore_permissions(): void
    {
        $ownerToken = $this->adminToken();
        $release = $this->withToken($ownerToken)
            ->postJson('/api/v1/admin/releases', [
                'platform' => 'android',
                'channel' => 'stable',
                'version' => '2.0.0',
                'build_number' => 200,
                'minimum_supported_build' => 100,
                'download_url' => 'https://downloads.example.test/raven23-2.apk',
                'release_notes' => 'Permission test fixture',
                'force_update' => false,
            ])
            ->assertCreated()
            ->json('data');

        $this->withToken($ownerToken)
            ->postJson('/api/v1/admin/releases/'.$release['id'].'/publish')
            ->assertOk();

        $this->withToken($ownerToken)
            ->postJson('/api/v1/admin/releases/'.$release['id'].'/block')
            ->assertOk();

        $readOnlyToken = $this->limitedAdminToken(['releases.read']);

        $this->withToken($readOnlyToken)
            ->postJson('/api/v1/admin/releases', [
                'platform' => 'android',
                'channel' => 'beta',
                'version' => '2.0.1',
                'build_number' => 201,
                'download_url' => 'https://downloads.example.test/raven23-2-1.apk',
            ])
            ->assertForbidden();

        $this->withToken($readOnlyToken)
            ->putJson('/api/v1/admin/releases/'.$release['id'], [
                'version' => '2.0.2',
            ])
            ->assertForbidden();

        $this->withToken($readOnlyToken)
            ->postJson('/api/v1/admin/releases/'.$release['id'].'/publish')
            ->assertForbidden();

        $this->withToken($readOnlyToken)
            ->postJson('/api/v1/admin/releases/'.$release['id'].'/block')
            ->assertForbidden();

        $this->withToken($readOnlyToken)
            ->postJson('/api/v1/admin/releases/'.$release['id'].'/restore')
            ->assertForbidden();

        $this->assertDatabaseHas('admin_releases', [
            'id' => $release['id'],
            'status' => 'blocked',
            'version' => '2.0.0',
        ]);
    }
}
