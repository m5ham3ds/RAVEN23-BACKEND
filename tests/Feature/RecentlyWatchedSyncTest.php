<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class RecentlyWatchedSyncTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'cache.default' => 'array',
            'mail.default' => 'array',
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    private function registerAccount(): array
    {
        $suffix = bin2hex(random_bytes(5));
        $email = 'recent-'.$suffix.'@example.test';
        Auth::forgetGuards();
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'RAVEN23 Recent Test',
            'email' => $email,
            'username' => 'recent_'.$suffix,
            'password' => 'Raven-Recent-Test-Password-42!',
        ])->assertCreated();

        return [
            'id' => (int) $response->json('user.id'),
            'token' => (string) $response->json('token'),
            'email' => $email,
        ];
    }

    private function clientTime(): int
    {
        return (int) now()->valueOf();
    }

    private function movie(int $stamp, string $title = 'Fight Club', ?int $deleted = null): array
    {
        return [
            'id' => 550,
            'movie_id' => 550,
            'title' => $title,
            'release_year' => 1999,
            'elapsed' => 600,
            'remaining' => 300,
            'date_watched' => '2026-11-23T10:00:00.000Z',
            'poster_path' => '/poster.jpg',
            'backdrop_path' => '/backdrop.jpg',
            'updated_at_utc' => $stamp,
            'deleted_at_utc' => $deleted,
        ];
    }

    private function episode(int $stamp): array
    {
        return [
            'id' => 62085,
            'episode_id' => 62085,
            'series_id' => 1396,
            'series_name' => 'Breaking Bad',
            'episode_name' => 'Pilot',
            'episode_num' => 1,
            'season_num' => 1,
            'elapsed' => 900,
            'remaining' => 1200,
            'date_added' => '2026-11-23T10:00:00.000Z',
            'poster_path' => '/episode-poster.jpg',
            'backdrop_path' => '/episode-still.jpg',
            'updated_at_utc' => $stamp,
            'deleted_at_utc' => null,
        ];
    }

    public function test_full_sync_round_trips_movies_episodes_and_acknowledges_exact_uploads(): void
    {
        $account = $this->registerAccount();

        $response = $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'since_revision' => 0,
                'client_time_utc' => $this->clientTime(),
                'movies' => [$this->movie(1000)],
                'episodes' => [$this->episode(1100)],
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('full', true)
            ->assertJsonCount(1, 'movies')
            ->assertJsonCount(1, 'episodes')
            ->assertJsonPath('movies.0.id', 550)
            ->assertJsonPath('movies.0.movie_id', 550)
            ->assertJsonPath('movies.0.title', 'Fight Club')
            ->assertJsonPath('episodes.0.episode_id', 62085)
            ->assertJsonPath('episodes.0.series_id', 1396)
            ->assertJsonPath('episodes.0.episode_num', 1)
            ->assertJsonCount(1, 'uploads.movies')
            ->assertJsonCount(1, 'uploads.episodes');

        $revision = (int) $response->json('server_revision');
        $this->assertSame(2, $revision);
        $this->assertSame(1000, $response->json('uploads.movies.0.updated_at_utc'));
        $this->assertSame(1100, $response->json('uploads.episodes.0.updated_at_utc'));
        $this->assertDatabaseCount('user_recent_media', 2);

        Auth::forgetGuards();
        $again = $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'since_revision' => $revision,
                'client_time_utc' => $this->clientTime(),
                'movies' => [$this->movie(1000)],
                'episodes' => [$this->episode(1100)],
            ])
            ->assertOk()
            ->assertJsonCount(1, 'movies')
            ->assertJsonCount(1, 'episodes');

        $this->assertSame($revision, $again->json('server_revision'));
        $this->assertDatabaseCount('user_recent_media', 2);
        $this->assertDatabaseHas('user_recent_media', [
            'user_id' => $account['id'],
            'media_type' => 'movie',
            'media_id' => 550,
            'revision' => 1,
        ]);
    }

    public function test_stale_playback_does_not_overwrite_a_newer_server_version(): void
    {
        $account = $this->registerAccount();
        $first = $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'since_revision' => 0,
                'client_time_utc' => $this->clientTime(),
                'movies' => [$this->movie(2000, 'Newer title')],
            ])
            ->assertOk();

        Auth::forgetGuards();
        $stale = $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'since_revision' => $first->json('server_revision'),
                'client_time_utc' => $this->clientTime(),
                'movies' => [$this->movie(1000, 'Older device title')],
            ])
            ->assertOk()
            ->assertJsonCount(1, 'movies')
            ->assertJsonPath('movies.0.title', 'Newer title');

        $this->assertSame(1000, $stale->json('uploads.movies.0.updated_at_utc'));
        $this->assertSame(2000, $stale->json('movies.0.updated_at_utc'));
        $this->assertDatabaseHas('user_recent_media', [
            'user_id' => $account['id'],
            'media_type' => 'movie',
            'media_id' => 550,
            'updated_at_utc' => 2000,
        ]);
    }

    public function test_newer_tombstone_wins_and_cannot_be_resurrected_by_an_old_device(): void
    {
        $account = $this->registerAccount();
        $baseStamp = $this->clientTime() - 10_000;
        $deletedStamp = $baseStamp + 1_000;
        $staleStamp = $baseStamp + 500;
        $created = $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'since_revision' => 0,
                'client_time_utc' => $this->clientTime(),
                'movies' => [$this->movie($baseStamp)],
            ])
            ->assertOk();

        Auth::forgetGuards();
        $deleted = $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'since_revision' => $created->json('server_revision'),
                'client_time_utc' => $this->clientTime(),
                'movies' => [$this->movie($deletedStamp, 'Fight Club', $deletedStamp)],
            ])
            ->assertOk()
            ->assertJsonPath('movies.0.deleted_at_utc', $deletedStamp);

        Auth::forgetGuards();
        $stale = $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'since_revision' => $deleted->json('server_revision'),
                'client_time_utc' => $this->clientTime(),
                'movies' => [$this->movie($staleStamp, 'Old device copy')],
            ])
            ->assertOk()
            ->assertJsonPath('movies.0.deleted_at_utc', $deletedStamp);

        $this->assertSame($deletedStamp, $stale->json('movies.0.updated_at_utc'));
        $this->assertDatabaseCount('user_recent_media', 1);
        $this->assertDatabaseHas('user_recent_media', [
            'user_id' => $account['id'],
            'media_type' => 'movie',
            'media_id' => 550,
            'deleted_at_utc' => $deletedStamp,
        ]);
    }

    public function test_newer_progress_supersedes_an_older_tombstone(): void
    {
        $account = $this->registerAccount();

        $response = $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'since_revision' => 0,
                'client_time_utc' => $this->clientTime(),
                'movies' => [[
                    ...$this->movie(3000, 'Resumed title', 2000),
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('movies.0.updated_at_utc', 3000)
            ->assertJsonPath('movies.0.deleted_at_utc', null)
            ->assertJsonPath('uploads.movies.0.deleted_at_utc', null);

        $this->assertSame(1, $response->json('server_revision'));
        $this->assertDatabaseHas('user_recent_media', [
            'user_id' => $account['id'],
            'media_type' => 'movie',
            'media_id' => 550,
            'updated_at_utc' => 3000,
            'deleted_at_utc' => null,
        ]);
    }

    public function test_recent_sync_isolated_between_accounts_even_for_the_same_media_id(): void
    {
        $owner = $this->registerAccount();
        $other = $this->registerAccount();

        $this->withToken($owner['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'since_revision' => 0,
                'client_time_utc' => $this->clientTime(),
                'movies' => [$this->movie(1000, 'Owner title')],
            ])
            ->assertOk();

        Auth::forgetGuards();
        $otherPull = $this->withToken($other['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'since_revision' => 0,
                'client_time_utc' => $this->clientTime(),
            ])
            ->assertOk()
            ->assertJsonCount(0, 'movies');

        Auth::forgetGuards();
        $this->withToken($other['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'since_revision' => 0,
                'client_time_utc' => $this->clientTime(),
                'movies' => [$this->movie(2000, 'Other title')],
            ])
            ->assertOk();

        Auth::forgetGuards();
        $ownerPull = $this->withToken($owner['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'since_revision' => 0,
                'client_time_utc' => $this->clientTime(),
            ])
            ->assertOk()
            ->assertJsonCount(1, 'movies')
            ->assertJsonPath('movies.0.title', 'Owner title');

        $this->assertSame(0, $otherPull->json('server_revision'));
        $this->assertSame(1, $ownerPull->json('server_revision'));
        $this->assertDatabaseCount('user_recent_media', 2);
    }

    public function test_clock_skew_and_revision_ahead_return_the_flutter_retry_contract(): void
    {
        $account = $this->registerAccount();

        $future = $this->clientTime() + 2 * 86_400_000;
        $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'since_revision' => 0,
                'client_time_utc' => $this->clientTime(),
                'movies' => [$this->movie($future)],
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error', 'clock_skew_detected')
            ->assertJsonStructure(['server_time_utc']);

        Auth::forgetGuards();
        $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'since_revision' => 99,
                'client_time_utc' => $this->clientTime(),
            ])
            ->assertUnprocessable()
            ->assertJsonStructure(['errors' => ['since_revision']]);

        $this->assertDatabaseCount('user_recent_media', 0);
    }

    public function test_progress_validation_and_authentication_fail_before_writes(): void
    {
        $account = $this->registerAccount();

        $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'since_revision' => 0,
                'client_time_utc' => $this->clientTime(),
                'movies' => [[...$this->movie(1000), 'elapsed' => -1]],
            ])
            ->assertUnprocessable();

        Auth::forgetGuards();
        $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'since_revision' => 0,
                'client_time_utc' => $this->clientTime(),
                'episodes' => [[...$this->episode(1000), 'episode_id' => 0]],
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('user_recent_media', 0);

        Auth::forgetGuards();
        $this->withToken('invalid-raven23-test-token')
            ->postJson('/api/v1/sync/recently-watched', [
                'since_revision' => 0,
                'client_time_utc' => $this->clientTime(),
            ])->assertUnauthorized();
    }

    public function test_export_v2_includes_only_the_authenticated_accounts_library_data(): void
    {
        $owner = $this->registerAccount();
        $other = $this->registerAccount();

        DB::table('user_bookmarks')->insert([
            'user_id' => $owner['id'],
            'media_type' => 'movie',
            'media_id' => 550,
            'metadata' => json_encode(['id' => 550, 'title' => 'Owner bookmark']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withToken($owner['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'since_revision' => 0,
                'client_time_utc' => $this->clientTime(),
                'movies' => [$this->movie(1000, 'Owner progress')],
            ])
            ->assertOk();

        Auth::forgetGuards();
        $export = $this->withToken($owner['token'])
            ->getJson('/api/v1/user/data-export')
            ->assertOk()
            ->assertJsonPath('data.format_version', 4)
            ->assertJsonPath('data.bookmarks.movies.0.title', 'Owner bookmark')
            ->assertJsonPath('data.recently_watched.movies.0.title', 'Owner progress');

        $this->assertSame($owner['id'], $export->json('data.account.id'));
        $this->assertStringNotContainsString($other['email'], $export->getContent());
        $this->assertArrayNotHasKey('password', $export->json('data.account'));
        $this->assertArrayNotHasKey('google_id', $export->json('data.account'));
    }

    private function attachSyncDevice(array $account, string $deviceId): int
    {
        $token = PersonalAccessToken::findToken($account['token']);
        $this->assertNotNull($token);
        $token->forceFill([
            'device_id' => $deviceId,
            'device_name' => 'RAVEN23 sync test device',
            'platform' => 'android',
            'last_used_at' => now(),
        ])->save();

        return (int) DB::table('user_devices')->insertGetId([
            'user_id' => $account['id'],
            'device_id' => $deviceId,
            'device_name' => 'RAVEN23 sync test device',
            'platform' => 'android',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_v2_requires_a_device_bound_full_snapshot_and_ack_before_uploads(): void
    {
        $account = $this->registerAccount();
        $this->attachSyncDevice($account, '11111111-1111-4111-8111-111111111111');

        $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'sync_contract_version' => 2,
                'since_revision' => 0,
                'client_time_utc' => $this->clientTime(),
                'movies' => [$this->movie(1000)],
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'full_sync_required')
            ->assertJsonPath('requires_full_sync', true);

        $this->assertDatabaseCount('user_recent_media', 0);

        Auth::forgetGuards();
        $snapshot = $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'sync_contract_version' => 2,
                'since_revision' => 0,
                'client_time_utc' => $this->clientTime(),
            ])
            ->assertOk()
            ->assertJsonPath('sync_contract_version', 2)
            ->assertJsonPath('requires_full_sync', true)
            ->assertJsonPath('ack_required', true)
            ->assertJsonPath('snapshot_revision', 0);

        Auth::forgetGuards();
        $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched/ack', [
                'sync_contract_version' => 2,
                'snapshot_revision' => $snapshot->json('snapshot_revision'),
            ])
            ->assertOk()
            ->assertJsonPath('acknowledged_revision', 0);

        Auth::forgetGuards();
        $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'sync_contract_version' => 2,
                'since_revision' => 0,
                'client_time_utc' => $this->clientTime(),
                'movies' => [$this->movie(1000)],
            ])
            ->assertOk()
            ->assertJsonPath('sync_contract_version', 2)
            ->assertJsonCount(1, 'uploads.movies');

        $this->assertDatabaseCount('user_recent_media', 1);
    }

    public function test_tombstone_retention_waits_for_active_device_ack_then_advances_the_floor(): void
    {
        $account = $this->registerAccount();
        $deviceId = '22222222-2222-4222-8222-222222222222';
        $deviceRowId = $this->attachSyncDevice($account, $deviceId);
        $now = $this->clientTime();
        $oldTombstoneTime = $now - 7_776_000_000 - 60_000;

        DB::table('user_sync_revisions')->insert([
            'user_id' => $account['id'],
            'domain' => 'recent',
            'revision' => 7,
            'minimum_retained_revision' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('user_recent_media')->insert([
            'user_id' => $account['id'],
            'media_type' => 'movie',
            'media_id' => 550,
            'metadata' => '{}',
            'elapsed' => 0,
            'remaining' => 0,
            'updated_at_utc' => $oldTombstoneTime,
            'deleted_at_utc' => $oldTombstoneTime,
            'revision' => 7,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('user_device_sync_checkpoints')->insert([
            'user_id' => $account['id'],
            'user_device_id' => $deviceRowId,
            'domain' => 'recent',
            'acknowledged_revision' => 0,
            'issued_revision' => null,
            'issued_is_full_snapshot' => false,
            'last_full_snapshot_revision' => 0,
            'last_acknowledged_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $firstSnapshot = $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'sync_contract_version' => 2,
                'since_revision' => 0,
                'client_time_utc' => $this->clientTime(),
            ])
            ->assertOk()
            ->assertJsonPath('movies.0.deleted_at_utc', $oldTombstoneTime);

        $this->assertDatabaseHas('user_recent_media', [
            'user_id' => $account['id'],
            'media_type' => 'movie',
            'media_id' => 550,
        ]);

        Auth::forgetGuards();
        $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched/ack', [
                'sync_contract_version' => 2,
                'snapshot_revision' => $firstSnapshot->json('snapshot_revision'),
            ])
            ->assertOk()
            ->assertJsonPath('acknowledged_revision', 7);

        Auth::forgetGuards();
        $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'sync_contract_version' => 2,
                'since_revision' => 7,
                'client_time_utc' => $this->clientTime(),
            ])
            ->assertOk()
            ->assertJsonPath('minimum_retained_revision', 7);

        $this->assertDatabaseMissing('user_recent_media', [
            'user_id' => $account['id'],
            'media_type' => 'movie',
            'media_id' => 550,
        ]);
        $this->assertDatabaseHas('user_sync_revisions', [
            'user_id' => $account['id'],
            'domain' => 'recent',
            'minimum_retained_revision' => 7,
        ]);

        Auth::forgetGuards();
        $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'since_revision' => 0,
                'client_time_utc' => $this->clientTime(),
                'movies' => [$this->movie(500)],
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'sync_contract_upgrade_required');
    }

    public function test_tombstones_are_kept_at_the_90_day_boundary_and_compacted_after_one_millisecond_when_acknowledged(): void
    {
        $this->travelTo(now());

        $account = $this->registerAccount();
        $deviceId = '44444444-4444-4444-8444-444444444444';
        $deviceRowId = $this->attachSyncDevice($account, $deviceId);
        $serverTime = $this->clientTime();
        $tombstoneTime = $serverTime - 7_776_000_000;

        DB::table('user_sync_revisions')->insert([
            'user_id' => $account['id'],
            'domain' => 'recent',
            'revision' => 7,
            'minimum_retained_revision' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('user_recent_media')->insert([
            'user_id' => $account['id'],
            'media_type' => 'movie',
            'media_id' => 552,
            'metadata' => '{}',
            'elapsed' => 0,
            'remaining' => 0,
            'updated_at_utc' => $tombstoneTime,
            'deleted_at_utc' => $tombstoneTime,
            'revision' => 7,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('user_device_sync_checkpoints')->insert([
            'user_id' => $account['id'],
            'user_device_id' => $deviceRowId,
            'domain' => 'recent',
            'acknowledged_revision' => 7,
            'issued_revision' => null,
            'issued_is_full_snapshot' => false,
            'last_full_snapshot_revision' => 7,
            'last_acknowledged_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'sync_contract_version' => 2,
                'since_revision' => 7,
                'client_time_utc' => $this->clientTime(),
            ])
            ->assertOk()
            ->assertJsonPath('minimum_retained_revision', 0);

        $this->assertDatabaseHas('user_recent_media', [
            'user_id' => $account['id'],
            'media_type' => 'movie',
            'media_id' => 552,
            'deleted_at_utc' => $tombstoneTime,
        ]);

        $this->assertDatabaseHas('user_sync_revisions', [
            'user_id' => $account['id'],
            'domain' => 'recent',
            'minimum_retained_revision' => 0,
        ]);

        $this->travelTo(now()->addMilliseconds(1));
        Auth::forgetGuards();

        $afterBoundary = $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'sync_contract_version' => 2,
                'since_revision' => 7,
                'client_time_utc' => $this->clientTime(),
            ])
            ->assertOk()
            ->assertJsonPath('minimum_retained_revision', 7);

        $this->assertSame(7, $afterBoundary->json('minimum_retained_revision'));
        $this->assertDatabaseMissing('user_recent_media', [
            'user_id' => $account['id'],
            'media_type' => 'movie',
            'media_id' => 552,
        ]);
        $this->assertDatabaseHas('user_sync_revisions', [
            'user_id' => $account['id'],
            'domain' => 'recent',
            'minimum_retained_revision' => 7,
        ]);
    }

    public function test_active_legacy_token_without_device_identity_prevents_tombstone_compaction(): void
    {
        $account = $this->registerAccount();
        $oldTombstoneTime = $this->clientTime() - 7_776_000_000 - 60_000;

        DB::table('user_sync_revisions')->insert([
            'user_id' => $account['id'],
            'domain' => 'recent',
            'revision' => 3,
            'minimum_retained_revision' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('user_recent_media')->insert([
            'user_id' => $account['id'],
            'media_type' => 'movie',
            'media_id' => 551,
            'metadata' => '{}',
            'elapsed' => 0,
            'remaining' => 0,
            'updated_at_utc' => $oldTombstoneTime,
            'deleted_at_utc' => $oldTombstoneTime,
            'revision' => 3,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'since_revision' => 0,
                'client_time_utc' => $this->clientTime(),
            ])
            ->assertOk();

        $this->assertDatabaseHas('user_recent_media', [
            'user_id' => $account['id'],
            'media_type' => 'movie',
            'media_id' => 551,
        ]);
        $this->assertDatabaseHas('user_sync_revisions', [
            'user_id' => $account['id'],
            'domain' => 'recent',
            'minimum_retained_revision' => 0,
        ]);
    }

    public function test_v2_bounded_snapshot_is_stable_across_pages_and_ack_waits_for_the_final_page(): void
    {
        $account = $this->registerAccount();
        $this->attachSyncDevice($account, '66666666-6666-4666-8666-666666666666');
        DB::table('user_sync_revisions')->insert([
            'user_id' => $account['id'], 'domain' => 'recent', 'revision' => 3,
            'minimum_retained_revision' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([550, 551, 552] as $offset => $mediaId) {
            DB::table('user_recent_media')->insert([
                'user_id' => $account['id'], 'media_type' => 'movie', 'media_id' => $mediaId,
                'metadata' => json_encode(['title' => 'Snapshot movie '.$mediaId]),
                'elapsed' => 600, 'remaining' => 300, 'updated_at_utc' => 1000 + $offset,
                'deleted_at_utc' => null, 'revision' => $offset + 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $first = $this->withToken($account['token'])->postJson('/api/v1/sync/recently-watched', [
            'sync_contract_version' => 2, 'since_revision' => 0, 'limit' => 1, 'client_time_utc' => $this->clientTime(),
        ])->assertOk()->assertJsonPath('snapshot_revision', 3)->assertJsonPath('has_more', true)->assertJsonCount(1, 'movies');
        $this->assertSame(550, $first->json('movies.0.movie_id'));

        Auth::forgetGuards();
        $this->withToken($account['token'])->postJson('/api/v1/sync/recently-watched/ack', [
            'sync_contract_version' => 2, 'snapshot_revision' => 3,
        ])->assertStatus(409)->assertJsonPath('code', 'invalid_sync_ack');

        Auth::forgetGuards();
        $this->withToken($account['token'])->postJson('/api/v1/sync/recently-watched', [
            'sync_contract_version' => 2, 'cursor' => $first->json('next_cursor').'x', 'client_time_utc' => $this->clientTime(),
        ])->assertStatus(409)->assertJsonPath('code', 'cursor_invalid')->assertJsonPath('requires_full_sync', true);

        DB::table('user_recent_media')->insert([
            'user_id' => $account['id'], 'media_type' => 'movie', 'media_id' => 553,
            'metadata' => json_encode(['title' => 'Later movie']), 'elapsed' => 100, 'remaining' => 200,
            'updated_at_utc' => 2000, 'deleted_at_utc' => null, 'revision' => 4, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('user_sync_revisions')->where('user_id', $account['id'])->where('domain', 'recent')
            ->update(['revision' => 4, 'updated_at' => now()]);

        Auth::forgetGuards();
        $secondRequest = ['sync_contract_version' => 2, 'cursor' => $first->json('next_cursor'), 'client_time_utc' => $this->clientTime()];
        $second = $this->withToken($account['token'])->postJson('/api/v1/sync/recently-watched', $secondRequest)
            ->assertOk()->assertJsonPath('snapshot_revision', 3)->assertJsonPath('has_more', true)->assertJsonCount(1, 'movies');
        $this->assertSame(551, $second->json('movies.0.movie_id'));
        $this->assertSame($first->json('server_time_utc'), $second->json('server_time_utc'));

        Auth::forgetGuards();
        $replayed = $this->withToken($account['token'])->postJson('/api/v1/sync/recently-watched', $secondRequest)->assertOk();
        $this->assertSame($second->json('movies'), $replayed->json('movies'));
        $this->assertSame($second->json('next_cursor'), $replayed->json('next_cursor'));
        $this->assertSame($second->json('server_time_utc'), $replayed->json('server_time_utc'));

        Auth::forgetGuards();
        $third = $this->withToken($account['token'])->postJson('/api/v1/sync/recently-watched', [
            'sync_contract_version' => 2, 'cursor' => $second->json('next_cursor'), 'client_time_utc' => $this->clientTime(),
        ])->assertOk()->assertJsonPath('snapshot_revision', 3)->assertJsonPath('has_more', false)
            ->assertJsonPath('next_cursor', null)->assertJsonCount(1, 'movies');
        $this->assertSame(552, $third->json('movies.0.movie_id'));
        $this->assertNotSame(553, $third->json('movies.0.movie_id'));

        Auth::forgetGuards();
        $this->withToken($account['token'])->postJson('/api/v1/sync/recently-watched/ack', [
            'sync_contract_version' => 2, 'snapshot_revision' => 3,
        ])->assertOk()->assertJsonPath('acknowledged_revision', 3);
        $this->assertDatabaseMissing('user_recent_media_sync_snapshots', ['id' => $first->json('snapshot_id')]);
    }

    public function test_expired_recently_watched_snapshot_sessions_are_pruned_in_bounded_batches(): void
    {
        $account = $this->registerAccount();
        $deviceRowId = $this->attachSyncDevice($account, '88888888-8888-4888-8888-888888888888');
        $snapshotId = (string) Str::uuid();
        DB::table('user_recent_media_sync_snapshots')->insert([
            'id' => $snapshotId, 'user_id' => $account['id'], 'user_device_id' => $deviceRowId,
            'domain' => 'recent', 'since_revision' => 0, 'snapshot_revision' => 0, 'server_time_utc' => $this->clientTime(),
            'is_full_snapshot' => true, 'requires_full_sync' => true, 'minimum_retained_revision' => 0,
            'page_limit' => 10, 'completed_at' => now()->subMinutes(31), 'expires_at' => now()->subMinute(),
            'created_at' => now()->subMinutes(31), 'updated_at' => now()->subMinutes(31),
        ]);
        DB::table('user_recent_media_sync_snapshot_rows')->insert([
            'snapshot_id' => $snapshotId, 'media_type' => 'movie', 'media_id' => 559, 'metadata' => '{}',
            'elapsed' => 0, 'remaining' => 0, 'updated_at_utc' => $this->clientTime(), 'deleted_at_utc' => null, 'revision' => 0,
        ]);
        $this->artisan('sync:prune-recent-snapshots', ['--limit' => 1])->assertExitCode(0);
        $this->assertDatabaseMissing('user_recent_media_sync_snapshots', ['id' => $snapshotId]);
        $this->assertDatabaseMissing('user_recent_media_sync_snapshot_rows', ['snapshot_id' => $snapshotId]);
    }

    public function test_upload_only_v2_accepts_local_progress_without_issuing_a_snapshot_or_device_checkpoint(): void
    {
        $account = $this->registerAccount();
        $this->attachSyncDevice($account, '33333333-3333-4333-8333-333333333333');

        $response = $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'sync_contract_version' => 2,
                'upload_only' => true,
                'client_time_utc' => $this->clientTime(),
                'movies' => [$this->movie(2000, 'Local progress')],
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('upload_only', true)
            ->assertJsonPath('sync_contract_version', 2)
            ->assertJsonCount(1, 'uploads.movies')
            ->assertJsonMissingPath('movies')
            ->assertJsonMissingPath('episodes')
            ->assertJsonMissingPath('snapshot_id');

        $this->assertSame(1, $response->json('server_revision'));
        $this->assertDatabaseHas('user_recent_media', [
            'user_id' => $account['id'],
            'media_type' => 'movie',
            'media_id' => 550,
            'revision' => 1,
        ]);
        $this->assertDatabaseCount('user_device_sync_checkpoints', 0);
    }

}
