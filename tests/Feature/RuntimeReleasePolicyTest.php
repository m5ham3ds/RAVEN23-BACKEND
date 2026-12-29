<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

final class RuntimeReleasePolicyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'cache.default' => 'array']);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
        Carbon::setTestNow(Carbon::parse('2026-12-28T12:00:00Z'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function publishRelease(array $overrides = []): void
    {
        $user = User::query()->forceCreate([
            'name' => 'Release Owner',
            'email' => 'release-owner-'.Str::lower(Str::random(8)).'@example.test',
            'username' => 'release_'.Str::lower(Str::random(8)),
            'password' => Hash::make('Strong-test-password-123!'),
            'provider' => 'email',
            'email_verified_at' => now(),
            'is_verified' => true,
            'is_account_verified' => true,
            'is_guest' => false,
            'profile_id' => 0,
        ]);

        DB::table('admin_releases')->insert(array_merge([
            'platform' => 'android',
            'channel' => 'stable',
            'version' => '5.0.0',
            'build_number' => 500,
            'minimum_supported_build' => 400,
            'grace_period_hours' => 168,
            'download_url' => 'https://downloads.example.test/raven23.apk',
            'release_notes' => 'Security and stability updates',
            'status' => 'published',
            'force_update' => false,
            'published_at' => now()->subHours(24),
            'created_by_user_id' => $user->id,
            'created_at' => now()->subHours(24),
            'updated_at' => now()->subHours(24),
        ], $overrides));
    }

    public function test_public_bootstrap_exposes_published_release_and_stable_etag(): void
    {
        $this->publishRelease();

        $first = $this->getJson('/api/v1/config/bootstrap', [
            'X-RAVEN23-PLATFORM' => 'android',
            'X-RAVEN23-BUILD' => '390',
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.config_source', 'laravel')
            ->assertJsonPath('data.updates.latest_build_number', 500)
            ->assertJsonPath('data.updates.min_build_number', 400)
            ->assertJsonPath('data.updates.forced_update', false)
            ->assertJsonPath('data.updates.app_download_url', 'https://downloads.example.test/raven23.apk');

        $etag = $first->headers->get('ETag');
        $this->assertNotEmpty($etag);

        $this->withHeaders(['If-None-Match' => $etag, 'X-RAVEN23-PLATFORM' => 'android'])
            ->get('/api/v1/config/bootstrap')
            ->assertStatus(304);
    }

    public function test_grace_deadline_changes_optional_update_to_mandatory_without_admin_action(): void
    {
        $this->publishRelease([
            'published_at' => now()->subHours(167),
            'created_at' => now()->subHours(167),
            'updated_at' => now()->subHours(167),
            'grace_period_hours' => 168,
        ]);

        $this->getJson('/api/v1/config/bootstrap')
            ->assertOk()
            ->assertJsonPath('data.updates.forced_update', false);

        Carbon::setTestNow(now()->addHours(2));

        $this->getJson('/api/v1/config/bootstrap')
            ->assertOk()
            ->assertJsonPath('data.updates.forced_update', true)
            ->assertJsonPath('data.updates.min_build_number', 400);

        // The API starts rejecting stale builds automatically at the same
        // computed deadline; the bootstrap remains available to show the APK.
        $this->withHeaders(['X-RAVEN23-BUILD' => '399'])
            ->getJson('/api/v1/billing/plans')
            ->assertStatus(426)
            ->assertJsonPath('code', 'update_required')
            ->assertJsonPath('data.minimum_supported_build', 400);

        $this->withHeaders(['X-RAVEN23-BUILD' => '400'])
            ->getJson('/api/v1/billing/plans')
            ->assertOk();
    }

    public function test_emergency_force_update_is_immediate_and_requires_latest_build(): void
    {
        $this->publishRelease([
            'force_update' => true,
            'minimum_supported_build' => 450,
            'grace_period_hours' => 168,
        ]);

        $this->getJson('/api/v1/config/bootstrap')
            ->assertOk()
            ->assertJsonPath('data.updates.forced_update', true)
            ->assertJsonPath('data.updates.min_build_number', 500);

        $this->withHeaders(['X-RAVEN23-BUILD' => '499'])
            ->getJson('/api/v1/billing/plans')
            ->assertStatus(426);
    }

    public function test_blocked_and_draft_releases_never_become_public_policy(): void
    {
        $this->publishRelease(['status' => 'blocked']);

        $this->getJson('/api/v1/config/bootstrap')
            ->assertOk()
            ->assertJsonPath('data.updates.latest_build_number', 0)
            ->assertJsonPath('data.updates.forced_update', false);
    }

    public function test_android_tv_policy_is_separate_from_android(): void
    {
        $this->publishRelease();
        $this->publishRelease([
            'platform' => 'android_tv',
            'version' => '6.0.0',
            'build_number' => 600,
            'minimum_supported_build' => 550,
        ]);

        $this->getJson('/api/v1/config/bootstrap', ['X-RAVEN23-PLATFORM' => 'android_tv'])
            ->assertOk()
            ->assertJsonPath('data.updates.latest_build_number', 600);
        $this->getJson('/api/v1/config/bootstrap', ['X-RAVEN23-PLATFORM' => 'android'])
            ->assertOk()
            ->assertJsonPath('data.updates.latest_build_number', 500);
    }

    public function test_public_bootstrap_exposes_only_allowlisted_runtime_settings_and_etag_tracks_changes(): void
    {
        $timestamp = now();
        DB::table('admin_runtime_settings')->insert([
            [
                'setting_key' => 'maintenance_mode',
                'setting_value' => json_encode(true, JSON_THROW_ON_ERROR),
                'updated_by_membership_id' => null,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
            [
                'setting_key' => 'maintenance_message',
                'setting_value' => json_encode('Scheduled maintenance', JSON_THROW_ON_ERROR),
                'updated_by_membership_id' => null,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
            [
                'setting_key' => 'tmdb_api_key',
                'setting_value' => json_encode('private-provider-secret', JSON_THROW_ON_ERROR),
                'updated_by_membership_id' => null,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
            [
                'setting_key' => 'laravel_api_url',
                'setting_value' => json_encode('https://internal.example.test/api/v1', JSON_THROW_ON_ERROR),
                'updated_by_membership_id' => null,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
            [
                'setting_key' => 'unknown_private_setting',
                'setting_value' => json_encode('must-not-be-public', JSON_THROW_ON_ERROR),
                'updated_by_membership_id' => null,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
        ]);

        $first = $this->getJson('/api/v1/config/bootstrap')
            ->assertOk()
            ->assertJsonPath('data.runtime_settings.maintenance_mode', true)
            ->assertJsonPath('data.runtime_settings.maintenance_message', 'Scheduled maintenance');

        $publicSettings = $first->json('data.runtime_settings');
        $this->assertSame(['maintenance_mode', 'maintenance_message'], array_keys($publicSettings));
        $this->assertArrayNotHasKey('tmdb_api_key', $first->json('data'));
        $this->assertArrayNotHasKey('laravel_api_url', $first->json('data'));
        $this->assertStringNotContainsString('private-provider-secret', $first->getContent());
        $this->assertStringNotContainsString('must-not-be-public', $first->getContent());

        $firstEtag = $first->headers->get('ETag');
        $this->assertNotEmpty($firstEtag);

        DB::table('admin_runtime_settings')
            ->where('setting_key', 'maintenance_message')
            ->update([
                'setting_value' => json_encode('Maintenance complete', JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);

        $second = $this->getJson('/api/v1/config/bootstrap')
            ->assertOk()
            ->assertJsonPath('data.runtime_settings.maintenance_message', 'Maintenance complete');

        $secondEtag = $second->headers->get('ETag');
        $this->assertNotEmpty($secondEtag);
        $this->assertNotSame($firstEtag, $secondEtag);

        $this->withHeaders(['If-None-Match' => $secondEtag])
            ->get('/api/v1/config/bootstrap')
            ->assertStatus(304);
    }

}
