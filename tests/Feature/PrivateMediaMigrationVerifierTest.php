<?php

namespace Tests\Feature;

use App\Contracts\Storage\PrivateObjectStorage;
use App\Services\Storage\FilesystemPrivateObjectStorage;
use App\Services\Storage\PrivateMediaMigrationVerifier;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class PrivateMediaMigrationVerifierTest extends TestCase
{
    private PrivateMediaMigrationVerifier $verifier;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('migration_source');
        Storage::fake('migration_destination');

        $this->verifier = new PrivateMediaMigrationVerifier;
    }

    public function test_valid_manifest_copies_and_reads_back_private_bytes_without_deleting_the_source(): void
    {
        $bytes = "synthetic private attachment\n";
        $manifest = $this->manifestFor($bytes);
        $row = $manifest['objects'][0];

        $source = $this->sourceStorage();
        $destination = $this->destinationStorage();
        $source->put($row['source_key'], $bytes);

        $report = $this->verifier->copyAndVerify($manifest, $source, $destination);

        $this->assertSame('passed', $report['status']);
        $this->assertSame(1, $report['object_count']);
        $this->assertSame(strlen($bytes), $report['expected_bytes_total']);
        $this->assertSame(1, $report['source_verified_count']);
        $this->assertSame(1, $report['copied_count']);
        $this->assertSame(0, $report['error_count']);
        Storage::disk('migration_source')->assertExists($row['source_key']);
        Storage::disk('migration_destination')->assertExists($row['destination_key']);
        $this->assertSame($bytes, $destination->get($row['destination_key']));
        $this->assertSame('private', Storage::disk('migration_destination')->getVisibility($row['destination_key']));
        $this->assertReportDoesNotExposePrivateValues($report, [
            $row['media_id'],
            $row['source_key'],
            $row['destination_key'],
            (string) $row['source_owner_id'],
            $row['expected_sha256'],
            $row['original_name'],
            $row['created_at'],
            $row['updated_at'],
        ]);
    }

    public function test_manifest_validation_is_aggregate_only_and_rejects_unapproved_fields(): void
    {
        $manifest = $this->manifestFor('synthetic');
        $row = $manifest['objects'][0];
        $manifest['objects'][0]['download_url'] = 'https://private.invalid/signed-download';
        $manifest['objects'][0]['access_token'] = 'synthetic-token-value';

        $report = $this->verifier->validateManifest($manifest);

        $this->assertSame('rejected', $report['status']);
        $this->assertSame(1, $report['error_counts']['FORBIDDEN_MANIFEST_FIELD']);
        $this->assertReportDoesNotExposePrivateValues($report, [
            $row['media_id'],
            $row['source_key'],
            $row['original_name'],
            'https://private.invalid/signed-download',
            'synthetic-token-value',
            $row['expected_sha256'],
            $row['created_at'],
            $row['updated_at'],
        ]);
    }

    public function test_manifest_requires_a_bounded_original_name_and_valid_metadata_timestamps(): void
    {
        $missingName = $this->manifestFor('synthetic');
        unset($missingName['objects'][0]['original_name']);

        $missingNameReport = $this->verifier->validateManifest($missingName);

        $this->assertSame('rejected', $missingNameReport['status']);
        $this->assertSame(1, $missingNameReport['error_counts']['INVALID_OBJECT_ENTRY']);

        $invalidTimestamp = $this->manifestFor('synthetic');
        $invalidTimestamp['objects'][0]['created_at'] = 'yesterday';

        $invalidTimestampReport = $this->verifier->validateManifest($invalidTimestamp);

        $this->assertSame('rejected', $invalidTimestampReport['status']);
        $this->assertSame(1, $invalidTimestampReport['error_counts']['INVALID_OBJECT_ENTRY']);

        $invalidName = $this->manifestFor('synthetic');
        $invalidName['objects'][0]['original_name'] = str_repeat('x', 181);

        $invalidNameReport = $this->verifier->validateManifest($invalidName);

        $this->assertSame('rejected', $invalidNameReport['status']);
        $this->assertSame(1, $invalidNameReport['error_counts']['INVALID_OBJECT_ENTRY']);
    }

    public function test_manifest_rejects_a_batch_range_outside_the_snapshot(): void
    {
        $manifest = $this->manifestFor('synthetic');
        $manifest['batch_offset'] = 1;
        $manifest['snapshot_record_count'] = 1;

        $report = $this->verifier->validateManifest($manifest);

        $this->assertSame('rejected', $report['status']);
        $this->assertSame(1, $report['error_counts']['INVALID_MANIFEST_BATCH_RANGE']);
    }

    public function test_manifest_rejects_owner_path_mismatch_and_path_traversal(): void
    {
        $manifest = $this->manifestFor('synthetic');
        $manifest['objects'][0]['source_owner_id'] = 7;
        $manifest['objects'][0]['destination_key'] = '../outside.txt';

        $report = $this->verifier->validateManifest($manifest);

        $this->assertSame('rejected', $report['status']);
        $this->assertSame(1, $report['error_counts']['INVALID_OBJECT_KEY']);
    }

    public function test_missing_source_object_blocks_the_entire_batch_without_writing_destination(): void
    {
        $manifest = $this->manifestFor('not-present');
        $report = $this->verifier->copyAndVerify(
            $manifest,
            $this->sourceStorage(),
            $this->destinationStorage(),
        );

        $this->assertSame('blocked', $report['status']);
        $this->assertSame(1, $report['error_counts']['SOURCE_OBJECT_MISSING']);
        $this->assertSame([], Storage::disk('migration_destination')->allFiles());
    }

    public function test_full_inventory_reconciliation_reports_missing_and_orphan_objects_as_counts_only(): void
    {
        $present = $this->manifestFor('present');
        $missing = $this->manifestFor('missing');
        $orphanKey = 'users/42/media/'.Str::uuid().'.txt';
        $source = $this->sourceStorage();

        $source->put($present['objects'][0]['source_key'], 'present');
        $source->put($orphanKey, 'unreferenced synthetic bytes');

        $report = $this->verifier->reconcileInventory([
            $present['objects'][0]['source_key'],
            $missing['objects'][0]['source_key'],
        ], $source);

        $this->assertSame('blocked', $report['status']);
        $this->assertSame(2, $report['metadata_key_count']);
        $this->assertSame(2, $report['object_key_count']);
        $this->assertSame(1, $report['missing_object_count']);
        $this->assertSame(1, $report['orphan_object_count']);
        $this->assertSame(1, $report['error_counts']['OBJECT_MISSING_FOR_METADATA']);
        $this->assertSame(1, $report['error_counts']['ORPHAN_CANDIDATE']);
        $this->assertReportDoesNotExposePrivateValues($report, [
            $present['objects'][0]['source_key'],
            $missing['objects'][0]['source_key'],
            $orphanKey,
        ]);
    }

    public function test_source_checksum_and_size_mismatches_block_copy(): void
    {
        $manifest = $this->manifestFor('expected-bytes');
        $row = $manifest['objects'][0];
        $source = $this->sourceStorage();
        $source->put($row['source_key'], 'different');

        $report = $this->verifier->copyAndVerify($manifest, $source, $this->destinationStorage());

        $this->assertSame('blocked', $report['status']);
        $this->assertSame(1, $report['error_counts']['SOURCE_SIZE_MISMATCH']);
        $this->assertSame(1, $report['error_counts']['SOURCE_CHECKSUM_MISMATCH']);
        $this->assertSame([], Storage::disk('migration_destination')->allFiles());
    }

    public function test_identical_destination_is_idempotent_and_different_destination_is_a_collision(): void
    {
        $manifest = $this->manifestFor('stable bytes');
        $row = $manifest['objects'][0];
        $source = $this->sourceStorage();
        $destination = $this->destinationStorage();
        $source->put($row['source_key'], 'stable bytes');
        $destination->put($row['destination_key'], 'stable bytes');

        $firstReport = $this->verifier->copyAndVerify($manifest, $source, $destination);

        $this->assertSame('passed', $firstReport['status']);
        $this->assertSame(1, $firstReport['already_present_count']);
        $this->assertSame(0, $firstReport['copied_count']);

        Storage::fake('migration_destination');
        $destination = $this->destinationStorage();
        $destination->put($row['destination_key'], 'different destination bytes');

        $collisionReport = $this->verifier->copyAndVerify($manifest, $source, $destination);

        $this->assertSame('blocked', $collisionReport['status']);
        $this->assertSame(1, $collisionReport['error_counts']['DESTINATION_COLLISION']);
        $this->assertSame('different destination bytes', $destination->get($row['destination_key']));
        Storage::disk('migration_source')->assertExists($row['source_key']);
    }

    public function test_separate_bounded_batches_can_run_in_sequence_and_resume_idempotently(): void
    {
        $first = $this->manifestFor('first bytes');
        $second = $this->manifestFor('second bytes');
        $firstRow = $first['objects'][0];
        $secondRow = $second['objects'][0];

        $source = $this->sourceStorage();
        $destination = $this->destinationStorage();
        $source->put($firstRow['source_key'], 'first bytes');
        $source->put($secondRow['source_key'], 'second bytes');

        $firstReport = $this->verifier->copyAndVerify($first, $source, $destination);

        $this->assertSame('passed', $firstReport['status']);
        $this->assertSame(1, $firstReport['copied_count']);
        $this->assertSame('second bytes', $source->get($secondRow['source_key']));

        $secondReport = $this->verifier->copyAndVerify($second, $source, $destination);

        $this->assertSame('passed', $secondReport['status']);
        $this->assertSame(1, $secondReport['copied_count']);

        $resumeReport = $this->verifier->copyAndVerify($second, $source, $destination);

        $this->assertSame('passed', $resumeReport['status']);
        $this->assertSame(1, $resumeReport['already_present_count']);
        $this->assertSame(0, $resumeReport['copied_count']);
        $this->assertSame('first bytes', $destination->get($firstRow['destination_key']));
        $this->assertSame('second bytes', $destination->get($secondRow['destination_key']));
        Storage::disk('migration_source')->assertExists($firstRow['source_key']);
        Storage::disk('migration_source')->assertExists($secondRow['source_key']);
    }

    public function test_explicit_owner_remapping_is_required_and_verified_in_both_keys(): void
    {
        $manifest = $this->manifestFor('mapped owner', 42, 73);
        $row = $manifest['objects'][0];
        $source = $this->sourceStorage();
        $destination = $this->destinationStorage();
        $source->put($row['source_key'], 'mapped owner');

        $report = $this->verifier->copyAndVerify($manifest, $source, $destination);

        $this->assertSame('passed', $report['status']);
        $this->assertStringStartsWith('users/42/', $row['source_key']);
        $this->assertStringStartsWith('users/73/', $row['destination_key']);
        $this->assertSame('mapped owner', $destination->get($row['destination_key']));
    }

    public function test_explicit_many_to_one_owner_mapping_supports_a_confirmed_account_merge(): void
    {
        $first = $this->manifestFor('first guest media', 42, 73);
        $second = $this->manifestFor('second guest media', 84, 73);
        $rows = [$first['objects'][0], $second['objects'][0]];
        $manifest = [
            'schema_version' => 1,
            'snapshot_id' => (string) Str::uuid(),
            'snapshot_revision' => 7,
            'batch_offset' => 0,
            'snapshot_record_count' => 2,
            'objects' => $rows,
        ];

        $source = $this->sourceStorage();
        $destination = $this->destinationStorage();
        $source->put($rows[0]['source_key'], 'first guest media');
        $source->put($rows[1]['source_key'], 'second guest media');

        $report = $this->verifier->copyAndVerify($manifest, $source, $destination);

        $this->assertSame('passed', $report['status']);
        $this->assertSame(2, $report['copied_count']);
        $this->assertStringStartsWith('users/73/', $rows[0]['destination_key']);
        $this->assertStringStartsWith('users/73/', $rows[1]['destination_key']);
        $this->assertNotSame($rows[0]['destination_key'], $rows[1]['destination_key']);
        $this->assertSame('first guest media', $destination->get($rows[0]['destination_key']));
        $this->assertSame('second guest media', $destination->get($rows[1]['destination_key']));
    }

    public function test_destination_read_back_mismatch_fails_and_keeps_the_source(): void
    {
        $manifest = $this->manifestFor('verified source');
        $row = $manifest['objects'][0];
        $source = $this->sourceStorage();
        $source->put($row['source_key'], 'verified source');

        $destination = \Mockery::mock(PrivateObjectStorage::class);
        $destination->shouldReceive('exists')->with($row['destination_key'])->andReturnFalse();
        $destination->shouldReceive('put')->once()->with($row['destination_key'], 'verified source');
        $destination->shouldReceive('get')->once()->with($row['destination_key'])->andReturn('tampered read-back');

        $report = $this->verifier->copyAndVerify($manifest, $source, $destination);

        $this->assertSame('failed', $report['status']);
        $this->assertSame(1, $report['error_counts']['DESTINATION_READBACK_MISMATCH']);
        Storage::disk('migration_source')->assertExists($row['source_key']);
    }

    private function manifestFor(
        string $bytes,
        int $sourceOwnerId = 42,
        ?int $destinationOwnerId = null,
    ): array {
        $mediaId = (string) Str::uuid();
        $destinationOwnerId ??= $sourceOwnerId;
        $sourceKey = sprintf('users/%d/media/%s.txt', $sourceOwnerId, $mediaId);
        $destinationKey = sprintf('users/%d/media/%s.txt', $destinationOwnerId, $mediaId);

        return [
            'schema_version' => 1,
            'snapshot_id' => (string) Str::uuid(),
            'snapshot_revision' => 7,
            'batch_offset' => 0,
            'snapshot_record_count' => 1,
            'objects' => [[
                'media_id' => $mediaId,
                'source_owner_id' => $sourceOwnerId,
                'destination_owner_id' => $destinationOwnerId,
                'source_key' => $sourceKey,
                'destination_key' => $destinationKey,
                'original_name' => 'synthetic-attachment.txt',
                'purpose' => 'attachment',
                'mime_type' => 'text/plain',
                'expected_size_bytes' => strlen($bytes),
                'expected_sha256' => hash('sha256', $bytes),
                'created_at' => '2026-11-28 18:00:00',
                'updated_at' => '2026-11-28 18:00:00',
            ]],
        ];
    }

    private function sourceStorage(): FilesystemPrivateObjectStorage
    {
        return new FilesystemPrivateObjectStorage(Storage::disk('migration_source'));
    }

    private function destinationStorage(): FilesystemPrivateObjectStorage
    {
        return new FilesystemPrivateObjectStorage(Storage::disk('migration_destination'));
    }

    private function assertReportDoesNotExposePrivateValues(array $report, array $privateValues): void
    {
        $json = json_encode($report, JSON_THROW_ON_ERROR);

        foreach ($privateValues as $privateValue) {
            $this->assertStringNotContainsString($privateValue, $json);
        }

        $this->assertArrayNotHasKey('objects', $report);
        $this->assertArrayNotHasKey('items', $report);
    }
}
