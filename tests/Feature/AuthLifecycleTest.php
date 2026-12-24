<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\AuthController;
use App\Jobs\DeliverNotificationOutboxJob;
use App\Models\User;
use App\Support\GoogleIdTokenVerifier;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Mockery;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

class AuthLifecycleTest extends TestCase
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
        ]);
        DB::purge('sqlite');

        Schema::connection('sqlite')->create('users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('username', 30)->unique();
            $table->unsignedInteger('profile_id')->default(0);
            $table->text('photo_url')->nullable();
            $table->string('provider', 24)->default('email');
            $table->string('google_id')->nullable()->unique();
            $table->boolean('is_verified')->default(false);
            $table->boolean('is_account_verified')->default(false);
            // Legacy production may already have this field without a default.
            $table->boolean('is_guest')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::connection('sqlite')->create('user_media', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('purpose', 16);
            $table->string('object_key', 512)->unique();
            $table->string('original_name', 180);
            $table->string('mime_type', 127);
            $table->unsignedBigInteger('size_bytes');
            $table->char('checksum_sha256', 64);
            $table->timestamps();
        });

        Schema::connection('sqlite')->create('personal_access_tokens', static function (Blueprint $table): void {
            $table->id();
            $table->morphs('tokenable');
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->string('device_id', 64)->nullable();
            $table->string('device_name', 100)->nullable();
            $table->string('platform', 16)->nullable();
            $table->timestamps();
            $table->index(['tokenable_type', 'tokenable_id', 'device_id']);
        });

        Schema::connection('sqlite')->create('password_reset_tokens', static function (Blueprint $table): void {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::connection('sqlite')->create('email_verification_tokens', static function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->primary();
            $table->char('token_hash', 64);
            $table->timestamp('expires_at')->index();
            $table->timestamp('created_at')->nullable();
        });

        Schema::connection('sqlite')->create('notification_outbox', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('user_id');
            $table->char('idempotency_key', 64)->unique();
            $table->string('notification_type', 40);
            $table->text('encrypted_payload');
            $table->string('status', 16)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('available_at');
            $table->timestamp('last_dispatched_at')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('last_error_type', 190)->nullable();
            $table->timestamps();
            $table->index(['status', 'available_at']);
            $table->index(['status', 'last_dispatched_at']);
        });

        Schema::connection('sqlite')->create('user_profiles', static function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('profile_id')->default(0);
            $table->text('photo_url')->nullable();
            $table->timestamps();
        });

        Schema::connection('sqlite')->create('user_preferences', static function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->string('locale', 16)->nullable();
            $table->string('timezone', 64)->default('UTC');
            $table->unsignedBigInteger('revision')->default(0);
            $table->timestamps();
        });

        Schema::connection('sqlite')->create('user_devices', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('device_id', 64);
            $table->string('device_name', 100)->nullable();
            $table->string('platform', 16)->nullable();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamps();
            $table->unique(['user_id', 'device_id']);
            $table->index(['user_id', 'last_seen_at']);
        });

        // AuthController now checks the account's server-owned wallet before
        // deletion. This minimal auth fixture mirrors the wallet owner schema.
        Schema::connection('sqlite')->create('user_wallets', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->char('currency', 3)->default('USD');
            $table->unsignedBigInteger('balance_cents')->default(0);
            $table->unsignedBigInteger('spendable_cents')->default(0);
            $table->string('status', 16)->default('active');
            $table->boolean('frozen')->default(false);
            $table->unsignedInteger('revision')->default(0);
            $table->timestamps();
        });

        Queue::fake();
    }

    private function notificationToken(int $userId, string $notificationType): string
    {
        $record = DB::table('notification_outbox')
            ->where('user_id', $userId)
            ->where('notification_type', $notificationType)
            ->orderByDesc('created_at')
            ->first();

        $this->assertNotNull($record);
        $payload = json_decode(
            Crypt::decryptString($record->encrypted_payload),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $this->assertIsArray($payload);
        $this->assertArrayHasKey('token', $payload);
        $this->assertDatabaseHas('notification_outbox', [
            'id' => $record->id,
            'status' => 'pending',
        ]);
        Queue::assertPushedOn('mail', DeliverNotificationOutboxJob::class);

        return (string) $payload['token'];
    }

    private function enableTestAuthMail(): void
    {
        config([
            'services.raven23_auth.mail_enabled' => true,
            'services.raven23_auth.action_url' => 'https://raven23.example.test/auth',
            'mail.default' => 'array',
            'security.email_verification_expire_minutes' => 60,
            'auth.passwords.users.expire' => 60,
            'auth.passwords.users.throttle' => 0,
        ]);
    }

    public function test_email_verification_uses_hashed_one_time_tokens_and_rejects_replay(): void
    {
        $this->enableTestAuthMail();

        $registration = $this->postJson('/api/v1/auth/register', $this->registrationData())->assertCreated();
        $user = User::findOrFail($registration->json('user.id'));
        $plainToken = $this->notificationToken((int) $user->id, 'email_verification');

        $this->assertIsString($plainToken);
        $this->assertDatabaseHas('email_verification_tokens', [
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $plainToken),
        ]);
        $this->assertDatabaseMissing('email_verification_tokens', [
            'user_id' => $user->id,
            'token_hash' => $plainToken,
        ]);

        $this->postJson('/api/v1/auth/verify-email', [
            'user_id' => $user->id,
            'token' => $plainToken,
        ])->assertOk()->assertJsonPath('verified', true);

        $this->assertDatabaseHas('users', ['id' => $user->id, 'is_verified' => true]);
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertDatabaseMissing('email_verification_tokens', ['user_id' => $user->id]);

        $this->postJson('/api/v1/auth/verify-email', [
            'user_id' => $user->id,
            'token' => $plainToken,
        ])->assertStatus(422);
    }

    public function test_expired_email_verification_token_is_rejected(): void
    {
        $this->enableTestAuthMail();

        $registration = $this->postJson('/api/v1/auth/register', $this->registrationData())->assertCreated();
        $userId = (int) $registration->json('user.id');
        $user = User::findOrFail($userId);
        $plainToken = $this->notificationToken($userId, 'email_verification');

        DB::table('email_verification_tokens')
            ->where('user_id', $userId)
            ->update(['expires_at' => now()->subMinute()]);

        $this->postJson('/api/v1/auth/verify-email', [
            'user_id' => $userId,
            'token' => $plainToken,
        ])->assertStatus(422);

        $this->assertDatabaseHas('users', ['id' => $userId, 'is_verified' => false]);
    }

    public function test_password_reset_is_non_enumerating_one_time_and_revokes_all_sessions(): void
    {
        $this->enableTestAuthMail();

        $registration = $this->postJson('/api/v1/auth/register', $this->registrationData())->assertCreated();
        $user = User::findOrFail($registration->json('user.id'));
        $oldToken = $registration->json('token');

        $existing = $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'raven-test@example.test',
        ])->assertAccepted()->json();
        $unknown = $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'missing-account@example.test',
        ])->assertAccepted()->json();
        $this->assertSame($existing, $unknown);

        $resetToken = $this->notificationToken((int) $user->id, 'password_reset');

        $stored = DB::table('password_reset_tokens')->where('email', $user->email)->first();
        $this->assertNotNull($stored);
        $this->assertTrue(Hash::check($resetToken, $stored->token));

        Log::spy();
        $resetResponse = $this->postJson('/api/v1/auth/reset-password', [
            'email' => $user->email,
            'token' => $resetToken,
            'password' => 'Raven-New-Password-42!',
            'password_confirmation' => 'Raven-New-Password-42!',
        ]);

        if ($resetResponse->status() !== 200) {
            $failureContext = null;
            Log::shouldHaveReceived('error')->withArgs(function (string $message, array $context) use (&$failureContext): bool {
                if ($message !== 'RAVEN23 API request failed') {
                    return false;
                }

                $failureContext = $context;

                return true;
            });

            $this->fail('Password reset failed with safe diagnostic context: '.json_encode($failureContext, JSON_THROW_ON_ERROR));
        }

        $resetResponse->assertJsonPath('success', true);
        $this->assertTrue(Hash::check('Raven-New-Password-42!', $user->fresh()->password));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);

        Auth::forgetGuards();
        $this->withToken($oldToken)->getJson('/api/v1/user/profile')->assertUnauthorized();

        $this->postJson('/api/v1/auth/reset-password', [
            'email' => $user->email,
            'token' => $resetToken,
            'password' => 'Raven-Another-Password-42!',
            'password_confirmation' => 'Raven-Another-Password-42!',
        ])->assertStatus(422);
    }

    public function test_password_change_requires_the_current_password_and_revokes_every_session(): void
    {
        $registration = $this->postJson('/api/v1/auth/register', $this->registrationData())->assertCreated();
        $secondSession = $this->postJson('/api/v1/auth/login', [
            'email' => 'raven-test@example.test',
            'password' => 'Raven-Test-Password-42!',
        ])->assertOk();

        $user = User::findOrFail($registration->json('user.id'));
        $firstToken = (string) $registration->json('token');
        $secondToken = (string) $secondSession->json('token');

        $this->withToken($firstToken)->postJson('/api/v1/user/change-password', [
            'current_password' => 'not-the-current-password',
            'password' => 'Raven-New-Password-43!',
        ])->assertStatus(422)->assertJsonPath('success', false);

        $this->assertTrue(Hash::check('Raven-Test-Password-42!', $user->fresh()->password));
        $this->assertDatabaseCount('personal_access_tokens', 2);

        $this->withToken($firstToken)->postJson('/api/v1/user/change-password', [
            'current_password' => 'Raven-Test-Password-42!',
            'password' => 'Raven-New-Password-43!',
        ])->assertOk()->assertJsonPath('success', true);

        $this->assertTrue(Hash::check('Raven-New-Password-43!', $user->fresh()->password));
        $this->assertDatabaseCount('personal_access_tokens', 0);

        Auth::forgetGuards();
        $this->withToken($firstToken)->getJson('/api/v1/user/profile')->assertUnauthorized();
        Auth::forgetGuards();
        $this->withToken($secondToken)->getJson('/api/v1/user/profile')->assertUnauthorized();

        $this->postJson('/api/v1/auth/login', [
            'email' => 'raven-test@example.test',
            'password' => 'Raven-Test-Password-42!',
        ])->assertUnauthorized();

        $this->postJson('/api/v1/auth/login', [
            'email' => 'raven-test@example.test',
            'password' => 'Raven-New-Password-43!',
        ])->assertOk();
    }

    public function test_password_reset_expiry_is_enforced_by_the_password_broker(): void
    {
        $this->enableTestAuthMail();
        config(['auth.passwords.users.expire' => 1]);

        $registration = $this->postJson('/api/v1/auth/register', $this->registrationData())->assertCreated();
        $user = User::findOrFail($registration->json('user.id'));
        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertAccepted();

        $resetToken = $this->notificationToken((int) $user->id, 'password_reset');

        DB::table('password_reset_tokens')
            ->where('email', $user->email)
            ->update(['created_at' => now()->subMinutes(2)]);

        $this->postJson('/api/v1/auth/reset-password', [
            'email' => $user->email,
            'token' => $resetToken,
            'password' => 'Raven-New-Password-42!',
            'password_confirmation' => 'Raven-New-Password-42!',
        ])->assertStatus(422);
    }

    public function test_forgot_password_fails_closed_when_mail_is_disabled_or_action_url_is_unsafe(): void
    {
        config([
            'services.raven23_auth.mail_enabled' => false,
            'services.raven23_auth.action_url' => 'https://links.raven23.test/auth',
            'mail.default' => 'array',
        ]);

        $registration = $this->postJson('/api/v1/auth/register', $this->registrationData())->assertCreated();
        $email = (string) $registration->json('user.email');

        $existingDisabled = $this->postJson('/api/v1/auth/forgot-password', [
            'email' => $email,
        ])->assertStatus(503)->json();
        $unknownDisabled = $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'missing-account@example.test',
        ])->assertStatus(503)->json();

        $this->assertSame($existingDisabled, $unknownDisabled);

        config([
            'services.raven23_auth.mail_enabled' => true,
            'services.raven23_auth.action_url' => 'https://user:secret@links.raven23.test/auth',
        ]);

        $existingUnsafe = $this->postJson('/api/v1/auth/forgot-password', [
            'email' => $email,
        ])->assertStatus(503)->json();
        $unknownUnsafe = $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'missing-account@example.test',
        ])->assertStatus(503)->json();

        $this->assertSame($existingUnsafe, $unknownUnsafe);
        $this->assertDatabaseCount('password_reset_tokens', 0);
        $this->assertDatabaseCount('notification_outbox', 0);
        Queue::assertNothingPushed();
    }

    public function test_password_reset_outbox_insert_failure_cleans_the_broker_token_and_logs_safe_context(): void
    {
        $registration = $this->postJson('/api/v1/auth/register', $this->registrationData())->assertCreated();
        $user = User::findOrFail($registration->json('user.id'));
        $email = (string) $user->email;

        $this->enableTestAuthMail();

        DB::unprepared("
            CREATE TRIGGER reject_password_reset_outbox
            BEFORE INSERT ON notification_outbox
            WHEN NEW.notification_type = 'password_reset'
            BEGIN
                SELECT RAISE(ABORT, 'Synthetic notification outbox persistence failure.');
            END;
        ");

        Log::spy();

        $response = $this->postJson('/api/v1/auth/forgot-password', ['email' => $email])
            ->assertAccepted()
            ->assertJsonPath('message', 'If the account exists, a password reset link has been sent.');

        $this->assertSame(202, $response->status());
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $email]);
        $this->assertDatabaseCount('notification_outbox', 0);
        Queue::assertNothingPushed();

        Log::shouldHaveReceived('warning')->once()->withArgs(static function (string $message, array $context): bool {
            return $message === 'RAVEN23 password reset delivery failed'
                && array_key_exists('request_id', $context)
                && is_string($context['exception_type'] ?? null)
                && str_contains($context['exception_type'], 'QueryException')
                && ! array_key_exists('email', $context)
                && ! array_key_exists('token', $context);
        });
    }

    public function test_device_listing_and_revocation_are_scoped_to_the_authenticated_account(): void
    {
        $first = $this->postJson('/api/v1/auth/register', $this->registrationData([
            'device_id' => '11111111-1111-4111-8111-111111111111',
            'device_name' => 'Owner phone',
            'platform' => 'android',
        ]))->assertCreated();

        $second = $this->postJson('/api/v1/auth/login', [
            'email' => 'raven-test@example.test',
            'password' => 'Raven-Test-Password-42!',
            'device_id' => '22222222-2222-4222-8222-222222222222',
            'device_name' => 'Owner tablet',
            'platform' => 'android',
        ])->assertOk();

        $other = $this->postJson('/api/v1/auth/register', $this->registrationData([
            'email' => 'other-device-owner@example.test',
            'username' => 'other_device_owner',
        ]))->assertCreated();

        $ownerToken = $second->json('token');
        $otherToken = $other->json('token');
        $otherAccessToken = PersonalAccessToken::findToken($otherToken);
        $this->assertNotNull($otherAccessToken);

        $listing = $this->withToken($ownerToken)->getJson('/api/v1/user/devices')
            ->assertOk()
            ->assertJsonCount(2, 'devices');

        $ownerDeviceToRevoke = collect($listing->json('devices'))->firstWhere('current', false);
        $this->assertIsArray($ownerDeviceToRevoke);

        $this->withToken($ownerToken)->deleteJson('/api/v1/user/devices/'.$otherAccessToken->getKey())
            ->assertNotFound();
        $this->assertNotNull(PersonalAccessToken::findToken($otherToken));

        $this->withToken($ownerToken)->deleteJson('/api/v1/user/devices/'.$ownerDeviceToRevoke['id'])->assertOk();
        $this->withToken($ownerToken)->getJson('/api/v1/user/devices')->assertOk()->assertJsonCount(1, 'devices');

        $this->withToken($ownerToken)->deleteJson('/api/v1/user/devices')
            ->assertOk()->assertJsonPath('revoked_count', 1);
        Auth::forgetGuards();
        $this->withToken($ownerToken)->getJson('/api/v1/user/profile')->assertUnauthorized();
        $this->withToken($otherToken)->getJson('/api/v1/user/profile')->assertOk();
    }

    public function test_email_change_fails_closed_when_verification_delivery_is_disabled(): void
    {
        $registration = $this->postJson('/api/v1/auth/register', $this->registrationData())->assertCreated();
        $userId = (int) $registration->json('user.id');

        DB::table('password_reset_tokens')->insert([
            'email' => 'raven-test@example.test',
            'token' => Hash::make('still-valid-recovery-token'),
            'created_at' => now(),
        ]);

        $this->withToken($registration->json('token'))
            ->postJson('/api/v1/user/change-email', [
                'current_password' => 'Raven-Test-Password-42!',
                'email' => 'raven-new-email@example.test',
            ])
            ->assertStatus(503)
            ->assertJsonPath('success', false);

        $this->assertDatabaseHas('users', [
            'id' => $userId,
            'email' => 'raven-test@example.test',
        ]);
        $this->assertDatabaseMissing('users', ['email' => 'raven-new-email@example.test']);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => 'raven-test@example.test']);
        $this->assertDatabaseMissing('email_verification_tokens', ['user_id' => $userId]);
    }

    public function test_email_change_revokes_old_recovery_tokens_and_reissues_verification(): void
    {
        $this->enableTestAuthMail();

        $registration = $this->postJson('/api/v1/auth/register', $this->registrationData())->assertCreated();
        $user = User::findOrFail($registration->json('user.id'));

        $this->assertDatabaseHas('email_verification_tokens', ['user_id' => $user->id]);
        DB::table('password_reset_tokens')->insert([
            'email' => $user->email,
            'token' => Hash::make('old-password-reset-token'),
            'created_at' => now(),
        ]);

        $this->withToken($registration->json('token'))
            ->postJson('/api/v1/user/change-email', [
                'current_password' => 'Raven-Test-Password-42!',
                'email' => 'raven-new-email@example.test',
            ])
            ->assertOk()
            ->assertJsonPath('user.email', 'raven-new-email@example.test')
            ->assertJsonPath('email_verification_required', true);

        $updatedUser = User::findOrFail($user->id);
        $this->assertNull($updatedUser->email_verified_at);
        $this->assertFalse($updatedUser->is_verified);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->assertDatabaseHas('email_verification_tokens', ['user_id' => $user->id]);

        $this->assertIsString($this->notificationToken((int) $updatedUser->id, 'email_verification'));
    }

    private function registrationData(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Raven Test User',
            'email' => 'raven-test@example.test',
            'username' => 'raven_test_user',
            'password' => 'Raven-Test-Password-42!',
        ], $overrides);
    }

    private function googleClaims(array $overrides = []): array
    {
        return array_merge([
            'sub' => 'google-subject-123456789',
            'email' => 'google-test@example.test',
            'email_verified' => true,
            'name' => 'Google Test User',
        ], $overrides);
    }

    private function useGoogleClaims(array $claims): void
    {
        $fake = Mockery::mock(GoogleIdTokenVerifier::class);
        $fake->shouldReceive('verify')->zeroOrMoreTimes()->andReturn($claims);

        $this->app->instance(GoogleIdTokenVerifier::class, $fake);
    }

    private function useGoogleVerifierFailure(): void
    {
        $fake = Mockery::mock(GoogleIdTokenVerifier::class);
        $fake->shouldReceive('verify')
            ->once()
            ->andThrow(new RuntimeException('Synthetic Google certificate fetch unavailable.'));

        $this->app->instance(GoogleIdTokenVerifier::class, $fake);
    }

    public function test_auth_mail_fails_closed_when_disabled_or_action_url_is_unsafe(): void
    {
        config([
            'services.raven23_auth.mail_enabled' => false,
            'services.raven23_auth.action_url' => 'https://links.raven23.test/auth',
            'mail.default' => 'array',
        ]);

        $this->postJson('/api/v1/auth/register', $this->registrationData([
            'email' => 'mail-disabled@example.test',
            'username' => 'mail_disabled',
        ]))->assertCreated()
            ->assertJsonPath('email_verification_required', true)
            ->assertJsonPath('verification_email_sent', false);

        $authController = app(AuthController::class);
        $actionUrlValidator = new ReflectionMethod($authController, 'authMailReady');
        $actionUrlValidator->setAccessible(true);

        $unsafeUrls = [
            'http://links.raven23.test/auth',
            'https:/links.raven23.test/auth',
            'https://user:secret@links.raven23.test/auth',
            'https://links.raven23.test/auth#fragment',
            'javascript://links.raven23.test/auth',
            'raven23:/auth/action',
        ];

        foreach ($unsafeUrls as $actionUrl) {
            config([
                'services.raven23_auth.mail_enabled' => true,
                'services.raven23_auth.action_url' => $actionUrl,
            ]);

            $this->assertFalse($actionUrlValidator->invoke($authController), 'Unsafe action URL must fail closed: '.$actionUrl);
        }

        config([
            'services.raven23_auth.mail_enabled' => true,
            'services.raven23_auth.action_url' => 'https://user:secret@links.raven23.test/auth',
        ]);

        $this->postJson('/api/v1/auth/register', $this->registrationData([
            'email' => 'mail-unsafe-end-to-end@example.test',
            'username' => 'mail_unsafe_e2e',
        ]))->assertCreated()
            ->assertJsonPath('verification_email_sent', false);

        $this->assertDatabaseCount('notification_outbox', 0);
        $this->assertDatabaseCount('email_verification_tokens', 0);
        Queue::assertNothingPushed();
    }

    public function test_auth_mail_accepts_a_well_formed_raven23_deep_link(): void
    {
        config([
            'services.raven23_auth.mail_enabled' => true,
            'services.raven23_auth.action_url' => 'raven23://auth/action?source=mobile',
            'mail.default' => 'array',
        ]);

        $registration = $this->postJson('/api/v1/auth/register', $this->registrationData())
            ->assertCreated()
            ->assertJsonPath('verification_email_sent', true);

        $this->assertDatabaseCount('notification_outbox', 1);
        $this->assertDatabaseCount('email_verification_tokens', 1);
        $this->assertSame('pending', DB::table('notification_outbox')->value('status'));
        Queue::assertPushedOn('mail', DeliverNotificationOutboxJob::class);
        $this->assertNotEmpty($registration->json('token'));
    }

    public function test_google_verification_dependency_failure_is_retryable_and_issues_no_session(): void
    {
        $this->useGoogleVerifierFailure();
        Log::spy();

        $this->postJson('/api/v1/auth/google', [
            'id_token' => 'synthetic-google-id-token-123456789',
        ])->assertStatus(503)
            ->assertHeader('Retry-After', '30')
            ->assertJsonPath('success', false);

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context): bool {
            return $message === 'RAVEN23 Google identity verification unavailable'
                && array_key_exists('request_id', $context)
                && ($context['exception_type'] ?? null) === RuntimeException::class
                && ! array_key_exists('id_token', $context)
                && ! array_key_exists('email', $context);
        });
    }

    public function test_google_account_with_matching_email_but_different_subject_returns_conflict_without_session(): void
    {
        $registration = $this->postJson('/api/v1/auth/register', $this->registrationData())->assertCreated();
        $userId = (int) $registration->json('user.id');
        $existing = User::findOrFail($userId);
        $existing->forceFill([
            'provider' => 'google',
            'google_id' => 'previous-google-subject',
            'is_verified' => true,
            'email_verified_at' => now(),
        ])->save();
        $tokenCountBefore = DB::table('personal_access_tokens')->count();

        $this->useGoogleClaims($this->googleClaims([
            'sub' => 'different-google-subject',
            'email' => 'raven-test@example.test',
        ]));

        $this->postJson('/api/v1/auth/google', [
            'id_token' => 'synthetic-google-id-token-123456789',
        ])->assertStatus(409)
            ->assertJsonPath('code', 'google_identity_conflict');

        $this->assertDatabaseHas('users', [
            'id' => $userId,
            'google_id' => 'previous-google-subject',
            'email' => 'raven-test@example.test',
        ]);
        $this->assertSame($tokenCountBefore, DB::table('personal_access_tokens')->count());
    }

    public function test_google_uses_verified_token_claims_and_ignores_client_supplied_identity_fields(): void
    {
        $this->useGoogleClaims($this->googleClaims([
            'sub' => 'verified-google-subject',
            'email' => 'verified-google@example.test',
            'email_verified' => true,
        ]));

        $response = $this->postJson('/api/v1/auth/google', [
            'id_token' => 'synthetic-google-id-token-123456789',
            'sub' => 'attacker-controlled-subject',
            'email' => 'attacker@example.test',
            'email_verified' => false,
            'google_id' => 'attacker-controlled-google-id',
        ])->assertOk();

        $this->assertDatabaseHas('users', [
            'id' => $response->json('user.id'),
            'google_id' => 'verified-google-subject',
            'email' => 'verified-google@example.test',
            'provider' => 'google',
        ]);
        $this->assertDatabaseMissing('users', ['email' => 'attacker@example.test']);
    }

    public function test_registration_rate_limit_rejects_requests_after_five_attempts(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $response = $this->postJson('/api/v1/auth/register', $this->registrationData([
                'email' => "raven-rate-{$attempt}@example.test",
                'username' => "raven_rate_{$attempt}",
            ]));
            $response->assertCreated();
        }

        $this->postJson('/api/v1/auth/register', $this->registrationData([
            'email' => 'raven-rate-limit@example.test',
            'username' => 'raven_rate_limit',
        ]))->assertStatus(429);
    }

    public function test_login_rate_limit_is_applied_to_an_hmac_identity_bucket(): void
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->postJson('/api/v1/auth/login', [
                'email' => 'same-identity@example.test',
                'password' => 'incorrect-password',
            ])->assertUnauthorized();
        }

        $this->postJson('/api/v1/auth/login', [
            'email' => 'same-identity@example.test',
            'password' => 'incorrect-password',
        ])->assertStatus(429);

        // A different identity is still allowed under the per-IP threshold.
        $this->postJson('/api/v1/auth/login', [
            'email' => 'different-identity@example.test',
            'password' => 'incorrect-password',
        ])->assertUnauthorized();
    }

    public function test_email_registration_persists_user_and_password_login_returns_same_account(): void
    {
        $registration = $this->postJson('/api/v1/auth/register', $this->registrationData())
            ->assertCreated()
            ->assertJsonPath('success', true);

        $userId = $registration->json('user.id');
        $registrationToken = $registration->json('token');
        $this->assertIsInt($userId);
        $this->assertNotEmpty($registrationToken);
        $this->assertDatabaseHas('users', [
            'id' => $userId,
            'email' => 'raven-test@example.test',
            'provider' => 'email',
            'is_guest' => false,
        ]);
        $this->assertTrue(Hash::check(
            'Raven-Test-Password-42!',
            User::findOrFail($userId)->password,
        ));

        $this->withToken($registrationToken)
            ->getJson('/api/v1/user/profile')
            ->assertOk()
            ->assertJsonPath('user.id', $userId);

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => ' RAVEN-TEST@example.test ',
            'password' => 'Raven-Test-Password-42!',
        ])->assertOk()->assertJsonPath('success', true);

        $this->assertSame($userId, $login->json('user.id'));
        $this->postJson('/api/v1/auth/login', [
            'email' => 'raven-test@example.test',
            'password' => 'wrong-password',
        ])->assertUnauthorized();
    }

    public function test_registration_upgrades_the_owned_guest_row_and_revokes_guest_token(): void
    {
        $guest = $this->postJson('/api/v1/auth/guest')->assertOk();
        $guestId = $guest->json('user.id');
        $guestToken = $guest->json('token');

        $registration = $this->postJson('/api/v1/auth/register', $this->registrationData([
            'guest_token' => $guestToken,
        ]))->assertCreated();

        $this->assertSame($guestId, $registration->json('user.id'));
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('users', [
            'id' => $guestId,
            'email' => 'raven-test@example.test',
            'provider' => 'email',
            'is_guest' => false,
        ]);

        $this->withToken($guestToken)->getJson('/api/v1/user/profile')->assertUnauthorized();
        $this->withToken($registration->json('token'))
            ->getJson('/api/v1/user/profile')
            ->assertOk()
            ->assertJsonPath('user.id', $guestId);
    }

    public function test_login_consumes_a_guest_account_after_credentials_are_verified(): void
    {
        $registered = $this->postJson('/api/v1/auth/register', $this->registrationData())->assertCreated();
        $guest = $this->postJson('/api/v1/auth/guest')->assertOk();
        $guestId = $guest->json('user.id');
        $guestToken = $guest->json('token');

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => 'raven-test@example.test',
            'password' => 'Raven-Test-Password-42!',
            'guest_token' => $guestToken,
        ])->assertOk();

        $this->assertSame($registered->json('user.id'), $login->json('user.id'));
        $this->assertDatabaseMissing('users', ['id' => $guestId]);
        $this->withToken($guestToken)->getJson('/api/v1/user/profile')->assertUnauthorized();
    }

    public function test_login_refuses_to_consume_a_guest_account_that_still_owns_private_media(): void
    {
        $this->postJson('/api/v1/auth/register', $this->registrationData())->assertCreated();
        $guest = $this->postJson('/api/v1/auth/guest')->assertOk();
        $guestId = (int) $guest->json('user.id');
        $guestToken = (string) $guest->json('token');
        $mediaId = (string) Str::uuid();

        DB::table('user_media')->insert([
            'id' => $mediaId,
            'user_id' => $guestId,
            'purpose' => 'attachment',
            'object_key' => sprintf('users/%d/media/%s.txt', $guestId, $mediaId),
            'original_name' => 'guest-private.txt',
            'mime_type' => 'text/plain',
            'size_bytes' => 13,
            'checksum_sha256' => hash('sha256', 'guest-private'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'raven-test@example.test',
            'password' => 'Raven-Test-Password-42!',
            'guest_token' => $guestToken,
        ])->assertStatus(409)
            ->assertJsonPath('code', 'guest_media_requires_reconciliation');

        $this->assertDatabaseHas('users', ['id' => $guestId, 'is_guest' => true]);
        $this->assertDatabaseHas('user_media', ['id' => $mediaId, 'user_id' => $guestId]);
        $this->withToken($guestToken)
            ->getJson('/api/v1/user/profile')
            ->assertOk()
            ->assertJsonPath('user.id', $guestId);
    }

    public function test_google_creates_a_verified_account_and_reuses_it_on_next_login(): void
    {
        $this->useGoogleClaims($this->googleClaims());
        $first = $this->postJson('/api/v1/auth/google', [
            'id_token' => 'synthetic-google-id-token-123456789',
        ])->assertOk()->assertJsonPath('success', true);

        $userId = $first->json('user.id');
        $this->assertDatabaseHas('users', [
            'id' => $userId,
            'email' => 'google-test@example.test',
            'google_id' => 'google-subject-123456789',
            'provider' => 'google',
            'is_verified' => true,
        ]);

        $second = $this->postJson('/api/v1/auth/google', [
            'id_token' => 'synthetic-google-id-token-123456789',
        ])->assertOk();

        $this->assertSame($userId, $second->json('user.id'));
        $this->assertDatabaseCount('users', 1);
    }

    public function test_google_links_an_existing_gmail_password_account_and_both_methods_reuse_it(): void
    {
        $registration = $this->postJson('/api/v1/auth/register', $this->registrationData([
            'email' => 'raven-link@gmail.com',
            'username' => 'raven_link',
        ]))->assertCreated();

        $userId = (int) $registration->json('user.id');
        $original = User::findOrFail($userId);
        $originalPasswordHash = $original->password;
        $originalName = $original->name;

        $this->useGoogleClaims($this->googleClaims([
            'sub' => 'raven-link-google-subject',
            'email' => 'raven-link@gmail.com',
            'email_verified' => true,
            'name' => 'Different Google Display Name',
        ]));

        $googleLogin = $this->postJson('/api/v1/auth/google', [
            'id_token' => 'synthetic-google-id-token-123456789',
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('user.id', $userId);

        $linked = User::findOrFail($userId);
        $this->assertSame('raven-link-google-subject', $linked->google_id);
        $this->assertSame('raven-link@gmail.com', $linked->email);
        $this->assertSame('email', $linked->provider);
        $this->assertSame($originalName, $linked->name);
        $this->assertSame($originalPasswordHash, $linked->password);
        $this->assertNotNull($linked->email_verified_at);
        $this->assertTrue($linked->is_verified);
        $this->assertFalse($linked->is_account_verified);
        $this->assertTrue(Hash::check('Raven-Test-Password-42!', $linked->password));
        $this->assertNotEmpty($googleLogin->json('token'));
        $this->assertDatabaseCount('users', 1);

        $passwordLogin = $this->postJson('/api/v1/auth/login', [
            'email' => 'RAVEN-LINK@gmail.com',
            'password' => 'Raven-Test-Password-42!',
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('user.id', $userId);

        $this->assertNotEmpty($passwordLogin->json('token'));

        $secondGoogleLogin = $this->postJson('/api/v1/auth/google', [
            'id_token' => 'synthetic-google-id-token-123456789',
        ])->assertOk()
            ->assertJsonPath('user.id', $userId);

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('users', [
            'id' => $userId,
            'google_id' => 'raven-link-google-subject',
            'provider' => 'email',
        ]);
    }

    public function test_google_links_an_existing_password_account_for_a_verified_workspace_identity(): void
    {
        $registration = $this->postJson('/api/v1/auth/register', $this->registrationData([
            'email' => 'workspace-link@example.test',
            'username' => 'workspace_link',
        ]))->assertCreated();
        $userId = (int) $registration->json('user.id');

        $this->useGoogleClaims($this->googleClaims([
            'sub' => 'workspace-google-subject',
            'email' => 'workspace-link@example.test',
            'email_verified' => true,
            'hd' => 'example.test',
        ]));

        $this->postJson('/api/v1/auth/google', [
            'id_token' => 'synthetic-google-id-token-123456789',
        ])->assertOk()->assertJsonPath('user.id', $userId);

        $this->assertDatabaseHas('users', [
            'id' => $userId,
            'google_id' => 'workspace-google-subject',
            'provider' => 'email',
        ]);
        $this->postJson('/api/v1/auth/login', [
            'email' => 'workspace-link@example.test',
            'password' => 'Raven-Test-Password-42!',
        ])->assertOk()->assertJsonPath('user.id', $userId);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_google_does_not_auto_link_a_non_gmail_password_account_without_workspace_authority(): void
    {
        $registration = $this->postJson('/api/v1/auth/register', $this->registrationData())->assertCreated();
        $userId = (int) $registration->json('user.id');
        $original = User::findOrFail($userId);
        $originalPasswordHash = $original->password;

        $this->useGoogleClaims($this->googleClaims([
            'email' => 'raven-test@example.test',
            'email_verified' => true,
        ]));

        $this->postJson('/api/v1/auth/google', [
            'id_token' => 'synthetic-google-id-token-123456789',
        ])->assertStatus(409)
            ->assertJsonPath('code', 'email_password_account_exists');

        $unchanged = User::findOrFail($userId);
        $this->assertNull($unchanged->google_id);
        $this->assertSame('email', $unchanged->provider);
        $this->assertSame($originalPasswordHash, $unchanged->password);
        $this->assertFalse($unchanged->is_verified);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_google_linking_refuses_to_discard_a_guest_that_still_owns_private_media(): void
    {
        $target = $this->postJson('/api/v1/auth/register', $this->registrationData([
            'email' => 'google-test@example.test',
            'username' => 'google_target',
        ]))->assertCreated();
        $targetUser = User::findOrFail($target->json('user.id'));
        $targetUser->forceFill([
            'provider' => 'google',
            'google_id' => 'google-subject-123456789',
            'is_verified' => true,
            'email_verified_at' => now(),
        ])->save();

        $guest = $this->postJson('/api/v1/auth/guest')->assertOk();
        $guestId = (int) $guest->json('user.id');
        $guestToken = (string) $guest->json('token');
        $mediaId = (string) Str::uuid();

        DB::table('user_media')->insert([
            'id' => $mediaId,
            'user_id' => $guestId,
            'purpose' => 'attachment',
            'object_key' => sprintf('users/%d/media/%s.txt', $guestId, $mediaId),
            'original_name' => 'guest-private.txt',
            'mime_type' => 'text/plain',
            'size_bytes' => 13,
            'checksum_sha256' => hash('sha256', 'guest-private'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->useGoogleClaims($this->googleClaims());
        $this->postJson('/api/v1/auth/google', [
            'id_token' => 'synthetic-google-id-token-123456789',
            'guest_token' => $guestToken,
        ])->assertStatus(409)
            ->assertJsonPath('code', 'guest_media_requires_reconciliation');

        $this->assertDatabaseHas('users', ['id' => $guestId, 'is_guest' => true]);
        $this->assertDatabaseHas('users', ['id' => $targetUser->getKey(), 'google_id' => 'google-subject-123456789']);
        $this->assertDatabaseHas('user_media', ['id' => $mediaId, 'user_id' => $guestId]);
    }

    public function test_unverified_google_email_is_rejected_without_creating_an_account(): void
    {
        $this->useGoogleClaims($this->googleClaims(['email_verified' => false]));

        $this->postJson('/api/v1/auth/google', [
            'id_token' => 'synthetic-google-id-token-123456789',
        ])->assertUnauthorized();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_guest_can_be_upgraded_to_google_without_creating_a_second_user(): void
    {
        $guest = $this->postJson('/api/v1/auth/guest')->assertOk();
        $guestId = $guest->json('user.id');
        $guestToken = $guest->json('token');
        $this->useGoogleClaims($this->googleClaims());

        $google = $this->postJson('/api/v1/auth/google', [
            'id_token' => 'synthetic-google-id-token-123456789',
            'guest_token' => $guestToken,
        ])->assertOk();

        $this->assertSame($guestId, $google->json('user.id'));
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('users', [
            'id' => $guestId,
            'provider' => 'google',
            'google_id' => 'google-subject-123456789',
            'is_guest' => false,
        ]);
        $this->withToken($guestToken)->getJson('/api/v1/user/profile')->assertUnauthorized();
    }

    public function test_same_device_sign_in_replaces_the_previous_install_token(): void
    {
        $deviceId = '11111111-1111-4111-8111-111111111111';
        $first = $this->postJson('/api/v1/auth/register', $this->registrationData([
            'device_id' => $deviceId,
            'device_name' => 'Raven test device',
            'platform' => 'android',
        ]))->assertCreated();

        $second = $this->postJson('/api/v1/auth/login', [
            'email' => 'raven-test@example.test',
            'password' => 'Raven-Test-Password-42!',
            'device_id' => $deviceId,
            'device_name' => 'Raven test device',
            'platform' => 'android',
        ])->assertOk();

        $this->withToken($first->json('token'))
            ->getJson('/api/v1/user/profile')
            ->assertUnauthorized();
        $this->withToken($second->json('token'))
            ->getJson('/api/v1/user/profile')
            ->assertOk();

        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->assertDatabaseHas('personal_access_tokens', [
            'device_id' => $deviceId,
            'device_name' => 'Raven test device',
            'platform' => 'android',
        ]);
    }

    public function test_profile_update_cannot_mass_assign_provider_or_verification_fields(): void
    {
        $registration = $this->postJson('/api/v1/auth/register', $this->registrationData())
            ->assertCreated();

        $userId = $registration->json('user.id');
        $token = $registration->json('token');

        $this->withToken($token)
            ->putJson('/api/v1/user/profile', [
                'name' => 'Updated Raven User',
                'provider' => 'google',
                'google_id' => 'attacker-controlled-google-subject',
                'is_guest' => true,
                'is_verified' => true,
                'is_account_verified' => true,
                'email' => 'attacker@example.test',
                'password' => 'Attacker-Password-42!',
            ])
            ->assertOk()
            ->assertJsonPath('user.name', 'Updated Raven User');

        $this->assertDatabaseHas('users', [
            'id' => $userId,
            'name' => 'Updated Raven User',
            'email' => 'raven-test@example.test',
            'provider' => 'email',
            'is_guest' => false,
            'is_verified' => false,
            'is_account_verified' => false,
        ]);

        $this->assertDatabaseMissing('users', [
            'id' => $userId,
            'google_id' => 'attacker-controlled-google-subject',
        ]);
    }

    public function test_device_token_replacement_cannot_revoke_another_users_token(): void
    {
        $owner = $this->postJson('/api/v1/auth/register', $this->registrationData([
            'email' => 'device-owner@example.test',
            'username' => 'device_owner',
        ]))->assertCreated();

        $other = $this->postJson('/api/v1/auth/register', $this->registrationData([
            'email' => 'other-owner@example.test',
            'username' => 'other_owner',
        ]))->assertCreated();

        $otherToken = $other->json('token');
        $otherAccessToken = PersonalAccessToken::findToken($otherToken);
        $this->assertNotNull($otherAccessToken);

        $ownerLogin = $this->postJson('/api/v1/auth/login', [
            'email' => 'device-owner@example.test',
            'password' => 'Raven-Test-Password-42!',
            'replace_device_id' => $otherAccessToken->getKey(),
        ])->assertOk();

        $this->assertNotEmpty($ownerLogin->json('token'));
        $this->assertNotNull(PersonalAccessToken::findToken($otherToken));
        $this->assertDatabaseHas('personal_access_tokens', [
            'id' => $otherAccessToken->getKey(),
            'tokenable_id' => $other->json('user.id'),
        ]);
    }

    public function test_logout_invalidates_the_exact_token_that_was_signed_out(): void
    {
        $registration = $this->postJson('/api/v1/auth/register', $this->registrationData())->assertCreated();
        $token = $registration->json('token');

        $this->withToken($token)
            ->postJson('/api/v1/auth/logout')
            ->assertOk()
            ->assertJsonPath('success', true);

        // The API smoke workflow makes a new HTTP request against the live
        // PHP worker and checks 401. In this in-process Laravel test harness,
        // assert the exact Sanctum lookup used by bearer authentication.
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertNull(PersonalAccessToken::findToken($token));
    }

    public function test_account_deletion_revokes_every_token_before_removing_the_user(): void
    {
        $first = $this->postJson('/api/v1/auth/register', $this->registrationData())->assertCreated();
        $second = $this->postJson('/api/v1/auth/login', [
            'email' => 'raven-test@example.test',
            'password' => 'Raven-Test-Password-42!',
        ])->assertOk();

        $firstToken = $first->json('token');
        $secondToken = $second->json('token');
        $userId = $first->json('user.id');

        DB::table('email_verification_tokens')->insert([
            'user_id' => $userId,
            'token_hash' => hash('sha256', 'pending-verification-token'),
            'expires_at' => now()->addHour(),
            'created_at' => now(),
        ]);
        DB::table('password_reset_tokens')->insert([
            'email' => 'raven-test@example.test',
            'token' => Hash::make('pending-password-reset-token'),
            'created_at' => now(),
        ]);

        $this->withToken($firstToken)->deleteJson('/api/v1/user/account')->assertOk();
        $this->assertDatabaseMissing('users', ['id' => $userId]);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertNull(PersonalAccessToken::findToken($firstToken));
        $this->assertNull(PersonalAccessToken::findToken($secondToken));
        $this->assertDatabaseMissing('email_verification_tokens', ['user_id' => $userId]);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'raven-test@example.test']);
    }
}
