<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Admin\AdminTotp;
use App\Support\GoogleIdTokenVerifier;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminAuthenticationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'array',
            'database.default' => 'sqlite',
            'database.connections.sqlite' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'services.google.client_id' => 'raven23-test-web-client.apps.googleusercontent.com',
            'security.admin_session_hours' => 12,
        ]);
        DB::purge('sqlite');

        Schema::connection('sqlite')->create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('username')->unique();
            $table->string('provider', 24)->default('email');
            $table->string('google_id')->nullable()->unique();
            $table->boolean('is_verified')->default(false);
            $table->boolean('is_account_verified')->default(false);
            $table->boolean('is_guest')->nullable();
            $table->unsignedInteger('profile_id')->default(0);
            $table->text('photo_url')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
        Schema::connection('sqlite')->create('personal_access_tokens', function (Blueprint $table): void {
            $table->id();
            $table->morphs('tokenable');
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
        });
        Schema::connection('sqlite')->create('admin_memberships', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('role', 24)->default('administrator');
            $table->json('permissions');
            $table->string('status', 16)->default('active');
            $table->text('mfa_secret')->nullable();
            $table->boolean('mfa_enabled')->default(false);
            $table->timestamp('mfa_confirmed_at')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::connection('sqlite')->create('admin_owner_registry', function (Blueprint $table): void {
            $table->unsignedSmallInteger('id')->primary();
            $table->foreignId('user_id')->nullable()->unique()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        DB::table('admin_owner_registry')->insert([
            'id' => 1,
            'user_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Schema::connection('sqlite')->create('admin_login_challenges', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('membership_id')->constrained('admin_memberships')->cascadeOnDelete();
            $table->string('method', 16);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();
        });
        Schema::connection('sqlite')->create('admin_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('membership_id')->constrained('admin_memberships')->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->char('ip_fingerprint', 64)->nullable();
            $table->char('user_agent_hash', 64)->nullable();
            $table->timestamps();
        });
        Schema::connection('sqlite')->create('admin_audit_logs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('actor_membership_id')->nullable()->constrained('admin_memberships')->nullOnDelete();
            $table->string('event', 80);
            $table->foreignId('subject_membership_id')->nullable()->constrained('admin_memberships')->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->char('ip_fingerprint', 64)->nullable();
            $table->timestamp('created_at');
        });
        Schema::connection('sqlite')->create('user_devices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('device_id', 64);
            $table->string('device_name', 100)->nullable();
            $table->string('platform', 16)->nullable();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamps();
            $table->unique(['user_id', 'device_id']);
        });
        Schema::connection('sqlite')->create('user_push_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('provider', 16);
            $table->string('token_hash', 64);
            $table->text('token');
            $table->string('platform', 24);
            $table->string('app_version', 32)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
            $table->unique(['provider', 'token_hash']);
        });
        Schema::connection('sqlite')->create('notification_outbox', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->char('idempotency_key', 64)->unique();
            $table->string('notification_type', 40);
            $table->longText('encrypted_payload');
            $table->string('status', 16)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('available_at');
            $table->timestamp('last_dispatched_at')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('last_error_type', 190)->nullable();
            $table->timestamps();
        });
        Schema::connection('sqlite')->create('admin_releases', function (Blueprint $table): void {
            $table->id();
            $table->string('platform', 20);
            $table->string('channel', 20);
            $table->string('version', 40);
            $table->unsignedBigInteger('build_number');
            $table->unsignedBigInteger('minimum_supported_build')->nullable();
            $table->unsignedSmallInteger('grace_period_hours')->default(168);
            $table->text('download_url');
            $table->text('release_notes')->nullable();
            $table->string('status', 16)->default('draft');
            $table->boolean('force_update')->default(false);
            $table->timestamp('published_at')->nullable();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['platform', 'channel', 'build_number']);
        });

        Schema::connection('sqlite')->create('user_account_statuses', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->string('status', 20)->default('active');
            $table->string('reason', 500)->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->foreignId('suspended_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::connection('sqlite')->create('user_entitlements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('code', 80);
            $table->timestamp('starts_at');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('revision')->default(1);
            $table->string('source', 32)->default('internal');
            $table->string('source_reference', 128)->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'code']);
        });
        Schema::connection('sqlite')->create('admin_announcements', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->foreignId('created_by_membership_id')->nullable()->constrained('admin_memberships')->nullOnDelete();
            $table->string('title', 160);
            $table->text('body');
            $table->string('category', 20)->default('info');
            $table->string('status', 16)->default('published');
            $table->timestamp('published_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });
        Schema::connection('sqlite')->create('admin_announcement_reads', function (Blueprint $table): void {
            $table->id();
            $table->uuid('announcement_id')->constrained('admin_announcements')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('read_at');
            $table->timestamps();
            $table->unique(['announcement_id', 'user_id']);
        });
        Schema::connection('sqlite')->create('admin_runtime_settings', function (Blueprint $table): void {
            $table->string('setting_key', 80)->primary();
            $table->text('setting_value');
            $table->foreignId('updated_by_membership_id')->nullable()->constrained('admin_memberships')->nullOnDelete();
            $table->timestamps();
        });
    }

    private function user(string $email, string $password = 'same-raven23-password'): User
    {
        return User::query()->forceCreate([
            'name' => 'RAVEN23 User',
            'email' => $email,
            'email_verified_at' => now(),
            'password' => Hash::make($password),
            'username' => Str::slug(Str::before($email, '@')).'_'.Str::lower(Str::random(4)),
            'provider' => 'email',
            'google_id' => null,
            'is_verified' => true,
            'is_account_verified' => true,
            'is_guest' => false,
            'profile_id' => 0,
        ]);
    }

    private function membership(
        User $user,
        string $role = 'administrator',
        array $permissions = [],
        ?string $secret = null,
        bool $mfaEnabled = false,
    ): int {
        return (int) DB::table('admin_memberships')->insertGetId([
            'user_id' => $user->getKey(),
            'role' => $role,
            'permissions' => json_encode($permissions, JSON_THROW_ON_ERROR),
            'status' => 'active',
            'mfa_secret' => $secret ? Crypt::encryptString($secret) : null,
            'mfa_enabled' => $mfaEnabled,
            'mfa_confirmed_at' => $mfaEnabled ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function issueSession(User $user, int $membershipId, array $permissions = []): string
    {
        $token = bin2hex(random_bytes(32));
        DB::table('admin_sessions')->insert([
            'id' => (string) Str::uuid(),
            'membership_id' => $membershipId,
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addHour(),
            'last_used_at' => now(),
            'revoked_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $token;
    }

    public function test_rfc6238_totp_six_digit_vector(): void
    {
        $this->assertSame(
            '287082',
            app(AdminTotp::class)->currentCode('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 59),
        );
    }

    public function test_password_login_issues_a_session_directly_when_mfa_is_disabled(): void
    {
        $user = $this->user('owner@example.test');
        $this->membership($user, 'owner');
        DB::table('admin_owner_registry')->where('id', 1)->update(['user_id' => $user->id]);

        $response = $this->postJson('/api/v1/admin/auth/login', [
            'email' => $user->email,
            'password' => 'same-raven23-password',
        ])->assertOk()
            ->assertJsonPath('mfa_required', false)
            ->assertJsonPath('admin.email', $user->email)
            ->assertJsonMissingPath('challenge')
            ->assertJsonMissingPath('mfa_setup_secret');

        $token = $response->json('token');
        $this->assertIsString($token);
        $this->assertGreaterThanOrEqual(64, strlen($token));
        $this->assertDatabaseHas('admin_memberships', [
            'user_id' => $user->id,
            'mfa_enabled' => false,
            'mfa_secret' => null,
        ]);
        $this->assertSame(0, DB::table('admin_login_challenges')->count());
        $this->assertSame(1, DB::table('admin_sessions')->count());

        $this->withToken($token)->getJson('/api/v1/admin/auth/me')
            ->assertOk()
            ->assertJsonPath('admin.user_id', (string) $user->id);
    }

    public function test_enabled_mfa_still_requires_a_totp_challenge_before_session(): void
    {
        $user = $this->user('mfa-owner@example.test');
        $secret = app(AdminTotp::class)->generateSecret();
        $this->membership($user, 'owner', [], $secret, true);
        DB::table('admin_owner_registry')->where('id', 1)->update(['user_id' => $user->id]);

        $challenge = $this->postJson('/api/v1/admin/auth/login', [
            'email' => $user->email,
            'password' => 'same-raven23-password',
        ])->assertOk()
            ->assertJsonPath('mfa_required', true)
            ->assertJsonPath('mfa_setup_required', false)
            ->assertJsonMissingPath('token');

        $verified = $this->postJson('/api/v1/admin/auth/mfa/verify', [
            'challenge_id' => $challenge->json('challenge.id'),
            'code' => app(AdminTotp::class)->currentCode($secret),
        ])->assertOk()->assertJsonPath('admin.email', $user->email);

        $token = $verified->json('token');
        $this->assertIsString($token);
        $this->assertSame(1, DB::table('admin_login_challenges')->whereNotNull('consumed_at')->count());

        $this->withToken($token)->getJson('/api/v1/admin/auth/me')
            ->assertOk()
            ->assertJsonPath('admin.user_id', (string) $user->id);
    }

    public function test_owner_can_read_populated_admin_sections_and_manage_release_drafts(): void
    {
        $owner = $this->user('owner@example.test');
        $membership = $this->membership($owner, 'owner');
        DB::table('admin_owner_registry')->where('id', 1)->update(['user_id' => $owner->id]);
        $token = $this->issueSession($owner, $membership);

        $this->withToken($token)->getJson('/api/v1/admin/overview')
            ->assertOk()
            ->assertJsonPath('data.metrics.total_users', 1)
            ->assertJsonStructure(['data' => ['metrics' => ['verified_users', 'active_administrators']]]);

        $this->withToken($token)->getJson('/api/v1/admin/users?q=owner')
            ->assertOk()
            ->assertJsonPath('data.items.0.email', $owner->email);

        $this->withToken($token)->getJson('/api/v1/admin/notifications')
            ->assertOk()
            ->assertJsonStructure(['data' => ['summary', 'items']])
            ->assertJsonMissingPath('data.items.0.encrypted_payload');

        $this->withToken($token)->getJson('/api/v1/admin/runtime-config')
            ->assertOk()
            ->assertJsonPath('data.items.0.name', 'Application environment');

        $draft = $this->withToken($token)->postJson('/api/v1/admin/releases', [
            'platform' => 'android',
            'channel' => 'stable',
            'version' => '1.2.3',
            'build_number' => 123,
            'minimum_supported_build' => 100,
            'download_url' => 'https://downloads.example.test/raven23.apk',
            'release_notes' => 'First managed release.',
            'force_update' => false,
        ])->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.build_number', 123);

        $releaseId = $draft->json('data.id');
        $this->withToken($token)->postJson('/api/v1/admin/releases/'.$releaseId.'/publish')
            ->assertOk()
            ->assertJsonPath('data.status', 'published');

        $this->withToken($token)->getJson('/api/v1/admin/releases')
            ->assertOk()
            ->assertJsonPath('data.items.0.version', '1.2.3');

        $this->withToken($token)->getJson('/api/v1/admin/audit-logs')
            ->assertOk()
            ->assertJsonStructure(['data' => ['items']]);
    }

    public function test_normal_sanctum_user_token_cannot_authenticate_to_admin(): void
    {
        $user = $this->user('member@example.test');
        $this->membership($user, 'administrator', ['dashboard.read']);
        $ordinaryToken = $user->createToken('raven23-android')->plainTextToken;

        $this->withToken($ordinaryToken)->getJson('/api/v1/admin/auth/me')->assertUnauthorized();
        $this->withToken($ordinaryToken)->getJson('/api/v1/admin/administrators')->assertUnauthorized();
    }

    public function test_valid_raven23_password_without_admin_membership_is_not_enough(): void
    {
        $user = $this->user('regular@example.test');

        $this->postJson('/api/v1/admin/auth/login', [
            'email' => $user->email,
            'password' => 'same-raven23-password',
        ])->assertForbidden();
    }

    public function test_google_identity_links_to_the_same_existing_gmail_user_and_requires_mfa(): void
    {
        $user = $this->user('google-owner@gmail.com');
        $secret = app(AdminTotp::class)->generateSecret();
        $this->membership($user, 'administrator', ['dashboard.read'], $secret, true);

        $this->mock(GoogleIdTokenVerifier::class, function ($mock): void {
            $mock->shouldReceive('verify')->once()->with('valid-google-id-token')->andReturn([
                'sub' => 'google-stable-subject-123',
                'email' => 'google-owner@gmail.com',
                'email_verified' => true,
                'name' => 'Google Owner',
            ]);
        });

        $challenge = $this->postJson('/api/v1/admin/auth/google', [
            'id_token' => 'valid-google-id-token',
        ])->assertOk()->assertJsonPath('mfa_setup_required', false);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'google_id' => 'google-stable-subject-123',
        ]);

        $verified = $this->postJson('/api/v1/admin/auth/mfa/verify', [
            'challenge_id' => $challenge->json('challenge.id'),
            'code' => app(AdminTotp::class)->currentCode($secret),
        ])->assertOk();

        $this->assertSame((string) $user->id, $verified->json('admin.user_id'));
        $this->assertSame('google-owner@gmail.com', $verified->json('admin.email'));
        $this->assertSame(1, User::query()->count());
    }

    public function test_google_does_not_link_a_non_gmail_account_without_verified_workspace_domain(): void
    {
        $user = $this->user('custom-owner@example.test');
        $this->membership($user, 'administrator', ['dashboard.read']);

        $this->mock(GoogleIdTokenVerifier::class, function ($mock): void {
            $mock->shouldReceive('verify')->once()->andReturn([
                'sub' => 'custom-google-subject',
                'email' => 'custom-owner@example.test',
                'email_verified' => true,
            ]);
        });

        $this->postJson('/api/v1/admin/auth/google', [
            'id_token' => 'valid-google-id-token',
        ])->assertUnauthorized();

        $this->assertDatabaseHas('users', ['id' => $user->id, 'google_id' => null]);
    }

    public function test_missing_permission_is_rejected_by_server_even_with_valid_admin_session(): void
    {
        $user = $this->user('limited@example.test');
        $membershipId = $this->membership(
            $user,
            'administrator',
            ['dashboard.read'],
            app(AdminTotp::class)->generateSecret(),
            true,
        );
        $token = $this->issueSession($user, $membershipId);

        $this->withToken($token)->getJson('/api/v1/admin/administrators')->assertForbidden();
    }

    public function test_owner_can_grant_existing_verified_user_a_scoped_membership(): void
    {
        $owner = $this->user('owner@example.test');
        $ownerSecret = app(AdminTotp::class)->generateSecret();
        $ownerMembership = $this->membership($owner, 'owner', [], $ownerSecret, true);
        DB::table('admin_owner_registry')->where('id', 1)->update(['user_id' => $owner->id]);
        $token = $this->issueSession($owner, $ownerMembership);

        $invitee = $this->user('staff@example.test');
        $response = $this->withToken($token)->postJson('/api/v1/admin/administrators', [
            'email' => $invitee->email,
            'permissions' => ['dashboard.read', 'users.read', 'devices.read', 'devices.block', 'devices.restore'],
        ])->assertCreated()
            ->assertJsonPath('data.email', $invitee->email)
            ->assertJsonPath('data.role', 'administrator')
            ->assertJsonPath('data.permissions.2', 'devices.read')
            ->assertJsonPath('data.permissions.3', 'devices.block')
            ->assertJsonPath('data.permissions.4', 'devices.restore');

        $this->assertDatabaseHas('admin_memberships', [
            'user_id' => $invitee->id,
            'role' => 'administrator',
            'status' => 'active',
        ]);
        $this->assertSame(2, User::query()->count());
        $this->assertNotEmpty($response->json('data.id'));
    }

    public function test_bootstrap_owner_only_promotes_an_existing_verified_user_once(): void
    {
        $user = $this->user('bootstrap@example.test');

        $this->artisan('raven23:admin:bootstrap-owner '.$user->email)->assertExitCode(0);
        $this->assertDatabaseHas('admin_memberships', [
            'user_id' => $user->id,
            'role' => 'owner',
            'status' => 'active',
            'mfa_enabled' => false,
        ]);
        $this->assertDatabaseHas('admin_owner_registry', ['id' => 1, 'user_id' => $user->id]);

        $another = $this->user('another@example.test');
        $this->artisan('raven23:admin:bootstrap-owner '.$another->email)->assertExitCode(1);
        $this->assertDatabaseMissing('admin_memberships', ['user_id' => $another->id]);
    }

    public function test_public_admin_registration_route_does_not_exist(): void
    {
        $this->postJson('/api/v1/admin/auth/register', [
            'email' => 'intruder@example.test',
            'password' => 'anything',
        ])->assertNotFound();
    }

    public function test_regular_raven23_session_can_check_admin_access_without_receiving_an_admin_session(): void
    {
        $user = $this->user('membership-check@example.test');
        $token = $user->createToken('raven23-android')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/admin/access')
            ->assertOk()
            ->assertJsonPath('can_access_admin', false);

        $membershipId = $this->membership($user, 'administrator', ['dashboard.read']);

        $this->withToken($token)->getJson('/api/v1/admin/access')
            ->assertOk()
            ->assertJsonPath('can_access_admin', true);

        // Checking eligibility never upgrades the normal Sanctum token or
        // creates the separate ADMIN session used by the ADMIN application.
        $this->assertDatabaseCount('admin_sessions', 0);
        $this->assertDatabaseHas('admin_memberships', [
            'id' => $membershipId,
            'user_id' => $user->id,
            'status' => 'active',
        ]);

        DB::table('admin_memberships')->where('id', $membershipId)->update(['status' => 'revoked']);

        $this->withToken($token)->getJson('/api/v1/admin/access')
            ->assertOk()
            ->assertJsonPath('can_access_admin', false);
        $this->assertDatabaseCount('admin_sessions', 0);
    }

    public function test_owner_admin_access_requires_the_registered_owner_identity(): void
    {
        $owner = $this->user('owner-capability@example.test');
        $this->membership($owner, 'owner');
        $token = $owner->createToken('raven23-android')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/admin/access')
            ->assertOk()
            ->assertJsonPath('can_access_admin', false);

        DB::table('admin_owner_registry')->where('id', 1)->update(['user_id' => $owner->id]);

        $this->withToken($token)->getJson('/api/v1/admin/access')
            ->assertOk()
            ->assertJsonPath('can_access_admin', true);

        $other = $this->user('other-owner@example.test');
        DB::table('admin_owner_registry')->where('id', 1)->update(['user_id' => $other->id]);

        $this->withToken($token)->getJson('/api/v1/admin/access')
            ->assertOk()
            ->assertJsonPath('can_access_admin', false);
        $this->assertDatabaseCount('admin_sessions', 0);
    }

    public function test_admin_access_requires_a_usable_optional_mfa_configuration(): void
    {
        $user = $this->user('mfa-capability@example.test');
        $membershipId = $this->membership(
            $user,
            'administrator',
            ['dashboard.read'],
            null,
            true,
        );
        $token = $user->createToken('raven23-android')->plainTextToken;

        // Enabled MFA without an enrolled secret cannot complete admin login.
        $this->withToken($token)->getJson('/api/v1/admin/access')
            ->assertOk()
            ->assertJsonPath('can_access_admin', false);

        $secret = app(AdminTotp::class)->generateSecret();
        DB::table('admin_memberships')->where('id', $membershipId)->update([
            'mfa_secret' => Crypt::encryptString($secret),
            'mfa_confirmed_at' => now(),
        ]);

        // A properly enrolled factor can proceed through the normal admin MFA challenge.
        $this->withToken($token)->getJson('/api/v1/admin/access')
            ->assertOk()
            ->assertJsonPath('can_access_admin', true);
        $this->assertDatabaseCount('admin_sessions', 0);
    }

    public function test_admin_access_probe_requires_an_authenticated_user_session(): void
    {
        $this->getJson('/api/v1/admin/access')->assertUnauthorized();
    }
}
