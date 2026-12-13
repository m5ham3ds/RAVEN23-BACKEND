<?php

namespace Tests\Integration;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;
use Throwable;

class PostgresPlaylistSyncTest extends TestCase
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
        $suffix = bin2hex(random_bytes(4));
        $user = User::create([
            'name' => 'RAVEN23 PostgreSQL Playlist',
            'email' => 'raven-playlist-'.$suffix.'@example.test',
            'username' => 'raven_playlist_'.$suffix,
            'password' => 'Raven-Playlist-Postgres-42!',
        ]);
        $plainText = $user->createToken('PostgreSQL playlist sync test')->plainTextToken;
        $stored = PersonalAccessToken::findToken($plainText);

        $this->createdUsers[] = (int) $user->getKey();
        $this->createdTokens[] = (int) $stored->getKey();

        return ['id' => (int) $user->getKey(), 'token' => $plainText];
    }

    public function test_postgresql_playlist_operations_are_owner_scoped_idempotent_and_conflict_safe(): void
    {
        $owner = $this->createAccount();
        $other = $this->createAccount();
        $playlistId = '11111111-1111-4111-8111-111111111111';

        $created = $this->withToken($owner['token'])
            ->postJson('/api/v1/sync/playlists', [
                'operations' => [
                    [
                        'operation_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
                        'action' => 'playlist.create',
                        'playlist_id' => $playlistId,
                        'name' => 'PostgreSQL list',
                    ],
                    [
                        'operation_id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
                        'action' => 'item.add',
                        'playlist_id' => $playlistId,
                        'media_type' => 'movie',
                        'media_id' => 550,
                        'title' => 'Fight Club',
                        'genre_ids' => [18, 53],
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('server_revision', 2)
            ->assertJsonCount(1, 'playlists')
            ->assertJsonCount(1, 'items');

        Auth::forgetGuards();
        $otherPull = $this->withToken($other['token'])
            ->postJson('/api/v1/sync/playlists', ['since_revision' => 0])
            ->assertOk()
            ->assertJsonPath('server_revision', 0)
            ->assertJsonCount(0, 'playlists')
            ->assertJsonCount(0, 'items');

        Auth::forgetGuards();
        $conflict = $this->withToken($owner['token'])
            ->postJson('/api/v1/sync/playlists', [
                'since_revision' => 2,
                'operations' => [
                    [
                        'operation_id' => 'cccccccc-cccc-4ccc-8ccc-cccccccccccc',
                        'action' => 'playlist.update',
                        'playlist_id' => $playlistId,
                        'base_version' => 1,
                        'name' => 'Updated list',
                    ],
                    [
                        'operation_id' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd',
                        'action' => 'playlist.reorder',
                        'playlist_id' => $playlistId,
                        'base_version' => 1,
                        'items' => [['media_type' => 'movie', 'media_id' => 550]],
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('server_revision', 3)
            ->assertJsonPath('results.0.status', 'applied')
            ->assertJsonPath('results.1.code', 'version_conflict')
            ->assertJsonPath('results.1.current_version', 2)
            ->assertJsonPath('playlists.0.version', 2);

        Auth::forgetGuards();
        $replay = $this->withToken($owner['token'])
            ->postJson('/api/v1/sync/playlists', [
                'since_revision' => 3,
                'operations' => [
                    [
                        'operation_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
                        'action' => 'playlist.create',
                        'playlist_id' => $playlistId,
                        'name' => 'PostgreSQL list',
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('server_revision', 3)
            ->assertJsonPath('results.0.status', 'applied')
            ->assertJsonCount(0, 'playlists')
            ->assertJsonCount(0, 'items');

        $this->assertSame(3, $conflict->json('server_revision'));
        $this->assertSame(3, $replay->json('server_revision'));
        $this->assertDatabaseHas('user_playlists', [
            'id' => $playlistId,
            'user_id' => $owner['id'],
            'name' => 'Updated list',
            'version' => 2,
        ]);
        $this->assertDatabaseHas('user_playlist_items', [
            'playlist_id' => $playlistId,
            'media_type' => 'movie',
            'media_id' => 550,
        ]);
        $this->assertDatabaseMissing('user_playlists', [
            'id' => $playlistId,
            'user_id' => $other['id'],
        ]);
        $this->assertDatabaseCount('user_playlist_operations', 4);
        $this->assertDatabaseCount('user_playlist_changes', 3);
    }

    public function test_postgresql_playlist_sharing_is_owner_scoped_and_revocable(): void
    {
        $owner = $this->createAccount();
        $other = $this->createAccount();
        $playlistId = (string) \Illuminate\Support\Str::uuid();

        $this->withToken($owner['token'])
            ->postJson('/api/v1/sync/playlists', [
                'operations' => [[
                    'operation_id' => (string) \Illuminate\Support\Str::uuid(),
                    'action' => 'playlist.create',
                    'playlist_id' => $playlistId,
                    'name' => 'PostgreSQL shared list',
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('server_revision', 1);

        Auth::forgetGuards();
        $shared = $this->withToken($owner['token'])
            ->putJson('/api/v1/playlists/'.$playlistId.'/sharing', ['public' => true])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('playlist.visibility', 'public');

        $code = (string) $shared->json('playlist.share_code');
        $this->assertMatchesRegularExpression('/^fq-[A-Z0-9]{10}$/', $code);

        Auth::forgetGuards();
        $this->withToken($other['token'])
            ->putJson('/api/v1/playlists/'.$playlistId.'/sharing', ['public' => false])
            ->assertNotFound();

        Auth::forgetGuards();
        $this->getJson('/api/v1/shared-lists/'.$code)
            ->assertOk()
            ->assertJsonPath('list.code', $code)
            ->assertJsonPath('list.name', 'PostgreSQL shared list');

        Auth::forgetGuards();
        $this->withToken($owner['token'])
            ->putJson('/api/v1/playlists/'.$playlistId.'/sharing', ['public' => false])
            ->assertOk()
            ->assertJsonPath('playlist.visibility', 'private')
            ->assertJsonPath('playlist.share_code', $code)
            ->assertJsonPath('playlist.share_url', null);

        $this->getJson('/api/v1/shared-lists/'.$code)
            ->assertNotFound()
            ->assertJsonPath('code', 'list_not_found');

        $this->assertDatabaseHas('user_playlists', [
            'id' => $playlistId,
            'user_id' => $owner['id'],
            'is_public' => false,
            'share_code' => $code,
        ]);
    }

    public function test_postgresql_foreign_wrong_entity_unknown_and_out_of_window_playlist_cursors_require_full_resync(): void
    {
        $current = $this->createAccount();
        $foreign = $this->createAccount();
        $playlistId = '11111111-1111-4111-8111-111111111111';

        $this->withToken($current['token'])
            ->postJson('/api/v1/sync/playlists', [
                'operations' => [
                    [
                        'operation_id' => '47000000-0000-4000-8000-000000000001',
                        'action' => 'playlist.create',
                        'playlist_id' => $playlistId,
                        'name' => 'PostgreSQL current list',
                    ],
                    [
                        'operation_id' => '47000000-0000-4000-8000-000000000002',
                        'action' => 'item.add',
                        'playlist_id' => $playlistId,
                        'media_type' => 'movie',
                        'media_id' => 550,
                        'title' => 'Current item one',
                    ],
                    [
                        'operation_id' => '47000000-0000-4000-8000-000000000003',
                        'action' => 'item.add',
                        'playlist_id' => $playlistId,
                        'media_type' => 'movie',
                        'media_id' => 551,
                        'title' => 'Current item two',
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('server_revision', 3)
            ->assertJsonCount(2, 'items');

        $playlistEntityCursor = (int) DB::table('user_playlist_changes')
            ->where('user_id', $current['id'])
            ->where('entity_type', 'playlist')
            ->value('id');
        $outOfWindowCursor = (int) DB::table('user_playlist_changes')
            ->where('user_id', $current['id'])
            ->where('entity_type', 'item')
            ->where('revision', 2)
            ->value('id');

        $foreignPlaylistId = '22222222-2222-4222-8222-222222222222';
        $foreignOperations = [[
            'operation_id' => '48100000-0000-4000-8000-000000000001',
            'action' => 'playlist.create',
            'playlist_id' => $foreignPlaylistId,
            'name' => 'PostgreSQL foreign list',
        ]];
        for ($index = 1; $index <= 201; $index++) {
            $foreignOperations[] = [
                'operation_id' => sprintf('48000000-0000-4000-8000-%012d', $index),
                'action' => 'item.add',
                'playlist_id' => $foreignPlaylistId,
                'media_type' => 'movie',
                'media_id' => 1000 + $index,
                'title' => 'Foreign item '.$index,
            ];
        }

        Auth::forgetGuards();
        $foreignFirstPage = $this->withToken($foreign['token'])
            ->postJson('/api/v1/sync/playlists', ['operations' => $foreignOperations])
            ->assertOk()
            ->assertJsonCount(200, 'items');
        $foreignCursor = (int) $foreignFirstPage->json('next_cursor');
        $this->assertGreaterThan($outOfWindowCursor, $foreignCursor);

        Auth::forgetGuards();
        $this->withToken($current['token'])
            ->postJson('/api/v1/sync/playlists', [
                'since_revision' => 1,
                'until_revision' => 3,
                'cursor' => $foreignCursor,
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'cursor_invalid')
            ->assertJsonPath('requires_full_sync', true);

        Auth::forgetGuards();
        $this->withToken($current['token'])
            ->postJson('/api/v1/sync/playlists', [
                'since_revision' => 0,
                'until_revision' => 3,
                'cursor' => $playlistEntityCursor,
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'cursor_invalid')
            ->assertJsonPath('requires_full_sync', true);

        Auth::forgetGuards();
        $this->withToken($current['token'])
            ->postJson('/api/v1/sync/playlists', [
                'since_revision' => 2,
                'until_revision' => 3,
                'cursor' => $outOfWindowCursor,
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'cursor_invalid')
            ->assertJsonPath('requires_full_sync', true);

        Auth::forgetGuards();
        $this->withToken($current['token'])
            ->postJson('/api/v1/sync/playlists', [
                'since_revision' => 1,
                'until_revision' => 3,
                'cursor' => 999999999,
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'cursor_invalid')
            ->assertJsonPath('requires_full_sync', true);

        Auth::forgetGuards();
        $this->withToken($current['token'])
            ->postJson('/api/v1/sync/playlists', [
                'since_revision' => 0,
                'until_revision' => 3,
                'cursor' => 0,
            ])
            ->assertOk()
            ->assertJsonCount(2, 'items');
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->createdTokens) as $tokenId) {
            try {
                DB::table('personal_access_tokens')->where('id', $tokenId)->delete();
            } catch (Throwable) {
                // Preserve the original assertion failure.
            }
        }

        foreach (array_reverse($this->createdUsers) as $userId) {
            try {
                DB::table('users')->where('id', $userId)->delete();
            } catch (Throwable) {
                // Foreign keys clean up the synthetic account's data.
            }
        }

        Auth::forgetGuards();
        parent::tearDown();
    }
}
