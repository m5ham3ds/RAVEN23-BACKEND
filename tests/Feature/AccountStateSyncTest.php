<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AccountStateSyncTest extends TestCase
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
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'RAVEN23 Account State Test',
            'email' => 'account-state-'.$suffix.'@example.test',
            'username' => 'account_state_'.$suffix,
            'password' => 'Raven-Account-State-Test-42!',
        ])->assertCreated();

        return [
            'id' => (int) $response->json('user.id'),
            'token' => (string) $response->json('token'),
        ];
    }

    private function secondDeviceToken(int $userId): string
    {
        return User::findOrFail($userId)
            ->createToken('account-state-second-device')
            ->plainTextToken;
    }

    public function test_search_history_snapshot_is_restored_by_another_device_for_the_same_account(): void
    {
        $account = $this->registerAccount();
        $secondToken = $this->secondDeviceToken($account['id']);

        $this->withToken($account['token'])
            ->postJson('/api/v1/sync/account-state', [
                'collection' => 'search_history',
                'since_revision' => 0,
            ])
            ->assertOk()
            ->assertJsonPath('server_revision', 0)
            ->assertJsonPath('payload', []);

        $this->withToken($account['token'])
            ->postJson('/api/v1/sync/account-state', [
                'collection' => 'search_history',
                'base_revision' => 0,
                'operation_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
                'payload' => [
                    'schema_version' => 1,
                    'mobile' => ['Dune', 'The Bear'],
                    'tv' => ['Breaking Bad'],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('server_revision', 1)
            ->assertJsonPath('changed', true)
            ->assertJsonPath('payload.mobile.0', 'Dune')
            ->assertJsonPath('payload.tv.0', 'Breaking Bad');

        Auth::forgetGuards();
        $restore = $this->withToken($secondToken)
            ->postJson('/api/v1/sync/account-state', [
                'collection' => 'search_history',
                'since_revision' => 0,
            ])
            ->assertOk()
            ->assertJsonPath('server_revision', 1)
            ->assertJsonPath('full', true)
            ->assertJsonPath('payload.mobile.1', 'The Bear')
            ->assertJsonPath('payload.tv.0', 'Breaking Bad');

        $this->assertDatabaseHas('user_account_state_documents', [
            'user_id' => $account['id'],
            'collection' => 'search_history',
            'revision' => 1,
        ]);
        $this->assertSame(1, $restore->json('server_revision'));
    }

    public function test_stale_second_device_receives_current_snapshot_and_can_retry_a_merged_document(): void
    {
        $account = $this->registerAccount();
        $secondToken = $this->secondDeviceToken($account['id']);

        $this->withToken($account['token'])
            ->postJson('/api/v1/sync/account-state', [
                'collection' => 'search_history',
                'base_revision' => 0,
                'operation_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
                'payload' => ['schema_version' => 1, 'mobile' => ['Dune'], 'tv' => []],
            ])
            ->assertOk()
            ->assertJsonPath('server_revision', 1);

        Auth::forgetGuards();
        $stale = $this->withToken($secondToken)
            ->postJson('/api/v1/sync/account-state', [
                'collection' => 'search_history',
                'base_revision' => 0,
                'operation_id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
                'payload' => ['schema_version' => 1, 'mobile' => ['The Bear'], 'tv' => []],
            ])
            ->assertOk()
            ->assertJsonPath('conflict', true)
            ->assertJsonPath('server_revision', 1)
            ->assertJsonPath('payload.mobile.0', 'Dune');

        Auth::forgetGuards();
        $merged = $this->withToken($secondToken)
            ->postJson('/api/v1/sync/account-state', [
                'collection' => 'search_history',
                'base_revision' => 1,
                'operation_id' => 'cccccccc-cccc-4ccc-8ccc-cccccccccccc',
                'payload' => ['schema_version' => 1, 'mobile' => ['The Bear', 'Dune'], 'tv' => []],
            ])
            ->assertOk()
            ->assertJsonPath('conflict', false)
            ->assertJsonPath('server_revision', 2)
            ->assertJsonPath('payload.mobile.0', 'The Bear')
            ->assertJsonPath('payload.mobile.1', 'Dune');

        $this->assertSame(1, $stale->json('server_revision'));
        $this->assertSame(2, $merged->json('server_revision'));
        $this->assertDatabaseCount('user_account_state_operations', 2);
    }

    public function test_replayed_operations_are_idempotent_and_reused_ids_with_new_payload_are_rejected(): void
    {
        $account = $this->registerAccount();
        $operation = [
            'collection' => 'account_preferences',
            'base_revision' => 0,
            'operation_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            'payload' => [
                'schema_version' => 1,
                'app_language' => 'ar',
                'theme_mode' => 'amoled',
                'app_color_index' => 2,
                'video_resolution' => 3,
            ],
        ];

        $this->withToken($account['token'])
            ->postJson('/api/v1/sync/account-state', $operation)
            ->assertOk()
            ->assertJsonPath('server_revision', 1)
            ->assertJsonPath('payload.app_color_index', 2)
            ->assertJsonPath('payload.video_resolution', 3);

        Auth::forgetGuards();
        $this->withToken($account['token'])
            ->postJson('/api/v1/sync/account-state', $operation)
            ->assertOk()
            ->assertJsonPath('replayed', true)
            ->assertJsonPath('server_revision', 1)
            ->assertJsonPath('payload.app_color_index', 2)
            ->assertJsonPath('payload.video_resolution', 3);

        Auth::forgetGuards();
        $operation['payload']['theme_mode'] = 'dark';
        $this->withToken($account['token'])
            ->postJson('/api/v1/sync/account-state', $operation)
            ->assertStatus(409)
            ->assertJsonPath('code', 'operation_id_reused');

        $this->assertDatabaseCount('user_account_state_operations', 1);
        $this->assertDatabaseHas('user_account_state_documents', [
            'user_id' => $account['id'],
            'collection' => 'account_preferences',
            'revision' => 1,
        ]);
    }

    public function test_account_state_is_private_and_rejects_device_ids_and_credentials(): void
    {
        $first = $this->registerAccount();

        $this->withToken($first['token'])
            ->postJson('/api/v1/sync/account-state', [
                'collection' => 'manga_state',
                'base_revision' => 0,
                'operation_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
                'payload' => [
                    'schema_version' => 1,
                    'progress' => [
                        'chapter-1' => [
                            'anilist_id' => 123,
                            'sourceId' => 991,
                            'page_index' => 5,
                        ],
                    ],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'invalid_account_state_payload');

        Auth::forgetGuards();
        $this->withToken($first['token'])
            ->postJson('/api/v1/sync/account-state', [
                'collection' => 'manga_state',
                'base_revision' => 0,
                'operation_id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
                'payload' => [
                    'schema_version' => 1,
                    'progress' => [
                        '123::chapter-1' => [
                            'anilistId' => 123,
                            'chapterUrl' => 'https://manga.example.test/chapter-1',
                            'pageIndex' => 5,
                            'updatedAtUtc' => 1766620800000,
                        ],
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('server_revision', 1);

        Auth::forgetGuards();
        $second = $this->registerAccount();
        $this->withToken($second['token'])
            ->postJson('/api/v1/sync/account-state', [
                'collection' => 'manga_state',
                'since_revision' => 0,
            ])
            ->assertOk()
            ->assertJsonPath('server_revision', 0)
            ->assertJsonPath('payload', []);

        $this->assertDatabaseCount('user_account_state_documents', 2);
        $this->assertDatabaseCount('user_account_state_operations', 1);
        $this->assertDatabaseHas('user_account_state_operations', [
            'user_id' => $first['id'],
            'collection' => 'manga_state',
            'operation_id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
        ]);
    }

    public function test_upload_only_merges_missing_local_fields_without_returning_or_overwriting_remote_preferences(): void
    {
        $account = $this->registerAccount();

        $this->withToken($account['token'])
            ->postJson('/api/v1/sync/account-state', [
                'collection' => 'account_preferences',
                'base_revision' => 0,
                'operation_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
                'payload' => [
                    'schema_version' => 1,
                    'theme_mode' => 'amoled',
                    'app_language' => 'ar',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('server_revision', 1);

        Auth::forgetGuards();
        $response = $this->withToken($account['token'])
            ->postJson('/api/v1/sync/account-state', [
                'collection' => 'account_preferences',
                'base_revision' => 0,
                'operation_id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
                'base_payload' => ['schema_version' => 1],
                'payload' => [
                    'schema_version' => 1,
                    'theme_mode' => 'dark',
                    'subtitle_language' => 'en',
                ],
                'upload_only' => true,
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('upload_only', true)
            ->assertJsonPath('conflict', true)
            ->assertJsonPath('payload', null)
            ->assertJsonMissingPath('payload.theme_mode');

        $document = DB::table('user_account_state_documents')
            ->where('user_id', $account['id'])
            ->where('collection', 'account_preferences')
            ->first();
        $payload = json_decode((string) $document->payload, true);

        $this->assertSame('amoled', $payload['theme_mode']);
        $this->assertSame('ar', $payload['app_language']);
        $this->assertSame('en', $payload['subtitle_language']);
        $this->assertSame(2, (int) $document->revision);
        $this->assertSame(2, $response->json('server_revision'));
        $this->assertDatabaseCount('user_account_state_operations', 2);
    }

}
