<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AdminAppConfigPublicationTest extends TestCase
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

        $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
    }

    private function user(): User
    {
        return User::query()->forceCreate([
            'name' => 'Config Publisher',
            'email' => 'config-'.Str::lower(Str::random(10)).'@example.test',
            'username' => 'config_'.Str::lower(Str::random(10)),
            'password' => Hash::make('Strong-test-password-123!'),
            'provider' => 'email',
            'email_verified_at' => now(),
            'is_verified' => true,
            'is_account_verified' => true,
            'is_guest' => false,
            'profile_id' => 0,
        ]);
    }

    private function adminToken(array $permissions): string
    {
        $user = $this->user();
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

    private function payload(bool $enableStream, string $logo = ''): array
    {
        return [
            'features' => [
                'enable_stream' => $enableStream,
                'enable_download' => true,
                'enable_live_tv' => true,
                'enable_ott' => true,
            ],
            'branding' => [
                'app_logo_url' => $logo,
                'cinemax_logo' => 'default',
            ],
            'network' => [
                'flixquest_api_instances' => ['https://api.example.test'],
                'flixquest_api_url_v2' => 'https://api.example.test/v2',
                'tmdb_proxy' => '',
            ],
            'ads' => [
                'banner_ad_network' => 'adsterra',
                'hosted_banner_mode' => 'stack',
                'unity_game_id_android' => '5445375',
                'unity_banner_placement_id' => 'Banner_Android',
                'unity_test_mode' => false,
            ],
            'banners' => [],
            'occasional_theme' => [
                'schema_version' => 2,
                'enabled' => false,
                'allow_user_selection' => false,
                'effects_enabled' => true,
                'allow_user_effects_toggle' => false,
                'default_theme_id' => '',
                'active_theme_id' => '',
                'themes' => [],
            ],
        ];
    }

    public function test_config_write_cannot_publish_app_snapshots(): void
    {
        $token = $this->adminToken(['config.write']);

        $this->withToken($token)
            ->postJson('/api/v1/admin/app-config/drafts', [
                'schema_version' => 1,
                'payload' => $this->payload(false),
            ])
            ->assertForbidden();

        $this->withToken($token)
            ->putJson('/api/v1/admin/runtime-config', [
                'maintenance_mode' => true,
                'maintenance_message' => 'Maintenance window',
            ])
            ->assertOk();

        $this->assertDatabaseCount('admin_app_config_revisions', 0);
    }

    public function test_config_publisher_can_publish_a_valid_snapshot_and_bootstrap_etag_tracks_it(): void
    {
        $token = $this->adminToken(['config.read', 'config.publish']);
        $before = $this->getJson('/api/v1/config/bootstrap')->assertOk();
        $beforeEtag = $before->headers->get('ETag');

        $draft = $this->withToken($token)
            ->postJson('/api/v1/admin/app-config/drafts', [
                'schema_version' => 1,
                'payload' => $this->payload(false, 'https://assets.example.test/raven23.png'),
            ])
            ->assertCreated()
            ->json('data.revision');
        $revisionId = $draft['id'];

        $this->withToken($token)
            ->postJson('/api/v1/admin/app-config/drafts/'.$revisionId.'/publish')
            ->assertOk()
            ->assertJsonPath('data.revision.status', 'published');

        $after = $this->getJson('/api/v1/config/bootstrap')
            ->assertOk()
            ->assertJsonPath('data.config_source', 'laravel')
            ->assertJsonPath('data.features.enable_stream', false)
            ->assertJsonPath('data.branding.app_logo_url', 'https://assets.example.test/raven23.png')
            ->assertJsonPath('data.network.flixquest_api_url_v2', 'https://api.example.test/v2')
            ->assertJsonPath('data.ads.banner_ad_network', 'adsterra');
        $afterEtag = $after->headers->get('ETag');

        $this->assertNotSame($beforeEtag, $afterEtag);
        $this->assertArrayNotHasKey('tmdb_api_key', $after->json('data.network'));
        $this->assertArrayNotHasKey('laravel_api_url', $after->json('data'));
        $this->withHeaders(['If-None-Match' => $afterEtag])
            ->get('/api/v1/config/bootstrap')
            ->assertStatus(304);

        $this->withToken($token)
            ->putJson('/api/v1/admin/app-config/drafts/'.$revisionId, [
                'payload' => $this->payload(true),
            ])
            ->assertStatus(409);
    }

    public function test_publication_rejects_private_credentials_unknown_fields_and_non_https_urls(): void
    {
        $token = $this->adminToken(['config.publish']);
        $privateKeyPayload = $this->payload(true);
        $privateKeyPayload['network']['tmdb_api_key'] = 'must-never-be-public';

        $this->withToken($token)
            ->postJson('/api/v1/admin/app-config/drafts', [
                'payload' => $privateKeyPayload,
            ])
            ->assertUnprocessable();

        $internalUrlPayload = $this->payload(true);
        $internalUrlPayload['laravel_api_url'] = 'https://internal.example.test/api/v1';

        $this->withToken($token)
            ->postJson('/api/v1/admin/app-config/drafts', [
                'payload' => $internalUrlPayload,
            ])
            ->assertUnprocessable();

        $unsafeUrlPayload = $this->payload(true);
        $unsafeUrlPayload['network']['flixquest_api_url_v2'] = 'http://api.example.test';

        $this->withToken($token)
            ->postJson('/api/v1/admin/app-config/drafts', [
                'payload' => $unsafeUrlPayload,
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('admin_app_config_revisions', 0);
        $this->assertStringNotContainsString('must-never-be-public', $this->getJson('/api/v1/config/bootstrap')->getContent());
    }

    public function test_rollback_creates_a_new_published_revision_and_preserves_history(): void
    {
        $token = $this->adminToken(['config.read', 'config.publish']);

        $firstDraft = $this->withToken($token)
            ->postJson('/api/v1/admin/app-config/drafts', [
                'payload' => $this->payload(false),
            ])
            ->assertCreated()
            ->json('data.revision');
        $firstId = $firstDraft['id'];
        $this->withToken($token)
            ->postJson('/api/v1/admin/app-config/drafts/'.$firstId.'/publish')
            ->assertOk();

        $secondDraft = $this->withToken($token)
            ->postJson('/api/v1/admin/app-config/drafts', [
                'payload' => $this->payload(true),
            ])
            ->assertCreated()
            ->json('data.revision');
        $secondId = $secondDraft['id'];
        $this->withToken($token)
            ->postJson('/api/v1/admin/app-config/drafts/'.$secondId.'/publish')
            ->assertOk();

        $restored = $this->withToken($token)
            ->postJson('/api/v1/admin/app-config/'.$firstId.'/restore')
            ->assertOk()
            ->json('data.revision');

        $this->assertNotSame($firstId, $restored['id']);
        $this->assertSame($firstId, $restored['rollback_of_revision_id']);
        $this->assertSame($this->payload(false), $restored['payload']);
        $this->assertDatabaseHas('admin_app_config_revisions', [
            'id' => $firstId,
            'status' => 'published',
            'rollback_of_revision_id' => null,
        ]);
        $this->assertDatabaseHas('admin_app_config_revisions', [
            'id' => $secondId,
            'status' => 'published',
            'rollback_of_revision_id' => null,
        ]);

        $this->getJson('/api/v1/config/bootstrap')
            ->assertOk()
            ->assertJsonPath('data.features.enable_stream', false);
    }
}
