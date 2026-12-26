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
}
