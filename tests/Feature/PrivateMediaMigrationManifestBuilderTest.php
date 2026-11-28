<?php

namespace Tests\Feature;

use App\Services\Storage\PrivateMediaMigrationManifestBuilder;
use App\Services\Storage\PrivateMediaMigrationVerifier;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

class PrivateMediaMigrationManifestBuilderTest extends TestCase
{
    private PrivateMediaMigrationManifestBuilder $builder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->builder = new PrivateMediaMigrationManifestBuilder;
    }

    public function test_builds_a_manifest_with_complete_metadata_and_a_validated_private_report(): void
    {
        $record = $this->record(42, 'preserve-this-synthetic-attachment.txt');
        $snapshot = $this->snapshot([$record]);

        $manifest = $this->builder->buildBatch($snapshot);
        $row = $manifest['objects'][0];
        $report = (new PrivateMediaMigrationVerifier)->validateManifest($manifest);

        $this->assertSame($snapshot['snapshot_id'], $manifest['snapshot_id']);
        $this->assertSame($snapshot['revision'], $manifest['snapshot_revision']);
        $this->assertSame(0, $manifest['batch_offset']);
        $this->assertSame(1, $manifest['snapshot_record_count']);
        $this->assertSame($record['media_id'], $row['media_id']);
        $this->assertSame(42, $row['source_owner_id']);
        $this->assertSame(42, $row['destination_owner_id']);
        $this->assertSame($record['object_key'], $row['source_key']);
        $this->assertSame($record['object_key'], $row['destination_key']);
        $this->assertSame($record['original_name'], $row['original_name']);
        $this->assertSame($record['created_at'], $row['created_at']);
        $this->assertSame($record['updated_at'], $row['updated_at']);
        $this->assertSame($record['size_bytes'], $row['expected_size_bytes']);
        $this->assertSame($record['checksum_sha256'], $row['expected_sha256']);
        $this->assertSame('passed', $report['status']);

        $reportJson = json_encode($report, JSON_THROW_ON_ERROR);
        foreach ([$record['media_id'], $record['object_key'], $record['original_name'], $record['checksum_sha256']] as $privateValue) {
            $this->assertStringNotContainsString($privateValue, $reportJson);
        }
        $this->assertArrayNotHasKey('objects', $report);
    }

    public function test_builds_explicit_many_to_one_owner_mapping_without_colliding_media_keys(): void
    {
        $first = $this->record(42, 'first-guest-media.txt');
        $second = $this->record(84, 'second-guest-media.txt');
        $snapshot = $this->snapshot([$first, $second]);

        $manifest = $this->builder->buildBatch($snapshot, [
            42 => 73,
            84 => 73,
        ]);

        $this->assertCount(2, $manifest['objects']);
        $this->assertSame(73, $manifest['objects'][0]['destination_owner_id']);
        $this->assertSame(73, $manifest['objects'][1]['destination_owner_id']);
        $this->assertStringStartsWith('users/73/', $manifest['objects'][0]['destination_key']);
        $this->assertStringStartsWith('users/73/', $manifest['objects'][1]['destination_key']);
        $this->assertNotSame(
            $manifest['objects'][0]['destination_key'],
            $manifest['objects'][1]['destination_key'],
        );
        $this->assertSame('passed', (new PrivateMediaMigrationVerifier)->validateManifest($manifest)['status']);
    }

    public function test_builds_bounded_manifest_batches_and_resumes_at_the_requested_offset(): void
    {
        $records = [];
        for ($index = 0; $index < 501; $index++) {
            $records[] = $this->record(42, 'synthetic-batch-item-'.$index.'.txt');
        }

        $snapshot = $this->snapshot($records);
        $first = $this->builder->buildBatch($snapshot, [], 0, 500);
        $second = $this->builder->buildBatch($snapshot, [], 500, 500);

        $this->assertCount(500, $first['objects']);
        $this->assertCount(1, $second['objects']);
        $this->assertSame($snapshot['snapshot_id'], $first['snapshot_id']);
        $this->assertSame($snapshot['snapshot_id'], $second['snapshot_id']);
        $this->assertSame($snapshot['revision'], $second['snapshot_revision']);
        $this->assertSame(500, $second['batch_offset']);
        $this->assertSame(501, $second['snapshot_record_count']);
        $this->assertSame($records[500]['media_id'], $second['objects'][0]['media_id']);

        $verifier = new PrivateMediaMigrationVerifier;
        $this->assertSame('passed', $verifier->validateManifest($first)['status']);
        $this->assertSame('passed', $verifier->validateManifest($second)['status']);
    }

    public function test_rejects_unknown_owner_mapping_and_invalid_snapshot_key_owner_pair(): void
    {
        $record = $this->record(42, 'synthetic-account-media.txt');
        $snapshot = $this->snapshot([$record]);

        try {
            $this->builder->buildBatch($snapshot, [99 => 73]);
            $this->fail('An owner mapping not present in the snapshot must be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('The private media destination owner map is invalid.', $exception->getMessage());
        }

        $record['object_key'] = 'users/84/media/'.$record['media_id'].'.txt';

        $this->expectException(InvalidArgumentException::class);
        $this->builder->buildBatch($this->snapshot([$record]));
    }

    public function test_rejects_incomplete_metadata_invalid_timestamps_and_invalid_batch_ranges(): void
    {
        $record = $this->record(42, 'incomplete-synthetic-record.txt');
        unset($record['original_name']);

        try {
            $this->builder->buildBatch($this->snapshot([$record]));
            $this->fail('A record without its original filename must be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('The private media snapshot record field set is invalid.', $exception->getMessage());
        }

        $invalidTimestamp = $this->record(42, 'invalid-timestamp.txt');
        $invalidTimestamp['created_at'] = '2026-02-31 18:00:00';

        try {
            $this->builder->buildBatch($this->snapshot([$invalidTimestamp]));
            $this->fail('An invalid calendar date must be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('The private media snapshot record is invalid.', $exception->getMessage());
        }

        $validSnapshot = $this->snapshot([$this->record(42, 'valid-record.txt')]);

        $this->expectException(InvalidArgumentException::class);
        $this->builder->buildBatch($validSnapshot, [], 0, 501);
    }

    public function test_rejects_unapproved_fields_and_duplicate_media_ids_hidden_in_later_batches(): void
    {
        $first = $this->record(42, 'first-batch-record.txt');
        $second = $this->record(42, 'second-batch-record.txt');
        $snapshot = $this->snapshot([$first, $second]);
        $snapshot['records'][1]['download_url'] = 'https://private.invalid/file';

        try {
            $this->builder->buildBatch($snapshot, [], 0, 1);
            $this->fail('Unapproved snapshot fields must be rejected before a batch is built.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('The private media snapshot record field set is invalid.', $exception->getMessage());
        }

        unset($snapshot['records'][1]['download_url']);
        $snapshot['records'][1]['media_id'] = $first['media_id'];
        $snapshot['records'][1]['object_key'] = $first['object_key'];

        $this->expectException(InvalidArgumentException::class);
        $this->builder->buildBatch($snapshot, [], 0, 1);
    }

    private function snapshot(array $records): array
    {
        return [
            'schema_version' => 1,
            'snapshot_id' => (string) Str::uuid(),
            'revision' => 7,
            'records' => $records,
        ];
    }

    private function record(int $ownerId, string $originalName): array
    {
        $mediaId = (string) Str::uuid();
        $contents = 'synthetic-private-media-bytes:'.$originalName;

        return [
            'media_id' => $mediaId,
            'owner_id' => $ownerId,
            'object_key' => sprintf('users/%d/media/%s.txt', $ownerId, $mediaId),
            'original_name' => $originalName,
            'purpose' => 'attachment',
            'mime_type' => 'text/plain',
            'size_bytes' => strlen($contents),
            'checksum_sha256' => hash('sha256', $contents),
            'created_at' => '2026-11-28 18:00:00',
            'updated_at' => '2026-11-28 18:00:00',
        ];
    }
}
