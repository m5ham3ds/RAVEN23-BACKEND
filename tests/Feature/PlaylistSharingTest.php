<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PlaylistSharingTest extends TestCase
{
    private const PLAYLIST = '22222222-2222-4222-8222-222222222222';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'cache.default' => 'array',
            'mail.default' => 'array',
            'services.raven23_playlists.public_url_base' => 'https://raven23w.github.io/list',
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    private function registerAccount(): array
    {
        $suffix = bin2hex(random_bytes(5));
        $name = 'RAVEN23 Sharing Test';
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => $name,
            'email' => 'sharing-'.$suffix.'@example.test',
            'username' => 'sharing_'.$suffix,
            'password' => 'Raven-Playlist-Sharing-Password-42!',
        ])->assertCreated();

        return [
            'id' => (int) $response->json('user.id'),
            'token' => (string) $response->json('token'),
            'name' => $name,
        ];
    }

    private function createPlaylist(string $token): void
    {
        $this->withToken($token)
            ->postJson('/api/v1/sync/playlists', [
                'operations' => [
                    [
                        'operation_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
                        'action' => 'playlist.create',
                        'playlist_id' => self::PLAYLIST,
                        'name' => 'Family night',
                        'description' => 'Films for everyone',
                    ],
                    [
                        'operation_id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
                        'action' => 'item.add',
                        'playlist_id' => self::PLAYLIST,
                        'media_type' => 'movie',
                        'media_id' => 550,
                        'title' => 'Fight Club',
                        'poster_path' => '/fight-club.jpg',
                        'genre_ids' => [18, 53],
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('server_revision', 2);
    }

    public function test_owner_can_share_revoke_and_reenable_a_list_without_changing_its_code(): void
    {
        $owner = $this->registerAccount();
        $this->createPlaylist($owner['token']);

        $shared = $this->withToken($owner['token'])
            ->putJson('/api/v1/playlists/'.self::PLAYLIST.'/sharing', ['public' => true])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('playlist.visibility', 'public');

        $code = (string) $shared->json('playlist.share_code');
        $this->assertMatchesRegularExpression('/^fq-[A-Z0-9]{10}$/', $code);
        $url = 'https://raven23w.github.io/list/'.$code;
        $this->assertSame($url, $shared->json('playlist.share_url'));

        Auth::forgetGuards();
        $public = $this->getJson('/api/v1/shared-lists/'.$code)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('list.code', $code)
            ->assertJsonPath('list.url', $url)
            ->assertJsonPath('list.name', 'Family night')
            ->assertJsonPath('list.owner_name', $owner['name'])
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.media_type', 'movie')
            ->assertJsonPath('items.0.media_id', 550)
            ->assertJsonPath('items.0.genre_ids.1', 53);

        $publicBody = $public->json();
        $this->assertArrayNotHasKey('user_id', $publicBody['list']);
        $this->assertArrayNotHasKey('playlist_id', $publicBody['list']);

        Auth::forgetGuards();
        $this->withToken($owner['token'])
            ->putJson('/api/v1/playlists/'.self::PLAYLIST.'/sharing', ['public' => false])
            ->assertOk()
            ->assertJsonPath('playlist.visibility', 'private')
            ->assertJsonPath('playlist.share_code', $code)
            ->assertJsonPath('playlist.share_url', null);

        $this->getJson('/api/v1/shared-lists/'.$code)
            ->assertNotFound()
            ->assertJsonPath('code', 'list_not_found');

        Auth::forgetGuards();
        $again = $this->withToken($owner['token'])
            ->putJson('/api/v1/playlists/'.self::PLAYLIST.'/sharing', ['public' => true])
            ->assertOk()
            ->assertJsonPath('playlist.share_code', $code);
        $this->getJson('/api/v1/shared-lists/'.$code)
            ->assertOk()
            ->assertJsonPath('list.code', $code);
        $this->assertSame(4, $again->json('playlist.version'));
    }

    public function test_share_visibility_is_part_of_the_cross_device_playlist_revision_stream(): void
    {
        $owner = $this->registerAccount();
        $this->createPlaylist($owner['token']);

        Auth::forgetGuards();
        $public = $this->withToken($owner['token'])
            ->putJson('/api/v1/playlists/'.self::PLAYLIST.'/sharing', ['public' => true])
            ->assertOk();

        $code = (string) $public->json('playlist.share_code');
        Auth::forgetGuards();
        $this->withToken($owner['token'])
            ->postJson('/api/v1/sync/playlists', ['since_revision' => 2])
            ->assertOk()
            ->assertJsonPath('server_revision', 3)
            ->assertJsonPath('playlists.0.visibility', 'public')
            ->assertJsonPath('playlists.0.share_code', $code)
            ->assertJsonPath('playlists.0.share_url', 'https://raven23w.github.io/list/'.$code);

        Auth::forgetGuards();
        $this->withToken($owner['token'])
            ->putJson('/api/v1/playlists/'.self::PLAYLIST.'/sharing', ['public' => false])
            ->assertOk();

        Auth::forgetGuards();
        $this->withToken($owner['token'])
            ->postJson('/api/v1/sync/playlists', ['since_revision' => 3])
            ->assertOk()
            ->assertJsonPath('server_revision', 4)
            ->assertJsonPath('playlists.0.visibility', 'private')
            ->assertJsonPath('playlists.0.share_code', $code)
            ->assertJsonPath('playlists.0.share_url', null);
    }

    public function test_sharing_is_owner_scoped_and_private_links_are_not_disclosed(): void
    {
        $owner = $this->registerAccount();
        $other = $this->registerAccount();
        $this->createPlaylist($owner['token']);

        Auth::forgetGuards();
        $this->withToken($other['token'])
            ->putJson('/api/v1/playlists/'.self::PLAYLIST.'/sharing', ['public' => true])
            ->assertNotFound()
            ->assertJsonPath('code', 'playlist_not_found');

        Auth::forgetGuards();
        $this->withToken('invalid-session-token')
            ->putJson('/api/v1/playlists/'.self::PLAYLIST.'/sharing', ['public' => true])
            ->assertUnauthorized();

        $this->getJson('/api/v1/shared-lists/fq-AAAAAAAAAA')
            ->assertNotFound()
            ->assertJsonPath('code', 'list_not_found');
    }
}
