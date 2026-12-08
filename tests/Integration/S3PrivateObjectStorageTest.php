<?php

namespace Tests\Integration;

use App\Contracts\Storage\PrivateObjectStorage;
use App\Services\Storage\FilesystemPrivateObjectStorage;
use App\Services\Storage\PrivateMediaMigrationVerifier;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class S3PrivateObjectStorageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('RAVEN23_S3_INTEGRATION_TESTS') !== 'true') {
            $this->markTestSkipped('The disposable S3-compatible integration service is not enabled.');
        }

        // Exercise config/filesystems.php with the provider-neutral environment
        // variables supplied by CI, rather than rebuilding the S3 disk in the test.
        config([
            'filesystems.private_disk' => 's3',
            'filesystems.disks.s3.visibility' => 'private',
            'filesystems.disks.s3.throw' => true,
            'filesystems.disks.s3.report' => true,
        ]);

        Storage::forgetDisk('s3');
        $this->app->forgetInstance(PrivateObjectStorage::class);
    }

    public function test_private_object_storage_contract_runs_against_an_s3_compatible_endpoint(): void
    {
        $storage = app(PrivateObjectStorage::class);
        $key = 'integration/'.Str::uuid().'.txt';
        $contents = "RAVEN23 S3-compatible integration payload\n";

        $storage->put($key, $contents);

        try {
            $this->assertTrue($storage->exists($key));
            $this->assertSame($contents, $storage->get($key));
            // Object ACL inspection is intentionally unavailable on ACL-less providers.
            // The production bucket/account policy must remain private.

            $objects = iterator_to_array($storage->listObjects('integration'));
            $matching = array_values(array_filter(
                $objects,
                static fn (array $object): bool => $object['key'] === $key,
            ));

            $this->assertCount(1, $matching);
            $this->assertGreaterThan(0, $matching[0]['last_modified']);

            $storage->delete($key);
            $this->assertFalse($storage->exists($key));
            $this->assertNull($storage->get($key));

            // Repeated deletes must remain safe when the object is already gone.
            $storage->delete($key);
            $this->assertFalse($storage->exists($key));
        } finally {
            $storage->delete($key);
        }
    }

    public function test_private_media_migration_verifier_copies_and_reads_back_private_objects_on_s3_compatible_storage(): void
    {
        $sourceDisk = 'migration_source_'.Str::lower(Str::random(8));
        Storage::fake($sourceDisk);

        $source = new FilesystemPrivateObjectStorage(Storage::disk($sourceDisk));
        $destination = app(PrivateObjectStorage::class);
        $mediaId = (string) Str::uuid();
        $sourceKey = sprintf('users/42/media/%s.txt', $mediaId);
        $destinationKey = sprintf('users/73/media/%s.txt', $mediaId);
        $contents = "synthetic S3-compatible migration payload\n";
        $source->put($sourceKey, $contents);

        $manifest = [
            'schema_version' => 1,
            'snapshot_id' => (string) Str::uuid(),
            'snapshot_revision' => 7,
            'batch_offset' => 0,
            'snapshot_record_count' => 1,
            'objects' => [[
                'media_id' => $mediaId,
                'source_owner_id' => 42,
                'destination_owner_id' => 73,
                'source_key' => $sourceKey,
                'destination_key' => $destinationKey,
                'original_name' => 'synthetic-s3-attachment.txt',
                'purpose' => 'attachment',
                'mime_type' => 'text/plain',
                'expected_size_bytes' => strlen($contents),
                'expected_sha256' => hash('sha256', $contents),
                'created_at' => '2026-11-28 18:00:00',
                'updated_at' => '2026-11-28 18:00:00',
            ]],
        ];

        try {
            $report = (new PrivateMediaMigrationVerifier)->copyAndVerify(
                $manifest,
                $source,
                $destination,
            );

            $this->assertSame('passed', $report['status']);
            $this->assertSame(1, $report['source_verified_count']);
            $this->assertSame(1, $report['copied_count']);
            $this->assertTrue($source->exists($sourceKey));
            $this->assertTrue($destination->exists($destinationKey));
            $this->assertSame($contents, $destination->get($destinationKey));
            // The provider-neutral adapter never relies on object ACLs.
        } finally {
            $destination->delete($destinationKey);
        }
    }
}
