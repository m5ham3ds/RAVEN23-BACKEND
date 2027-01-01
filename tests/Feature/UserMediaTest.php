<?php

namespace Tests\Feature;

use App\Contracts\Storage\PrivateObjectStorage;
use App\Jobs\DeletePrivateObjectJob;
use App\Models\User;
use App\Models\UserMedia;
use App\Services\Storage\PrivateMediaMigrationJournal;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class UserMediaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'cache.default' => 'array',
            'mail.default' => 'array',
            'queue.default' => 'database',
            'filesystems.private_disk' => 'private_media',
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        Storage::fake('private_media');
        $this->app->forgetInstance(PrivateObjectStorage::class);

        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    private function registerAccount(): array
    {
        $suffix = bin2hex(random_bytes(5));
        $email = 'media-'.$suffix.'@example.test';
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'RAVEN23 Media Test',
            'email' => $email,
            'username' => 'media_'.$suffix,
            'password' => 'Raven-Media-Test-Password-42!',
        ])->assertCreated();

        return [
            'id' => (int) $response->json('user.id'),
            'token' => (string) $response->json('token'),
            'email' => $email,
        ];
    }

    private function pngBytes(): string
    {
        $chunk = static function (string $type, string $payload): string {
            return pack('N', strlen($payload))
                .$type
                .$payload
                .pack('N', crc32($type.$payload));
        };

        return "\x89PNG\r\n\x1a\n"
            .$chunk('IHDR', pack('NNC5', 1, 1, 8, 2, 0, 0, 0))
            .$chunk('IDAT', gzcompress("\x00\x20\x40\x60"))
            .$chunk('IEND', '');
    }

    private function uploadAvatar(string $token): array
    {
        $bytes = $this->pngBytes();
        $response = $this->withToken($token)
            ->post('/api/v1/user/media', [
                'purpose' => 'avatar',
                'file' => UploadedFile::fake()->createWithContent('avatar.png', $bytes),
            ])
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('media.purpose', 'avatar')
            ->assertJsonPath('media.mime_type', 'image/png')
            ->assertJsonPath('media.size_bytes', strlen($bytes));

        return [
            'id' => (string) $response->json('media.id'),
            'url' => (string) $response->json('media.download_url'),
            'temporary_url' => (string) $response->json('media.temporary_download_url'),
            'bytes' => $bytes,
            'media' => UserMedia::query()->findOrFail($response->json('media.id')),
        ];
    }

    public function test_authenticated_owner_can_upload_and_download_a_private_avatar(): void
    {
        $account = $this->registerAccount();
        $uploaded = $this->uploadAvatar($account['token']);

        $this->assertDatabaseHas('user_media', [
            'id' => $uploaded['id'],
            'user_id' => $account['id'],
            'purpose' => 'avatar',
            'mime_type' => 'image/png',
            'size_bytes' => strlen($uploaded['bytes']),
            'checksum_sha256' => hash('sha256', $uploaded['bytes']),
        ]);
        Storage::disk('private_media')->assertExists($uploaded['media']->object_key);
        $this->assertStringContainsString('/'.$uploaded['id'].'.', $uploaded['media']->object_key);

        $download = $this->withToken($account['token'])
            ->get($uploaded['url'])
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('Content-Disposition', 'inline; filename="avatar.png"')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $cacheControl = (string) $download->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertSame($uploaded['bytes'], $download->streamedContent());
    }

    public function test_upload_and_delete_write_ordered_private_media_journal_events_when_enabled(): void
    {
        config(['filesystems.private_media_migration_journal_enabled' => true]);

        $account = $this->registerAccount();
        $uploaded = $this->uploadAvatar($account['token']);
        $this->assertDatabaseHas('private_media_migration_events', [
            'revision' => 1,
            'media_id' => $uploaded['id'],
            'event_type' => 'upsert',
        ]);

        Queue::fake();
        Auth::forgetGuards();
        $this->withToken($account['token'])
            ->deleteJson('/api/v1/user/media/'.$uploaded['id'])
            ->assertAccepted();

        $events = DB::table('private_media_migration_events')->orderBy('revision')->get();
        $this->assertCount(2, $events);
        $this->assertSame([1, 2], $events->pluck('revision')->map(static fn ($value): int => (int) $value)->all());
        $this->assertSame(['upsert', 'delete'], $events->pluck('event_type')->all());
        $this->assertDatabaseHas('private_media_migration_state', ['id' => 1, 'revision' => 2]);
    }

    public function test_temporary_download_urls_are_signed_owner_bound_and_expire(): void
    {
        $account = $this->registerAccount();
        $uploaded = $this->uploadAvatar($account['token']);

        $this->assertNotSame('', $uploaded['temporary_url']);
        $temporaryDownload = $this->get($uploaded['temporary_url'])
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->assertSame($uploaded['bytes'], $temporaryDownload->streamedContent());

        $tamperedUrl = str_replace(
            '/user/media/'.$account['id'].'/',
            '/user/media/'.($account['id'] + 1).'/',
            $uploaded['temporary_url'],
        );
        $this->get($tamperedUrl)->assertForbidden();

        $this->travel(6)->minutes();
        $this->get($uploaded['temporary_url'])->assertForbidden();
    }

    public function test_account_media_quota_rejects_overflow_before_writing_an_object(): void
    {
        $account = $this->registerAccount();
        $quotaBytes = strlen($this->pngBytes());
        config(['filesystems.user_media_quota_bytes' => $quotaBytes]);

        $uploaded = $this->uploadAvatar($account['token']);
        $objectKey = $uploaded['media']->object_key;

        Auth::forgetGuards();
        $this->withToken($account['token'])
            ->post('/api/v1/user/media', [
                'purpose' => 'attachment',
                'file' => UploadedFile::fake()->createWithContent('overflow.txt', 'x'),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');

        $this->assertDatabaseCount('user_media', 1);
        Storage::disk('private_media')->assertExists($objectKey);
        $this->assertCount(1, Storage::disk('private_media')->allFiles());
    }

    public function test_upload_rejects_unsupported_executable_files_and_oversized_attachments(): void
    {
        $account = $this->registerAccount();

        $this->withToken($account['token'])
            ->post('/api/v1/user/media', [
                'purpose' => 'attachment',
                'file' => UploadedFile::fake()->createWithContent('payload.php', '<?php echo "no";'),
            ])
            ->assertUnprocessable();

        $largePath = tempnam(sys_get_temp_dir(), 'raven23-large-upload-');
        $this->assertNotFalse($largePath);

        $stream = fopen($largePath, 'wb');
        $this->assertIsResource($stream);
        $chunk = str_repeat('x', 64 * 1024);
        $remaining = 10 * 1024 * 1024 + 1;

        try {
            while ($remaining > 0) {
                $length = min(strlen($chunk), $remaining);
                $written = fwrite($stream, substr($chunk, 0, $length));
                $this->assertNotFalse($written);
                $this->assertGreaterThan(0, $written);
                $remaining -= $written;
            }
        } finally {
            fclose($stream);
        }

        try {
            $this->withToken($account['token'])
                ->post('/api/v1/user/media', [
                    'purpose' => 'attachment',
                    'file' => new UploadedFile($largePath, 'large.txt', 'text/plain', null, true),
                ])
                ->assertUnprocessable();
        } finally {
            @unlink($largePath);
        }

        $this->assertDatabaseCount('user_media', 0);
    }

    public function test_user_cannot_read_or_delete_another_accounts_media(): void
    {
        $owner = $this->registerAccount();
        $other = $this->registerAccount();
        $uploaded = $this->uploadAvatar($owner['token']);

        Auth::forgetGuards();
        $this->withToken($other['token'])
            ->getJson('/api/v1/user/media/'.$uploaded['id'])
            ->assertNotFound();

        Auth::forgetGuards();
        $this->withToken($other['token'])
            ->deleteJson('/api/v1/user/media/'.$uploaded['id'])
            ->assertNotFound();

        $this->assertDatabaseHas('user_media', ['id' => $uploaded['id'], 'user_id' => $owner['id']]);
        Storage::disk('private_media')->assertExists($uploaded['media']->object_key);
    }

    public function test_media_upload_and_download_require_authentication(): void
    {
        $this->withHeader('Accept', 'application/json')->post('/api/v1/user/media', [
            'purpose' => 'attachment',
            'file' => UploadedFile::fake()->createWithContent('notes.txt', 'private notes'),
        ])->assertUnauthorized();

        $this->getJson('/api/v1/user/media/00000000-0000-4000-8000-000000000000')
            ->assertUnauthorized();
    }

    public function test_attachment_upload_is_private_and_metadata_is_included_in_account_export(): void
    {
        $account = $this->registerAccount();
        $response = $this->withToken($account['token'])
            ->post('/api/v1/user/media', [
                'purpose' => 'attachment',
                'file' => UploadedFile::fake()->createWithContent('notes.txt', "private notes\n"),
            ])
            ->assertCreated()
            ->assertJsonPath('media.purpose', 'attachment')
            ->assertJsonPath('media.mime_type', 'text/plain');

        $media = UserMedia::query()->findOrFail($response->json('media.id'));
        Storage::disk('private_media')->assertExists($media->object_key);

        Auth::forgetGuards();
        $export = $this->withToken($account['token'])
            ->getJson('/api/v1/user/data-export')
            ->assertOk()
            ->assertJsonCount(1, 'data.media')
            ->assertJsonPath('data.media.0.id', $media->getKey())
            ->assertJsonPath('data.media.0.original_name', 'notes.txt');

        $this->assertStringNotContainsString($media->object_key, $export->getContent());
    }

    public function test_file_deletion_is_owner_scoped_and_runs_as_an_encrypted_after_commit_job(): void
    {
        $account = $this->registerAccount();
        $uploaded = $this->uploadAvatar($account['token']);
        $objectKey = $uploaded['media']->object_key;

        Queue::fake();
        Auth::forgetGuards();
        $this->withToken($account['token'])
            ->deleteJson('/api/v1/user/media/'.$uploaded['id'])
            ->assertAccepted()
            ->assertJsonPath('deletion_queued', true);

        $this->assertDatabaseMissing('user_media', ['id' => $uploaded['id']]);
        Storage::disk('private_media')->assertExists($objectKey);
        Queue::assertPushed(DeletePrivateObjectJob::class, function (DeletePrivateObjectJob $job) use ($objectKey): bool {
            return $job->objectKey === $objectKey
                && $job instanceof ShouldBeEncrypted
                && $job->afterCommit;
        });

        Queue::pushed(DeletePrivateObjectJob::class)->first()->handle(app(PrivateObjectStorage::class), app(PrivateMediaMigrationJournal::class));
        Storage::disk('private_media')->assertMissing($objectKey);
    }

    public function test_database_worker_executes_private_media_cleanup_and_job_is_idempotent(): void
    {
        $account = $this->registerAccount();
        $uploaded = $this->uploadAvatar($account['token']);
        $objectKey = $uploaded['media']->object_key;

        Storage::disk('private_media')->assertExists($objectKey);
        Auth::forgetGuards();
        $this->withToken($account['token'])
            ->deleteJson('/api/v1/user/media/'.$uploaded['id'])
            ->assertAccepted()
            ->assertJsonPath('deletion_queued', true);

        $this->assertDatabaseMissing('user_media', ['id' => $uploaded['id']]);
        $this->assertDatabaseCount('jobs', 1);
        $payload = (string) DB::table('jobs')->value('payload');
        $this->assertStringNotContainsString($objectKey, $payload);

        $exitCode = Artisan::call('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--queue' => 'default',
            '--sleep' => 0,
            '--tries' => 1,
            '--timeout' => 10,
            '--quiet' => true,
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        Storage::disk('private_media')->assertMissing($objectKey);

        // A repeated cleanup is a successful no-op for an already-missing object.
        (new DeletePrivateObjectJob($objectKey))->handle(app(PrivateObjectStorage::class), app(PrivateMediaMigrationJournal::class));
        Storage::disk('private_media')->assertMissing($objectKey);
    }

    public function test_account_deletion_queues_cleanup_and_journals_every_media_deletion(): void
    {
        config(['filesystems.private_media_migration_journal_enabled' => true]);

        $account = $this->registerAccount();
        $firstUpload = $this->uploadAvatar($account['token']);
        $secondUpload = $this->uploadAvatar($account['token']);
        $mediaIds = [
            $firstUpload['id'],
            $secondUpload['id'],
        ];
        $objectKeys = [
            $firstUpload['media']->object_key,
            $secondUpload['media']->object_key,
        ];

        Queue::fake();
        Auth::forgetGuards();
        $this->withToken($account['token'])
            ->deleteJson('/api/v1/user/account')
            ->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $account['id']]);
        foreach ($mediaIds as $mediaId) {
            $this->assertDatabaseMissing('user_media', ['id' => $mediaId]);
        }

        $events = DB::table('private_media_migration_events')
            ->orderBy('revision')
            ->get();

        $this->assertSame(
            [1, 2, 3, 4],
            $events->pluck('revision')->map(static fn ($value): int => (int) $value)->all(),
        );
        $this->assertSame(
            ['upsert', 'upsert', 'delete', 'delete'],
            $events->pluck('event_type')->all(),
        );
        $this->assertSame(
            collect($mediaIds)->sort()->values()->all(),
            $events->where('event_type', 'delete')->pluck('media_id')->sort()->values()->all(),
        );
        $this->assertDatabaseHas('private_media_migration_state', ['id' => 1, 'revision' => 4]);

        foreach ($objectKeys as $objectKey) {
            Queue::assertPushed(
                DeletePrivateObjectJob::class,
                fn (DeletePrivateObjectJob $job): bool => $job->objectKey === $objectKey,
            );
        }
        Queue::assertPushedTimes(DeletePrivateObjectJob::class, 2);
    }

    public function test_orphan_cleanup_is_dry_run_by_default_and_apply_requires_operator_opt_in(): void
    {
        $account = $this->registerAccount();
        $owner = User::query()->findOrFail($account['id']);
        $trackedKey = 'users/'.$account['id'].'/media/'.Str::uuid().'.txt';
        $orphanKey = 'users/'.$account['id'].'/media/'.Str::uuid().'.txt';

        $owner->media()->create([
            'id' => (string) Str::uuid(),
            'purpose' => 'attachment',
            'object_key' => $trackedKey,
            'original_name' => 'tracked.txt',
            'mime_type' => 'text/plain',
            'size_bytes' => 7,
            'checksum_sha256' => hash('sha256', 'tracked'),
        ]);

        $oldTimestamp = now()->subDays(2)->timestamp;
        $storage = \Mockery::mock(PrivateObjectStorage::class);
        $storage->shouldReceive('listObjects')
            ->with('users')
            ->twice()
            ->andReturn([
                ['key' => $trackedKey, 'last_modified' => $oldTimestamp],
                ['key' => $orphanKey, 'last_modified' => $oldTimestamp],
            ]);
        $this->app->instance(PrivateObjectStorage::class, $storage);
        config([
            'filesystems.private_media_orphan_cleanup_enabled' => false,
            'filesystems.private_media_orphan_grace_seconds' => 86400,
            'filesystems.private_media_orphan_batch_limit' => 100,
        ]);

        Queue::fake();
        $this->artisan('media:cleanup-orphans')->assertExitCode(0);
        Queue::assertNothingPushed();

        $this->artisan('media:cleanup-orphans', ['--apply' => true])->assertExitCode(1);
        Queue::assertNothingPushed();

        config(['filesystems.private_media_orphan_cleanup_enabled' => true]);
        $this->artisan('media:cleanup-orphans', ['--apply' => true])->assertExitCode(0);

        Queue::assertPushed(DeletePrivateObjectJob::class, fn (DeletePrivateObjectJob $job): bool => $job->objectKey === $orphanKey);
        Queue::assertNotPushed(DeletePrivateObjectJob::class, fn (DeletePrivateObjectJob $job): bool => $job->objectKey === $trackedKey);
        Queue::assertPushedTimes(DeletePrivateObjectJob::class, 1);
        $this->assertDatabaseHas('user_media', [
            'user_id' => $account['id'],
            'object_key' => $trackedKey,
        ]);
    }

    public function test_private_storage_disk_is_not_the_public_symbolic_link_target(): void
    {
        $this->assertSame(storage_path('app/private/media'), config('filesystems.disks.private_media.root'));
        $this->assertFalse((bool) config('filesystems.disks.private_media.serve', true));
        $this->assertSame('private', config('filesystems.disks.private_media.visibility'));
        $this->assertSame(storage_path('app/public'), config('filesystems.links')[public_path('storage')]);
    }
}
