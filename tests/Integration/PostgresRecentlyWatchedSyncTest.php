<?php

namespace Tests\Integration;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class PostgresRecentlyWatchedSyncTest extends TestCase
{
    private array $createdUsers = [];

    private array $createdTokens = [];

    protected function setUp(): void
    {
        parent::setUp();

        $databaseUrl = trim((string) (getenv('NEON_DB_URL') ?: getenv('DB_URL')));
        if ($databaseUrl === '') {
            $this->markTestSkipped('DB_URL is not configured for PostgreSQL integration tests.');
        }

        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql.driver' => 'pgsql',
            'database.connections.pgsql.url' => $databaseUrl,
            'database.connections.pgsql.host' => null,
            'database.connections.pgsql.port' => null,
            'database.connections.pgsql.database' => null,
            'database.connections.pgsql.username' => null,
            'database.connections.pgsql.password' => null,
            'database.connections.pgsql.sslmode' => 'require',
            'cache.default' => 'array',
            'app.url' => 'http://localhost',
        ]);
        DB::purge('pgsql');
        URL::forceRootUrl('http://localhost');
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        DB::connection()->selectOne('select 1');
    }

    private function createAccount(): array
    {
        $suffix = bin2hex(random_bytes(8));
        $user = User::create([
            'name' => 'RAVEN23 PostgreSQL Recent',
            'email' => 'raven-recent-'.$suffix.'@example.test',
            'username' => 'raven_recent_'.$suffix,
            'password' => 'Raven-Recent-Postgres-42!',
        ]);
        $plainText = $user->createToken('PostgreSQL recent sync test')->plainTextToken;
        $stored = PersonalAccessToken::findToken($plainText);

        $this->createdUsers[] = (int) $user->getKey();
        $this->createdTokens[] = (int) $stored->getKey();

        return ['id' => (int) $user->getKey(), 'token' => $plainText];
    }

    private function nowMs(): int
    {
        return (int) now()->valueOf();
    }

    public function test_postgresql_owner_scoped_recent_progress_and_tombstones_use_the_restricted_app_role(): void
    {
        $owner = $this->createAccount();
        $baseStamp = $this->nowMs() - 10_000;
        $deletedStamp = $baseStamp + 1_000;
        $other = $this->createAccount();

        $this->withToken($owner['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'since_revision' => 0,
                'client_time_utc' => $this->nowMs(),
                'movies' => [[
                    'id' => 550,
                    'movie_id' => 550,
                    'title' => 'Owner PostgreSQL movie',
                    'elapsed' => 600,
                    'remaining' => 300,
                    'updated_at_utc' => $baseStamp,
                    'deleted_at_utc' => null,
                ]],
            ])
            ->assertOk()
            ->assertJsonCount(1, 'movies')
            ->assertJsonPath('movies.0.title', 'Owner PostgreSQL movie');

        Auth::forgetGuards();
        $this->withToken($other['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'since_revision' => 0,
                'client_time_utc' => $this->nowMs(),
            ])
            ->assertOk()
            ->assertJsonCount(0, 'movies');

        Auth::forgetGuards();
        $this->withToken($owner['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'since_revision' => 1,
                'client_time_utc' => $this->nowMs(),
                'movies' => [[
                    'id' => 550,
                    'movie_id' => 550,
                    'title' => 'Owner PostgreSQL movie',
                    'elapsed' => 600,
                    'remaining' => 300,
                    'updated_at_utc' => $deletedStamp,
                    'deleted_at_utc' => $deletedStamp,
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('movies.0.deleted_at_utc', $deletedStamp);

        $this->assertDatabaseHas('user_recent_media', [
            'user_id' => $owner['id'],
            'media_type' => 'movie',
            'media_id' => 550,
            'deleted_at_utc' => $deletedStamp,
        ]);
        $this->assertDatabaseMissing('user_recent_media', [
            'user_id' => $other['id'],
            'media_type' => 'movie',
            'media_id' => 550,
        ]);
    }

    public function test_postgresql_v2_requires_snapshot_ack_before_accepting_pending_uploads(): void
    {
        $account = $this->createAccount();
        $deviceId = '33333333-3333-4333-8333-333333333333';
        $token = PersonalAccessToken::findToken($account['token']);
        $this->assertNotNull($token);
        $token->forceFill([
            'device_id' => $deviceId,
            'device_name' => 'PostgreSQL sync test device',
            'platform' => 'android',
            'last_used_at' => now(),
        ])->save();

        DB::table('user_devices')->insert([
            'user_id' => $account['id'],
            'device_id' => $deviceId,
            'device_name' => 'PostgreSQL sync test device',
            'platform' => 'android',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'sync_contract_version' => 2,
                'since_revision' => 0,
                'client_time_utc' => $this->nowMs(),
                'movies' => [[
                    'id' => 550,
                    'movie_id' => 550,
                    'title' => 'Pending PostgreSQL movie',
                    'elapsed' => 600,
                    'remaining' => 300,
                    'updated_at_utc' => $this->nowMs(),
                    'deleted_at_utc' => null,
                ]],
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'full_sync_required');

        $this->assertDatabaseMissing('user_recent_media', [
            'user_id' => $account['id'],
            'media_type' => 'movie',
            'media_id' => 550,
        ]);

        Auth::forgetGuards();
        $snapshot = $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'sync_contract_version' => 2,
                'since_revision' => 0,
                'client_time_utc' => $this->nowMs(),
            ])
            ->assertOk()
            ->assertJsonPath('requires_full_sync', true);

        Auth::forgetGuards();
        $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched/ack', [
                'sync_contract_version' => 2,
                'snapshot_revision' => $snapshot->json('snapshot_revision'),
            ])
            ->assertOk();

        Auth::forgetGuards();
        $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'sync_contract_version' => 2,
                'since_revision' => 0,
                'client_time_utc' => $this->nowMs(),
                'movies' => [[
                    'id' => 550,
                    'movie_id' => 550,
                    'title' => 'Pending PostgreSQL movie',
                    'elapsed' => 600,
                    'remaining' => 300,
                    'updated_at_utc' => $this->nowMs(),
                    'deleted_at_utc' => null,
                ]],
            ])
            ->assertOk()
            ->assertJsonCount(1, 'uploads.movies');

        $this->assertDatabaseHas('user_recent_media', [
            'user_id' => $account['id'],
            'media_type' => 'movie',
            'media_id' => 550,
        ]);
    }

    public function test_postgresql_tombstone_compaction_requires_full_snapshot_ack_and_advances_retained_floor(): void
    {
        $account = $this->createAccount();
        $deviceId = '55555555-5555-4555-8555-555555555555';
        $token = PersonalAccessToken::findToken($account['token']);
        $this->assertNotNull($token);
        $token->forceFill([
            'device_id' => $deviceId,
            'device_name' => 'PostgreSQL retention test device',
            'platform' => 'android',
            'last_used_at' => now(),
        ])->save();

        DB::table('user_devices')->insert([
            'user_id' => $account['id'],
            'device_id' => $deviceId,
            'device_name' => 'PostgreSQL retention test device',
            'platform' => 'android',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $tombstoneTime = $this->nowMs() - 7_776_000_000 - 60_000;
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
            'media_id' => 553,
            'metadata' => '{}',
            'elapsed' => 0,
            'remaining' => 0,
            'updated_at_utc' => $tombstoneTime,
            'deleted_at_utc' => $tombstoneTime,
            'revision' => 7,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $snapshot = $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'sync_contract_version' => 2,
                'since_revision' => 0,
                'client_time_utc' => $this->nowMs(),
            ])
            ->assertOk()
            ->assertJsonPath('requires_full_sync', true)
            ->assertJsonPath('movies.0.deleted_at_utc', $tombstoneTime)
            ->assertJsonPath('snapshot_revision', 7);

        Auth::forgetGuards();
        $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched/ack', [
                'sync_contract_version' => 2,
                'snapshot_revision' => $snapshot->json('snapshot_revision'),
            ])
            ->assertOk()
            ->assertJsonPath('acknowledged_revision', 7);

        Auth::forgetGuards();
        $this->withToken($account['token'])
            ->postJson('/api/v1/sync/recently-watched', [
                'sync_contract_version' => 2,
                'since_revision' => 7,
                'client_time_utc' => $this->nowMs(),
            ])
            ->assertOk()
            ->assertJsonPath('minimum_retained_revision', 7);

        $this->assertDatabaseMissing('user_recent_media', [
            'user_id' => $account['id'],
            'media_type' => 'movie',
            'media_id' => 553,
        ]);
        $this->assertDatabaseHas('user_sync_revisions', [
            'user_id' => $account['id'],
            'domain' => 'recent',
            'minimum_retained_revision' => 7,
        ]);
    }


    public function test_postgresql_v2_materialized_recent_snapshot_pages_are_stable_and_ack_after_completion(): void
    {
        $account = $this->createAccount();
        $deviceId = '77777777-7777-4777-8777-777777777777';
        $token = PersonalAccessToken::findToken($account['token']);
        $this->assertNotNull($token);
        $token->forceFill(['device_id' => $deviceId, 'device_name' => 'PostgreSQL paging test device', 'platform' => 'android', 'last_used_at' => now()])->save();
        DB::table('user_devices')->insert([
            'user_id' => $account['id'], 'device_id' => $deviceId, 'device_name' => 'PostgreSQL paging test device',
            'platform' => 'android', 'first_seen_at' => now(), 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('user_sync_revisions')->insert([
            'user_id' => $account['id'], 'domain' => 'recent', 'revision' => 2,
            'minimum_retained_revision' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([560, 561] as $offset => $mediaId) {
            DB::table('user_recent_media')->insert([
                'user_id' => $account['id'], 'media_type' => 'movie', 'media_id' => $mediaId,
                'metadata' => json_encode(['title' => 'PostgreSQL snapshot movie '.$mediaId]),
                'elapsed' => 300, 'remaining' => 400, 'updated_at_utc' => 3000 + $offset,
                'deleted_at_utc' => null, 'revision' => $offset + 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $first = $this->withToken($account['token'])->postJson('/api/v1/sync/recently-watched', [
            'sync_contract_version' => 2, 'since_revision' => 0, 'limit' => 1, 'client_time_utc' => $this->nowMs(),
        ])->assertOk()->assertJsonPath('has_more', true)->assertJsonPath('snapshot_revision', 2)->assertJsonCount(1, 'movies');
        $this->assertSame(560, $first->json('movies.0.movie_id'));

        Auth::forgetGuards();
        $last = $this->withToken($account['token'])->postJson('/api/v1/sync/recently-watched', [
            'sync_contract_version' => 2, 'cursor' => $first->json('next_cursor'), 'client_time_utc' => $this->nowMs(),
        ])->assertOk()->assertJsonPath('has_more', false)->assertJsonPath('snapshot_revision', 2)->assertJsonCount(1, 'movies');
        $this->assertSame(561, $last->json('movies.0.movie_id'));

        Auth::forgetGuards();
        $this->withToken($account['token'])->postJson('/api/v1/sync/recently-watched/ack', [
            'sync_contract_version' => 2, 'snapshot_revision' => 2,
        ])->assertOk()->assertJsonPath('acknowledged_revision', 2);
        $this->assertSame($first->json('server_time_utc'), $last->json('server_time_utc'));
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->createdTokens) as $tokenId) {
            try {
                DB::table('personal_access_tokens')->where('id', $tokenId)->delete();
            } catch (\Throwable) {
                // Preserve the original assertion failure.
            }
        }

        foreach (array_reverse($this->createdUsers) as $userId) {
            try {
                DB::table('users')->where('id', $userId)->delete();
            } catch (\Throwable) {
                // Foreign keys clean up the synthetic account's data.
            }
        }

        Auth::forgetGuards();
        parent::tearDown();
    }
}
