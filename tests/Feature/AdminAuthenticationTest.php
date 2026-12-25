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

    public function test_same_raven23_password_requires_membership_and_totp_before_admin_session(): void
    {
        $user = $this->user('owner@example.test');
        $this->membership($user, 'owner');
        DB::table('admin_owner_registry')->where('id', 1)->update(['user_id' => $user->id]);

        $challenge = $this->postJson('/api/v1/admin/auth/login', [
            'email' => $user->email,
            'password' => 'same-raven23-password',
        ])->assertOk()
            ->assertJsonPath('mfa_required', true)
            ->assertJsonPath('mfa_setup_required', true);

        $secret = $challenge->json('mfa_setup_secret');
        $this->assertIsString($secret);
        $encryptedSecret = DB::table('admin_memberships')->where('user_id', $user->id)->value('mfa_secret');
        $this->assertNotSame($secret, $encryptedSecret);
        $this->assertSame($secret, Crypt::decryptString($encryptedSecret));

        $verified = $this->postJson('/api/v1/admin/auth/mfa/verify', [
            'challenge_id' => $challenge->json('challenge.id'),
            'code' => app(AdminTotp::class)->currentCode($secret),
        ])->assertOk()->assertJsonPath('admin.email', $user->email);

        $token = $verified->json('token');
        $this->assertIsString($token);
        $this->assertDatabaseHas('admin_memberships', [
            'user_id' => $user->id,
            'mfa_enabled' => true,
        ]);

        $this->withToken($token)->getJson('/api/v1/admin/auth/me')
            ->assertOk()
            ->assertJsonPath('admin.user_id', (string) $user->id);

        $this->postJson('/api/v1/admin/auth/mfa/verify', [
            'challenge_id' => $challenge->json('challenge.id'),
            'code' => app(AdminTotp::class)->currentCode($secret),
        ])->assertStatus(422);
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
            'permissions' => ['dashboard.read', 'users.read'],
        ])->assertCreated()
            ->assertJsonPath('data.email', $invitee->email)
            ->assertJsonPath('data.role', 'administrator');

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
}
