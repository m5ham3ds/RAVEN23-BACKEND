<?php

namespace Tests\Integration;

use App\Contracts\Storage\PrivateObjectStorage;
use App\Jobs\DeletePrivateObjectJob;
use App\Models\User;
use App\Models\UserMedia;
use App\Services\Storage\FilesystemPrivateObjectStorage;
use App\Services\Storage\PrivateMediaMigrationJournal;
use App\Services\Storage\PrivateMediaMigrationSnapshotService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class PostgresPrivateMediaMigrationJournalTest extends TestCase
{
    private array $createdUsers = [];

    private array $createdQueueJobIds = [];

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
            'database.connections.pgsql.sslmode' => 'disable',
            'queue.default' => 'database',
            'queue.connections.database.connection' => 'pgsql',
            'queue.failed.database' => 'pgsql',
            'filesystems.private_disk' => 'private_media',
            'filesystems.private_media_migration_journal_enabled' => true,
        ]);

        DB::purge('pgsql');
        DB::setDefaultConnection('pgsql');
        Storage::fake('private_media');
        Storage::fake('migration_destination');
        $this->app->forgetInstance(PrivateObjectStorage::class);

        $this->assertSame('pgsql', DB::connection()->getDriverName());
        DB::connection()->selectOne('select 1');
        $this->assertDatabaseHas('private_media_migration_state', ['id' => 1]);
    }

    public function test_postgresql_snapshot_and_delta_preserve_ordered_upload_and_delete_events(): void
    {
        $owner = $this->createOwner();
        $revisionBeforeSnapshot = (int) DB::table('private_media_migration_state')->where('id', 1)->value('revision');
        $first = $this->createMedia($owner, 'initial PostgreSQL media');
        $snapshotResult = app(PrivateMediaMigrationSnapshotService::class)->capture();
        $snapshot = $snapshotResult['snapshot'];

        $this->assertSame('passed', $snapshotResult['report']['status']);
        $this->assertSame($revisionBeforeSnapshot + 1, $snapshotResult['report']['snapshot_revision']);
        $this->assertNotNull($snapshot);
        $this->assertSame($revisionBeforeSnapshot + 1, $snapshot['revision']);
        $this->assertCount(1, $snapshot['records']);

        $second = $this->createMedia($owner, 'new PostgreSQL upload');
        $jobsBefore = (int) (DB::table('jobs')->max('id') ?? 0);

        DB::transaction(function () use ($owner, $first): void {
            $lockedOwner = User::query()
                ->lockForUpdate()
                ->findOrFail($owner->getKey());

            $journal = app(PrivateMediaMigrationJournal::class);
            $journal->lockAndGetRevision();

            $lockedMedia = $lockedOwner->media()
                ->whereKey($first->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $journal->recordDelete($lockedMedia, 'user_delete');
            DeletePrivateObjectJob::dispatch($lockedMedia->object_key);
            $lockedMedia->delete();
        });

        $queuedJob = DB::table('jobs')
            ->where('id', '>', $jobsBefore)
            ->orderByDesc('id')
            ->get()
            ->first(function (object $job): bool {
                $payload = json_decode((string) $job->payload, true);

                return is_array($payload)
                    && ($payload['displayName'] ?? null) === DeletePrivateObjectJob::class;
            });

        $this->assertNotNull($queuedJob, 'The delete event must be represented by a durable database queue job.');
        $this->createdQueueJobIds[] = (int) $queuedJob->id;

        $pendingDelta = app(PrivateMediaMigrationSnapshotService::class)->captureDelta($snapshot['revision']);

        $this->assertSame('pending', $pendingDelta['report']['status']);
        $this->assertSame(2, $pendingDelta['report']['event_count']);
        $this->assertSame(1, $pendingDelta['report']['upsert_count']);
        $this->assertSame(1, $pendingDelta['report']['delete_count']);
        $this->assertSame(1, $pendingDelta['report']['pending_delete_jobs_count']);
        $this->assertSame(
            [$snapshot['revision'] + 1, $snapshot['revision'] + 2],
            array_map(
                static fn (array $event): int => (int) $event['revision'],
                $pendingDelta['events'],
            ),
        );

        $deleteJob = new DeletePrivateObjectJob($first->object_key);
        $deleteJob->handle(
            app(PrivateObjectStorage::class),
            app(PrivateMediaMigrationJournal::class),
        );
        DB::table('jobs')->where('id', $queuedJob->id)->delete();

        Storage::disk('private_media')->assertMissing($first->object_key);
        Storage::disk('private_media')->assertExists($second->object_key);

        $delta = app(PrivateMediaMigrationSnapshotService::class)->captureDelta($snapshot['revision']);

        $this->assertSame('passed', $delta['report']['status']);
        $this->assertSame(0, $delta['report']['pending_delete_jobs_count']);
        $this->assertSame($snapshot['revision'] + 2, $delta['report']['current_revision']);

        $destination = new FilesystemPrivateObjectStorage(Storage::disk('migration_destination'));
        $source = app(PrivateObjectStorage::class);

        foreach ($delta['events'] as $event) {
            if ($event['event_type'] === 'delete') {
                $destination->delete($event['object_key']);

                continue;
            }

            $bytes = $source->get($event['object_key']);
            $this->assertIsString($bytes);
            $this->assertSame((int) $event['size_bytes'], strlen($bytes));
            $this->assertSame($event['checksum_sha256'], hash('sha256', $bytes));
            $destination->put($event['object_key'], $bytes);
        }

        Storage::disk('migration_destination')->assertMissing($first->object_key);
        Storage::disk('migration_destination')->assertExists($second->object_key);
        $this->assertSame(
            'new PostgreSQL upload',
            Storage::disk('migration_destination')->get($second->object_key),
        );
        $this->assertSame('private', Storage::disk('migration_destination')->getVisibility($second->object_key));

        $reportJson = json_encode($delta['report'], JSON_THROW_ON_ERROR);
        foreach ([
            $first->object_key,
            $second->object_key,
            (string) $owner->getKey(),
            (string) $first->getKey(),
            (string) $second->getKey(),
            $first->checksum_sha256,
            $second->checksum_sha256,
            $second->original_name,
        ] as $privateValue) {
            $this->assertStringNotContainsString($privateValue, $reportJson);
        }
    }

    public function test_postgresql_journal_revision_and_event_roll_back_with_the_metadata_transaction(): void
    {
        $owner = $this->createOwner();
        $media = $this->createMedia($owner, 'rollback-safe PostgreSQL media');
        $revisionBefore = (int) DB::table('private_media_migration_state')->where('id', 1)->value('revision');
        $eventsBefore = (int) DB::table('private_media_migration_events')->count();

        try {
            DB::transaction(function () use ($media): void {
                $owner = User::query()
                    ->whereKey($media->user_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $journal = app(PrivateMediaMigrationJournal::class);
                $journal->lockAndGetRevision();

                $locked = $owner->media()
                    ->whereKey($media->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                $journal->recordDelete($locked, 'user_delete');
                $locked->delete();

                throw new RuntimeException('synthetic PostgreSQL journal rollback');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame('synthetic PostgreSQL journal rollback', $exception->getMessage());
        }

        $this->assertDatabaseHas('user_media', [
            'id' => $media->getKey(),
            'user_id' => $owner->getKey(),
            'object_key' => $media->object_key,
        ]);
        $this->assertDatabaseHas('private_media_migration_state', [
            'id' => 1,
            'revision' => $revisionBefore,
        ]);
        $this->assertSame($eventsBefore, (int) DB::table('private_media_migration_events')->count());
        Storage::disk('private_media')->assertExists($media->object_key);
    }

    private function createOwner(): User
    {
        $suffix = bin2hex(random_bytes(6));
        $user = User::create([
            'name' => 'RAVEN23 PostgreSQL migration journal fixture',
            'email' => 'raven-journal-'.$suffix.'@example.test',
            'username' => 'journal_pg_'.$suffix,
            'password' => 'Raven-Postgres-Journal-Password-42!',
        ]);

        $this->createdUsers[] = (int) $user->getKey();

        return $user;
    }

    private function createMedia(User $owner, string $contents): UserMedia
    {
        $mediaId = (string) Str::uuid();
        $objectKey = sprintf('users/%d/media/%s.txt', $owner->getKey(), $mediaId);
        Storage::disk('private_media')->put($objectKey, $contents, ['visibility' => 'private']);

        return DB::transaction(function () use ($owner, $mediaId, $objectKey, $contents): UserMedia {
            $lockedOwner = User::query()
                ->lockForUpdate()
                ->findOrFail($owner->getKey());

            $journal = app(PrivateMediaMigrationJournal::class);
            $journal->lockAndGetRevision();

            $media = new UserMedia([
                'purpose' => 'attachment',
                'object_key' => $objectKey,
                'original_name' => 'synthetic-postgres-attachment.txt',
                'mime_type' => 'text/plain',
                'size_bytes' => strlen($contents),
                'checksum_sha256' => hash('sha256', $contents),
            ]);
            $media->setAttribute('id', $mediaId);
            $lockedOwner->media()->save($media);
            $journal->recordUpsert($media);

            return $media->fresh();
        });
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->createdQueueJobIds) as $jobId) {
            try {
                DB::table('jobs')->where('id', $jobId)->delete();
            } catch (\Throwable) {
                // Preserve the original test failure; cleanup is best-effort.
            }
        }

        foreach (array_reverse($this->createdUsers) as $userId) {
            try {
                DB::table('users')->where('id', $userId)->delete();
            } catch (\Throwable) {
                // Foreign keys cascade media metadata; cleanup is best-effort.
            }
        }

        parent::tearDown();
    }
}
