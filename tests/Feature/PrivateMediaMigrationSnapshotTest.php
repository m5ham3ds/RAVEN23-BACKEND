<?php

namespace Tests\Feature;

use App\Contracts\Storage\PrivateObjectStorage;
use App\Jobs\DeletePrivateObjectJob;
use App\Models\User;
use App\Models\UserMedia;
use App\Services\Storage\PrivateMediaMigrationJournal;
use App\Services\Storage\PrivateMediaMigrationManifestBuilder;
use App\Services\Storage\PrivateMediaMigrationSnapshotService;
use App\Services\Storage\PrivateMediaMigrationVerifier;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class PrivateMediaMigrationSnapshotTest extends TestCase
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
            'filesystems.private_media_migration_journal_enabled' => true,
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        Storage::fake('private_media');
        Storage::fake('migration_destination');
        $this->app->forgetInstance(PrivateObjectStorage::class);

        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    private function createOwner(): User
    {
        $suffix = bin2hex(random_bytes(5));

        return User::create([
            'name' => 'RAVEN23 Migration Fixture',
            'email' => 'migration-'.$suffix.'@example.test',
            'username' => 'migration_'.$suffix,
            'password' => 'Raven-Migration-Test-Password-42!',
        ]);
    }

    private function createMedia(User $owner, string $contents): UserMedia
    {
        $mediaId = (string) Str::uuid();
        $objectKey = sprintf('users/%d/media/%s.txt', $owner->getKey(), $mediaId);

        Storage::disk('private_media')->put($objectKey, $contents, ['visibility' => 'private']);

        $media = new UserMedia([
            'purpose' => 'attachment',
            'object_key' => $objectKey,
            'original_name' => 'synthetic-attachment.txt',
            'mime_type' => 'text/plain',
            'size_bytes' => strlen($contents),
            'checksum_sha256' => hash('sha256', $contents),
        ]);
        $media->setAttribute('id', $mediaId);
        $owner->media()->save($media);

        DB::transaction(fn () => app(PrivateMediaMigrationJournal::class)->recordUpsert($media));

        return $media;
    }

    public function test_consistent_snapshot_verifies_metadata_bytes_and_publishes_counts_only(): void
    {
        $media = $this->createMedia($this->createOwner(), "synthetic snapshot bytes\n");

        $result = app(PrivateMediaMigrationSnapshotService::class)->capture();
        $report = $result['report'];
        $snapshot = $result['snapshot'];

        $this->assertSame('passed', $report['status']);
        $this->assertSame(1, $report['snapshot_revision']);
        $this->assertSame(1, $report['metadata_count']);
        $this->assertSame(1, $report['object_count']);
        $this->assertSame(1, $report['source_verified_count']);
        $this->assertSame(0, $report['missing_object_count']);
        $this->assertSame(0, $report['orphan_object_count']);
        $this->assertSame(0, $report['pending_delete_jobs_count']);
        $this->assertNotNull($snapshot);
        $this->assertSame(1, count($snapshot['records']));
        $this->assertSame($media->object_key, $snapshot['records'][0]['object_key']);
        $this->assertSame($media->original_name, $snapshot['records'][0]['original_name']);
        $this->assertSame($media->created_at->toDateTimeString(), $snapshot['records'][0]['created_at']);
        $this->assertSame($media->updated_at->toDateTimeString(), $snapshot['records'][0]['updated_at']);

        $manifest = app(PrivateMediaMigrationManifestBuilder::class)->buildBatch($snapshot);
        $manifestRow = $manifest['objects'][0];
        $this->assertSame($media->object_key, $manifestRow['source_key']);
        $this->assertSame($media->original_name, $manifestRow['original_name']);
        $this->assertSame($media->created_at->toDateTimeString(), $manifestRow['created_at']);
        $this->assertSame($media->updated_at->toDateTimeString(), $manifestRow['updated_at']);
        $this->assertSame('passed', app(PrivateMediaMigrationVerifier::class)->validateManifest($manifest)['status']);

        $json = json_encode($report, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($media->object_key, $json);
        $this->assertStringNotContainsString((string) $media->getKey(), $json);
        $this->assertStringNotContainsString($media->checksum_sha256, $json);
        $this->assertStringNotContainsString($media->original_name, $json);
        $this->assertStringNotContainsString('"user_id"', $json);
        $this->assertStringNotContainsString('"owner_id"', $json);
        $this->assertArrayNotHasKey('records', $report);
    }

    public function test_snapshot_fails_closed_while_private_delete_jobs_are_pending(): void
    {
        $media = $this->createMedia($this->createOwner(), 'pending delete bytes');

        DeletePrivateObjectJob::dispatch($media->object_key);

        $result = app(PrivateMediaMigrationSnapshotService::class)->capture();

        $this->assertSame('blocked', $result['report']['status']);
        $this->assertSame(1, $result['report']['pending_delete_jobs_count']);
        $this->assertSame(1, $result['report']['error_counts']['PENDING_PRIVATE_DELETE_JOBS']);
        $this->assertNull($result['snapshot']);
        Storage::disk('private_media')->assertExists($media->object_key);
    }

    public function test_snapshot_and_ordered_delta_replay_preserve_upload_and_delete_after_watermark(): void
    {
        $owner = $this->createOwner();
        $first = $this->createMedia($owner, 'initial synthetic media');
        $snapshotResult = app(PrivateMediaMigrationSnapshotService::class)->capture();
        $snapshot = $snapshotResult['snapshot'];

        $this->assertNotNull($snapshot);
        $this->assertSame(1, $snapshot['revision']);

        $initialBytes = Storage::disk('private_media')->get($first->object_key);
        Storage::disk('migration_destination')->put(
            $first->object_key,
            $initialBytes,
            ['visibility' => 'private'],
        );

        $second = $this->createMedia($owner, 'new synthetic upload');

        DB::transaction(function () use ($first): void {
            $locked = UserMedia::query()
                ->whereKey($first->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $journal = app(PrivateMediaMigrationJournal::class);
            $journal->lockAndGetRevision();
            $journal->recordDelete($locked, 'user_delete');
            DeletePrivateObjectJob::dispatch($locked->object_key);
            $locked->delete();
        });

        $pendingDelta = app(PrivateMediaMigrationSnapshotService::class)->captureDelta($snapshot['revision']);

        $this->assertSame('pending', $pendingDelta['report']['status']);
        $this->assertSame(2, $pendingDelta['report']['event_count']);
        $this->assertSame(1, $pendingDelta['report']['upsert_count']);
        $this->assertSame(1, $pendingDelta['report']['delete_count']);
        $this->assertSame(1, $pendingDelta['report']['pending_delete_jobs_count']);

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
        Storage::disk('private_media')->assertMissing($first->object_key);

        $delta = app(PrivateMediaMigrationSnapshotService::class)->captureDelta($snapshot['revision']);
        $this->assertSame('passed', $delta['report']['status']);
        $this->assertSame(0, $delta['report']['pending_delete_jobs_count']);
        $this->assertSame([2, 3], array_map(
            static fn (array $event): int => (int) $event['revision'],
            $delta['events'],
        ));

        foreach ($delta['events'] as $event) {
            if ($event['event_type'] === 'delete') {
                Storage::disk('migration_destination')->delete($event['object_key']);

                continue;
            }

            $bytes = Storage::disk('private_media')->get($event['object_key']);
            $this->assertIsString($bytes);
            Storage::disk('migration_destination')->put(
                $event['object_key'],
                $bytes,
                ['visibility' => 'private'],
            );
        }

        Storage::disk('migration_destination')->assertMissing($first->object_key);
        Storage::disk('migration_destination')->assertExists($second->object_key);
        $this->assertSame(
            'new synthetic upload',
            Storage::disk('migration_destination')->get($second->object_key),
        );

        $reportJson = json_encode($delta['report'], JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($first->object_key, $reportJson);
        $this->assertStringNotContainsString($second->object_key, $reportJson);
        $this->assertStringNotContainsString((string) $first->getKey(), $reportJson);
        $this->assertStringNotContainsString($second->original_name, $reportJson);
        $this->assertStringNotContainsString($second->checksum_sha256, $reportJson);
    }

    public function test_delta_rejects_a_missing_journal_revision(): void
    {
        $owner = $this->createOwner();
        $first = $this->createMedia($owner, 'first event');
        $this->createMedia($owner, 'second event');

        DB::table('private_media_migration_events')->where('revision', 2)->delete();

        $delta = app(PrivateMediaMigrationSnapshotService::class)->captureDelta(0);

        $this->assertSame('blocked', $delta['report']['status']);
        $this->assertSame(1, $delta['report']['error_counts']['JOURNAL_REVISION_GAP']);
        $this->assertStringNotContainsString($first->object_key, json_encode($delta['report'], JSON_THROW_ON_ERROR));
    }

    public function test_journal_revision_and_event_roll_back_with_the_owning_database_transaction(): void
    {
        $media = $this->createMedia($this->createOwner(), 'rollback baseline');
        DB::table('private_media_migration_events')->delete();
        DB::table('private_media_migration_state')->where('id', 1)->update(['revision' => 0]);

        try {
            DB::transaction(function () use ($media): void {
                app(PrivateMediaMigrationJournal::class)->recordUpsert($media);

                throw new RuntimeException('synthetic transaction rollback');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame('synthetic transaction rollback', $exception->getMessage());
        }

        $this->assertDatabaseCount('private_media_migration_events', 0);
        $this->assertDatabaseHas('private_media_migration_state', [
            'id' => 1,
            'revision' => 0,
        ]);
    }
}
