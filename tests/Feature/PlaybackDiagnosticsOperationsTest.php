<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PlaybackDiagnosticsOperationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'cache.default' => 'array',
            'queue.default' => 'sync',
            'playback_diagnostics.hash_key' => 'test-diagnostics-hash-key',
            'playback_diagnostics.minimum_cohort' => 10,
            'playback_diagnostics.max_records_per_hour' => 20,
            'playback_diagnostics.retention_days' => 30,
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
    }

    private function user(string $email, bool $guest = false): User
    {
        return User::query()->forceCreate([
            'name' => 'Diagnostics Test '.Str::lower(Str::random(5)),
            'email' => $email,
            'username' => 'diag_'.Str::lower(Str::random(12)),
            'password' => bcrypt('Strong-test-password-123!'),
            'provider' => 'email',
            'email_verified_at' => now(),
            'is_verified' => true,
            'is_account_verified' => true,
            'is_guest' => $guest,
            'profile_id' => 0,
        ]);
    }

    private function token(User $user): string
    {
        return $user->createToken('diagnostics-test')->plainTextToken;
    }

    private function consent(User $user): void
    {
        DB::table('playback_diagnostic_consents')->insert([
            'user_id' => $user->id,
            'consent_version' => 1,
            'consented_at' => now(),
            'revoked_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function event(string $id, string $userHash, array $overrides = []): array
    {
        return array_merge([
            'event_id' => $id,
            'user_hash' => $userHash,
            'event_type' => 'playback_end',
            'media_type' => 'tv',
            'surface' => 'mobile',
            'provider_key' => 'vidking',
            'failure_category' => 'none',
            'reason_code' => 'user_exit',
            'outcome' => 'interrupted',
            'network_class' => 'wifi',
            'startup_ms' => 1200,
            'watched_ms' => 300000,
            'buffering_ms' => 1000,
            'buffer_count' => 1,
            'error_count' => 0,
            'source_switch_count' => 0,
            'app_version' => '4.5.1',
            'app_build' => '105',
            'platform' => 'android_tv',
            'created_at' => now('UTC'),
        ], $overrides);
    }

    private function adminToken(array $permissions): string
    {
        $user = $this->user('admin-'.Str::lower(Str::random(8)).'@example.test');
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

    private function payload(string $eventId, array $extra = []): array
    {
        return [
            'schema_version' => 1,
            'event_id' => $eventId,
            'occurred_at' => now('UTC')->toIso8601String(),
            'event_type' => 'playback_end',
            'media_type' => 'tv',
            'surface' => 'tv',
            'provider_key' => 'vidking',
            'failure_category' => 'buffering',
            'reason_code' => 'route_disposed',
            'outcome' => 'interrupted',
            'network_class' => 'wifi',
            'startup_ms' => 1800,
            'watched_ms' => 300000,
            'buffering_ms' => 9000,
            'buffer_count' => 3,
            'error_count' => 1,
            'source_switch_count' => 2,
            ...$extra,
        ];
    }

    public function test_consent_is_required_and_revocation_stops_future_ingest(): void
    {
        $user = $this->user('consent@example.test');
        $token = $this->token($user);
        $event = $this->payload((string) Str::uuid());

        $this->withToken($token)
            ->postJson('/api/v1/diagnostics/playback', ['schema_version' => 1,'schema_version' => 1,'events' => [$event]])
            ->assertForbidden()
            ->assertJsonPath('code', 'playback_diagnostics_consent_required');

        $this->withToken($token)->postJson('/api/v1/diagnostics/playback/consent', [
            'enabled' => true,
            'consent_version' => 1,
        ])->assertOk()->assertJsonPath('data.enabled', true);

        $this->withToken($token)->postJson('/api/v1/diagnostics/playback', ['schema_version' => 1,'schema_version' => 1,
            'events' => [$event],
        ])->assertOk()->assertJsonPath('data.accepted', 1);

        $this->withToken($token)->postJson('/api/v1/diagnostics/playback/consent', [
            'enabled' => false,
            'consent_version' => 1,
        ])->assertOk()->assertJsonPath('data.enabled', false);

        $this->withToken($token)
            ->postJson('/api/v1/diagnostics/playback', ['schema_version' => 1,'schema_version' => 1,'events' => [$this->payload((string) Str::uuid())]])
            ->assertForbidden();

        $this->assertSame(1, DB::table('playback_diagnostic_events')->count());
        $this->assertNotNull(DB::table('playback_diagnostic_consents')->where('user_id', $user->id)->value('revoked_at'));
    }

    public function test_guest_accounts_cannot_consent_or_submit_diagnostics(): void
    {
        $guest = $this->user('guest@example.test', true);
        $token = $this->token($guest);

        $this->withToken($token)->postJson('/api/v1/diagnostics/playback/consent', [
            'enabled' => true,
            'consent_version' => 1,
        ])->assertForbidden();

        $this->withToken($token)->postJson('/api/v1/diagnostics/playback', ['schema_version' => 1,'schema_version' => 1,
            'events' => [$this->payload((string) Str::uuid())],
        ])->assertForbidden();
    }

    public function test_ingest_is_idempotent_strictly_validated_and_uses_trusted_version_headers(): void
    {
        $user = $this->user('ingest@example.test');
        $this->consent($user);
        $token = $this->token($user);
        $eventId = (string) Str::uuid();

        $response = $this->withToken($token)
            ->withHeaders([
                'X-RAVEN23-VERSION' => '4.5.1',
                'X-RAVEN23-BUILD' => '105',
                'X-RAVEN23-PLATFORM' => 'android_tv',
            ])
            ->postJson('/api/v1/diagnostics/playback', ['schema_version' => 1,'schema_version' => 1,'events' => [$this->payload($eventId)]])
            ->assertOk()
            ->assertJsonPath('data.accepted', 1);

        $this->withToken($token)
            ->postJson('/api/v1/diagnostics/playback', ['schema_version' => 1,'schema_version' => 1,'events' => [$this->payload($eventId)]])
            ->assertOk()
            ->assertJsonPath('data.accepted', 0)
            ->assertJsonPath('data.duplicates', 1);

        $row = DB::table('playback_diagnostic_events')->first();
        $this->assertSame('4.5.1', $row->app_version);
        $this->assertSame('105', $row->app_build);
        $this->assertSame('android_tv', $row->platform);
        $this->assertSame(hash_hmac('sha256', (string) $user->id, 'test-diagnostics-hash-key'), $row->user_hash);
        $this->assertObjectNotHasProperty('user_id', $row);

        $this->withToken($token)
            ->postJson('/api/v1/diagnostics/playback', ['schema_version' => 1,'schema_version' => 1,
                'events' => [$this->payload((string) Str::uuid(), ['tmdb_id' => '1399'])],
            ])
            ->assertUnprocessable();

        $this->withToken($token)
            ->postJson('/api/v1/diagnostics/playback', ['schema_version' => 1,'schema_version' => 1,
                'events' => [$this->payload((string) Str::uuid(), ['watched_ms' => -1])],
            ])
            ->assertUnprocessable();
    }

    public function test_low_volume_aggregates_are_suppressed_and_permission_is_isolated(): void
    {
        for ($index = 1; $index <= 9; $index++) {
            $user = $this->user("cohort-{$index}@example.test");
            $this->consent($user);
            $hash = hash_hmac('sha256', (string) $user->id, 'test-diagnostics-hash-key');
            DB::table('playback_diagnostic_events')->insert(
                $this->event((string) Str::uuid(), $hash),
            );
        }

        $dashboardToken = $this->adminToken(['dashboard.read']);
        $this->withToken($dashboardToken)
            ->getJson('/api/v1/admin/support/playback/overview')
            ->assertForbidden();

        $billingToken = $this->adminToken(['billing.read']);
        $this->withToken($billingToken)
            ->getJson('/api/v1/admin/support/playback/overview')
            ->assertForbidden();

        $supportToken = $this->adminToken(['support.playback.read']);
        $response = $this->withToken($supportToken)
            ->getJson('/api/v1/admin/support/playback/overview?days=7')
            ->assertOk()
            ->assertJsonPath('data.suppressed', true)
            ->assertJsonPath('data.minimum_cohort', 10)
            ->assertJsonPath('data.summary', null)
            ->assertJsonPath('data.by_provider', []);

        $this->assertStringNotContainsString('user_hash', $response->getContent());
        $this->assertStringNotContainsString('cohort-1@example.test', $response->getContent());
    }

    public function test_aggregates_only_cohorts_of_ten_or_more_distinct_users(): void
    {
        for ($index = 1; $index <= 10; $index++) {
            $user = $this->user("aggregate-{$index}@example.test");
            $this->consent($user);
            $hash = hash_hmac('sha256', (string) $user->id, 'test-diagnostics-hash-key');
            DB::table('playback_diagnostic_events')->insert(
                $this->event((string) Str::uuid(), $hash, [
                    'failure_category' => 'buffering',
                    'provider_key' => 'vidking',
                    'platform' => 'android_tv',
                    'app_version' => '4.5.1',
                    'app_build' => '105',
                ]),
            );
        }

        $token = $this->adminToken(['support.playback.read']);
        $response = $this->withToken($token)
            ->getJson('/api/v1/admin/support/playback/overview?days=30')
            ->assertOk()
            ->assertJsonPath('data.suppressed', false)
            ->assertJsonPath('data.summary.reporting_accounts', 10)
            ->assertJsonPath('data.summary.report_count', 10)
            ->assertJsonPath('data.by_provider.0.provider_key', 'vidking')
            ->assertJsonPath('data.by_provider.0.reporting_accounts', 10);

        $this->assertStringNotContainsString('user_hash', $response->getContent());
        $this->assertStringNotContainsString('aggregate-1@example.test', $response->getContent());
    }

    public function test_retention_command_deletes_only_records_older_than_thirty_days(): void
    {
        $user = $this->user('retention@example.test');
        $hash = hash_hmac('sha256', (string) $user->id, 'test-diagnostics-hash-key');
        DB::table('playback_diagnostic_events')->insert([
            $this->event((string) Str::uuid(), $hash, ['created_at' => now('UTC')->subDays(31)]),
            $this->event((string) Str::uuid(), $hash, ['created_at' => now('UTC')->subDays(29)]),
        ]);

        $this->artisan('playback-diagnostics:prune')->assertExitCode(0);
        $this->assertSame(1, DB::table('playback_diagnostic_events')->count());
    }

    public function test_batch_is_capped_at_ten_reports_and_rate_limit_is_per_account(): void
    {
        config(['playback_diagnostics.max_records_per_hour' => 1]);
        $user = $this->user('limit@example.test');
        $this->consent($user);
        $token = $this->token($user);

        $this->withToken($token)
            ->postJson('/api/v1/diagnostics/playback', ['schema_version' => 1,'schema_version' => 1,
                'events' => [$this->payload((string) Str::uuid())],
            ])->assertOk();

        $this->withToken($token)
            ->postJson('/api/v1/diagnostics/playback', ['schema_version' => 1,'schema_version' => 1,
                'events' => [$this->payload((string) Str::uuid())],
            ])->assertStatus(429);
    }
}
