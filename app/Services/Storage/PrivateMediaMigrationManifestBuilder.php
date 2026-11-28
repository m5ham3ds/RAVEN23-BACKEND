<?php

namespace App\Services\Storage;

use InvalidArgumentException;

final class PrivateMediaMigrationManifestBuilder
{
    private const SCHEMA_VERSION = 1;

    private const MAX_OBJECTS_PER_BATCH = 500;

    private const OBJECT_KEY_PATTERN = '#^users/([1-9][0-9]*)/media/([0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12})\.(jpg|png|webp|pdf|txt)$#D';

    /**
     * Build one restricted, resumable object-copy manifest from a verified
     * snapshot. The returned manifest contains private metadata and must not
     * be logged, committed, or published as a normal CI artifact.
     *
     * Owner remapping is explicit. Owners omitted from the map retain their
     * existing numeric ID. Destination keys are rebuilt from validated UUIDs
     * and the approved owner map; source paths are never string-replaced.
     */
    public function buildBatch(
        array $snapshot,
        array $destinationOwnerMappings = [],
        int $offset = 0,
        int $limit = self::MAX_OBJECTS_PER_BATCH,
    ): array {
        if (
            ($snapshot['schema_version'] ?? null) !== self::SCHEMA_VERSION
            || ! $this->isUuid($snapshot['snapshot_id'] ?? null)
            || ! is_int($snapshot['revision'] ?? null)
            || $snapshot['revision'] < 0
            || ! is_array($snapshot['records'] ?? null)
            || ! array_is_list($snapshot['records'])
            || $snapshot['records'] === []
            || array_diff(array_keys($snapshot), ['schema_version', 'snapshot_id', 'revision', 'records']) !== []
        ) {
            throw new InvalidArgumentException('The private media snapshot schema is invalid.');
        }

        if ($offset < 0 || $limit < 1 || $limit > self::MAX_OBJECTS_PER_BATCH) {
            throw new InvalidArgumentException('The private media manifest batch range is invalid.');
        }

        if ($offset >= count($snapshot['records'])) {
            throw new InvalidArgumentException('The private media manifest batch is outside the snapshot.');
        }

        $requiredFields = [
            'media_id',
            'owner_id',
            'object_key',
            'original_name',
            'purpose',
            'mime_type',
            'size_bytes',
            'checksum_sha256',
            'created_at',
            'updated_at',
        ];
        $snapshotOwnerIds = [];
        $seenSnapshotMediaIds = [];
        $seenSnapshotKeys = [];

        // Validate the entire snapshot before slicing it. This prevents a
        // duplicate identity or an invalid owner/key pair from hiding in a
        // later batch and turning into an apparently idempotent copy.
        foreach ($snapshot['records'] as $record) {
            if (
                ! is_array($record)
                || array_diff($requiredFields, array_keys($record)) !== []
                || array_diff(array_keys($record), $requiredFields) !== []
            ) {
                throw new InvalidArgumentException('The private media snapshot record field set is invalid.');
            }

            $mediaId = $record['media_id'];
            $ownerId = $record['owner_id'];
            $objectKey = $record['object_key'];

            if (
                ! $this->isUuid($mediaId)
                || ! is_int($ownerId)
                || $ownerId < 1
                || ! is_string($objectKey)
                || ! $this->isValidOriginalName($record['original_name'])
                || ! is_string($record['purpose'])
                || ! is_string($record['mime_type'])
                || ! is_int($record['size_bytes'])
                || $record['size_bytes'] < 0
                || ! is_string($record['checksum_sha256'])
                || preg_match('/^[a-f0-9]{64}$/D', $record['checksum_sha256']) !== 1
                || ! $this->isValidTimestamp($record['created_at'])
                || ! $this->isValidTimestamp($record['updated_at'])
            ) {
                throw new InvalidArgumentException('The private media snapshot record is invalid.');
            }

            if (preg_match(self::OBJECT_KEY_PATTERN, $objectKey, $matches) !== 1) {
                throw new InvalidArgumentException('The private media source object key is invalid.');
            }

            if ((int) $matches[1] !== $ownerId || $matches[2] !== $mediaId) {
                throw new InvalidArgumentException('The private media source owner or media identity does not match its key.');
            }

            if (isset($seenSnapshotMediaIds[$mediaId]) || isset($seenSnapshotKeys[$objectKey])) {
                throw new InvalidArgumentException('The private media snapshot contains duplicate source identities.');
            }

            $seenSnapshotMediaIds[$mediaId] = true;
            $seenSnapshotKeys[$objectKey] = true;
            $snapshotOwnerIds[$ownerId] = true;
        }

        foreach ($destinationOwnerMappings as $sourceOwnerId => $destinationOwnerId) {
            if (
                ! is_int($sourceOwnerId)
                || $sourceOwnerId < 1
                || ! isset($snapshotOwnerIds[$sourceOwnerId])
                || ! is_int($destinationOwnerId)
                || $destinationOwnerId < 1
            ) {
                throw new InvalidArgumentException('The private media destination owner map is invalid.');
            }
        }

        $records = array_slice($snapshot['records'], $offset, $limit);
        $objects = [];
        $seenDestinationKeys = [];

        foreach ($records as $record) {
            $mediaId = $record['media_id'];
            $sourceOwnerId = $record['owner_id'];
            $sourceKey = $record['object_key'];
            $destinationOwnerId = $destinationOwnerMappings[$sourceOwnerId] ?? $sourceOwnerId;
            $extension = pathinfo($sourceKey, PATHINFO_EXTENSION);
            $destinationKey = sprintf(
                'users/%d/media/%s.%s',
                $destinationOwnerId,
                $mediaId,
                $extension,
            );

            if (isset($seenDestinationKeys[$destinationKey])) {
                throw new InvalidArgumentException('The private media batch contains a duplicate destination identity.');
            }

            $seenDestinationKeys[$destinationKey] = true;

            $objects[] = [
                'media_id' => $mediaId,
                'source_owner_id' => $sourceOwnerId,
                'destination_owner_id' => $destinationOwnerId,
                'source_key' => $sourceKey,
                'destination_key' => $destinationKey,
                'original_name' => $record['original_name'],
                'purpose' => $record['purpose'],
                'mime_type' => $record['mime_type'],
                'expected_size_bytes' => $record['size_bytes'],
                'expected_sha256' => $record['checksum_sha256'],
                'created_at' => $record['created_at'],
                'updated_at' => $record['updated_at'],
            ];
        }

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'snapshot_id' => $snapshot['snapshot_id'],
            'snapshot_revision' => $snapshot['revision'],
            'batch_offset' => $offset,
            'snapshot_record_count' => count($snapshot['records']),
            'objects' => $objects,
        ];
    }

    private function isUuid(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $value) === 1;
    }

    private function isValidOriginalName(mixed $value): bool
    {
        return is_string($value)
            && $value !== ''
            && mb_check_encoding($value, 'UTF-8')
            && mb_strlen($value) <= 180
            && preg_match('/[\x00-\x1F\x7F]/u', $value) === 0;
    }

    private function isValidTimestamp(mixed $value): bool
    {
        if (
            ! is_string($value)
            || preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2}):(\d{2})(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})?$/D', $value, $matches) !== 1
        ) {
            return false;
        }

        return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])
            && (int) $matches[4] <= 23
            && (int) $matches[5] <= 59
            && (int) $matches[6] <= 59;
    }
}
