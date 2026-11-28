<?php

namespace App\Services\Storage;

use App\Contracts\Storage\PrivateObjectStorage;
use Throwable;

final class PrivateMediaMigrationVerifier
{
    private const SCHEMA_VERSION = 1;

    private const MAX_OBJECTS_PER_BATCH = 500;

    private const MAX_AVATAR_BYTES = 5 * 1024 * 1024;

    private const MAX_ATTACHMENT_BYTES = 10 * 1024 * 1024;

    private const OBJECT_KEY_PATTERN = '#^users/([1-9][0-9]*)/media/([0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12})\.(jpg|png|webp|pdf|txt)$#D';

    /**
     * Validate a restricted operational manifest without returning any
     * per-object identifier, key, filename, checksum, or URL.
     */
    public function validateManifest(array $manifest): array
    {
        $inspection = $this->inspectManifest($manifest);

        return $this->report(
            $inspection['errors'] === [] ? 'passed' : 'rejected',
            count($inspection['objects']),
            $inspection['expected_bytes_total'],
            0,
            0,
            0,
            $inspection['errors'],
        );
    }

    /**
     * Reconcile a complete metadata-key snapshot against one complete object
     * inventory. Call this separately from bounded copy batches. The returned
     * report contains counts only and never exposes object keys.
     *
     * @param  iterable<string>  $metadataKeys
     */
    public function reconcileInventory(iterable $metadataKeys, PrivateObjectStorage $storage): array
    {
        $errors = [];
        $expectedKeys = [];

        foreach ($metadataKeys as $key) {
            if (! is_string($key) || $this->parseObjectKey($key) === null) {
                $this->addError($errors, 'INVALID_METADATA_OBJECT_KEY');

                continue;
            }

            if (isset($expectedKeys[$key])) {
                $this->addError($errors, 'DUPLICATE_METADATA_OBJECT_KEY');

                continue;
            }

            $expectedKeys[$key] = true;
        }

        $actualKeys = $this->listKeys($storage, 'OBJECT_LIST_FAILED', $errors);
        $missingCount = 0;
        $orphanCount = 0;

        foreach ($expectedKeys as $key => $_) {
            if (! isset($actualKeys[$key])) {
                $missingCount++;
                $this->addError($errors, 'OBJECT_MISSING_FOR_METADATA');
            }
        }

        foreach ($actualKeys as $key => $_) {
            if (! isset($expectedKeys[$key])) {
                $orphanCount++;
                $this->addError($errors, 'ORPHAN_CANDIDATE');
            }
        }

        ksort($errors);

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'status' => $errors === [] ? 'passed' : 'blocked',
            'metadata_key_count' => count($expectedKeys),
            'object_key_count' => count($actualKeys),
            'missing_object_count' => $missingCount,
            'orphan_object_count' => $orphanCount,
            'error_count' => array_sum($errors),
            'error_counts' => $errors,
        ];
    }

    /**
     * Copy a bounded manifest batch after validating only the keys in that
     * batch. Full-snapshot orphan reconciliation is a separate operation.
     * Source objects are never deleted.
     *
     * The caller must inject explicitly selected storage adapters. This
     * service does not resolve disks, read environment variables, mutate
     * metadata, switch the active disk, or dispatch cleanup jobs.
     */
    public function copyAndVerify(
        array $manifest,
        PrivateObjectStorage $source,
        PrivateObjectStorage $destination,
    ): array {
        $inspection = $this->inspectManifest($manifest);
        $rows = $inspection['objects'];
        $errors = $inspection['errors'];

        if ($source === $destination) {
            $this->addError($errors, 'SOURCE_DESTINATION_NOT_DISTINCT');
        }

        if ($errors !== []) {
            return $this->report(
                'blocked',
                count($rows),
                $inspection['expected_bytes_total'],
                0,
                0,
                0,
                $errors,
            );
        }

        $alreadyPresent = [];

        foreach ($rows as $row) {
            try {
                $sourceExists = $source->exists($row['source_key']);
            } catch (Throwable) {
                $this->addError($errors, 'SOURCE_EXISTS_CHECK_FAILED');

                continue;
            }

            if (! $sourceExists) {
                $this->addError($errors, 'SOURCE_OBJECT_MISSING');

                continue;
            }

            try {
                $sourceBytes = $source->get($row['source_key']);
            } catch (Throwable) {
                $this->addError($errors, 'SOURCE_READ_FAILED');

                continue;
            }

            if (! is_string($sourceBytes)) {
                $this->addError($errors, 'SOURCE_OBJECT_MISSING');

                continue;
            }

            $this->verifyBytes($sourceBytes, $row, 'SOURCE', $errors);

            try {
                $destinationExists = $destination->exists($row['destination_key']);
            } catch (Throwable) {
                $this->addError($errors, 'DESTINATION_EXISTS_CHECK_FAILED');

                continue;
            }

            if (! $destinationExists) {
                continue;
            }

            try {
                $destinationBytes = $destination->get($row['destination_key']);
            } catch (Throwable) {
                $this->addError($errors, 'DESTINATION_READ_FAILED');

                continue;
            }

            if (! is_string($destinationBytes)) {
                $this->addError($errors, 'DESTINATION_READ_FAILED');

                continue;
            }

            if ($this->bytesMatch($destinationBytes, $row)) {
                $alreadyPresent[$row['destination_key']] = true;
            } else {
                $this->addError($errors, 'DESTINATION_COLLISION');
            }
        }

        if ($errors !== []) {
            return $this->report(
                'blocked',
                count($rows),
                $inspection['expected_bytes_total'],
                0,
                count($alreadyPresent),
                0,
                $errors,
            );
        }

        $sourceVerified = count($rows);
        $copied = 0;
        $alreadyPresentCount = 0;

        foreach ($rows as $row) {
            try {
                $sourceBytes = $source->get($row['source_key']);
            } catch (Throwable) {
                $this->addError($errors, 'SOURCE_READ_FAILED');

                break;
            }

            if (! is_string($sourceBytes) || ! $this->bytesMatch($sourceBytes, $row)) {
                $this->addError($errors, 'SOURCE_CHANGED_AFTER_PREFLIGHT');

                break;
            }

            try {
                if ($destination->exists($row['destination_key'])) {
                    $existingBytes = $destination->get($row['destination_key']);

                    if (is_string($existingBytes) && $this->bytesMatch($existingBytes, $row)) {
                        $alreadyPresentCount++;

                        continue;
                    }

                    $this->addError($errors, 'DESTINATION_COLLISION');

                    break;
                }

                $destination->put($row['destination_key'], $sourceBytes);
            } catch (Throwable) {
                $this->addError($errors, 'DESTINATION_WRITE_FAILED');

                break;
            }

            try {
                $readBack = $destination->get($row['destination_key']);
            } catch (Throwable) {
                $this->addError($errors, 'DESTINATION_READBACK_FAILED');

                break;
            }

            if (! is_string($readBack) || ! $this->bytesMatch($readBack, $row)) {
                $this->addError($errors, 'DESTINATION_READBACK_MISMATCH');

                break;
            }

            $copied++;
        }

        return $this->report(
            $errors === [] ? 'passed' : 'failed',
            count($rows),
            $inspection['expected_bytes_total'],
            $sourceVerified,
            $copied,
            $alreadyPresentCount,
            $errors,
        );
    }

    /**
     * @return array{objects: list<array<string, mixed>>, errors: array<string, int>, expected_bytes_total: int}
     */
    private function inspectManifest(array $manifest): array
    {
        $errors = [];
        $allowedManifestFields = [
            'schema_version',
            'snapshot_id',
            'snapshot_revision',
            'batch_offset',
            'snapshot_record_count',
            'objects',
        ];
        $unknownManifestFields = array_diff(array_keys($manifest), $allowedManifestFields);

        if ($unknownManifestFields !== []) {
            $this->addError($errors, 'FORBIDDEN_MANIFEST_FIELD');
        }

        if (
            ($manifest['schema_version'] ?? null) !== self::SCHEMA_VERSION
            || ! $this->isUuid($manifest['snapshot_id'] ?? null)
            || ! is_int($manifest['snapshot_revision'] ?? null)
            || $manifest['snapshot_revision'] < 0
            || ! is_int($manifest['batch_offset'] ?? null)
            || $manifest['batch_offset'] < 0
            || ! is_int($manifest['snapshot_record_count'] ?? null)
            || $manifest['snapshot_record_count'] < 1
            || ! is_array($manifest['objects'] ?? null)
            || ! array_is_list($manifest['objects'])
            || $manifest['objects'] === []
        ) {
            $this->addError($errors, 'INVALID_MANIFEST_SCHEMA');

            return [
                'objects' => [],
                'errors' => $errors,
                'expected_bytes_total' => 0,
            ];
        }

        if ($manifest['snapshot_record_count'] < $manifest['batch_offset'] + count($manifest['objects'])) {
            $this->addError($errors, 'INVALID_MANIFEST_BATCH_RANGE');

            return [
                'objects' => [],
                'errors' => $errors,
                'expected_bytes_total' => 0,
            ];
        }

        if (count($manifest['objects']) > self::MAX_OBJECTS_PER_BATCH) {
            $this->addError($errors, 'BATCH_LIMIT_EXCEEDED');

            return [
                'objects' => [],
                'errors' => $errors,
                'expected_bytes_total' => 0,
            ];
        }

        $rows = [];
        $seenMediaIds = [];
        $seenSourceKeys = [];
        $seenDestinationKeys = [];
        $ownerMappings = [];
        $expectedBytesTotal = 0;

        $allowedObjectFields = [
            'media_id',
            'source_owner_id',
            'destination_owner_id',
            'source_key',
            'destination_key',
            'original_name',
            'purpose',
            'mime_type',
            'expected_size_bytes',
            'expected_sha256',
            'created_at',
            'updated_at',
        ];

        foreach ($manifest['objects'] as $object) {
            if (! is_array($object)) {
                $this->addError($errors, 'INVALID_OBJECT_ENTRY');

                continue;
            }

            if (array_diff(array_keys($object), $allowedObjectFields) !== []) {
                $this->addError($errors, 'FORBIDDEN_MANIFEST_FIELD');
            }

            $missingFields = array_diff($allowedObjectFields, array_keys($object));
            if ($missingFields !== []) {
                $this->addError($errors, 'INVALID_OBJECT_ENTRY');

                continue;
            }

            $mediaId = $object['media_id'];
            $sourceOwnerId = $object['source_owner_id'];
            $destinationOwnerId = $object['destination_owner_id'];
            $sourceKey = $object['source_key'];
            $destinationKey = $object['destination_key'];
            $originalName = $object['original_name'];
            $purpose = $object['purpose'];
            $mimeType = $object['mime_type'];
            $sizeBytes = $object['expected_size_bytes'];
            $sha256 = $object['expected_sha256'];
            $createdAt = $object['created_at'];
            $updatedAt = $object['updated_at'];

            if (
                ! $this->isUuid($mediaId)
                || ! is_int($sourceOwnerId)
                || $sourceOwnerId < 1
                || ! is_int($destinationOwnerId)
                || $destinationOwnerId < 1
                || ! is_string($sourceKey)
                || ! is_string($destinationKey)
                || ! $this->isValidOriginalName($originalName)
                || ! is_string($purpose)
                || ! is_string($mimeType)
                || ! is_int($sizeBytes)
                || $sizeBytes < 0
                || ! is_string($sha256)
                || preg_match('/^[a-f0-9]{64}$/D', $sha256) !== 1
                || ! $this->isValidTimestamp($createdAt)
                || ! $this->isValidTimestamp($updatedAt)
            ) {
                $this->addError($errors, 'INVALID_OBJECT_ENTRY');

                continue;
            }

            $sourcePath = $this->parseObjectKey($sourceKey);
            $destinationPath = $this->parseObjectKey($destinationKey);

            if ($sourcePath === null || $destinationPath === null) {
                $this->addError($errors, 'INVALID_OBJECT_KEY');

                continue;
            }

            if (
                (int) $sourcePath['owner_id'] !== $sourceOwnerId
                || (int) $destinationPath['owner_id'] !== $destinationOwnerId
                || $sourcePath['media_id'] !== $mediaId
                || $destinationPath['media_id'] !== $mediaId
            ) {
                $this->addError($errors, 'OWNER_OR_MEDIA_PATH_MISMATCH');

                continue;
            }

            $extension = $sourcePath['extension'];
            $destinationExtension = $destinationPath['extension'];

            if (
                $extension !== $destinationExtension
                || ! $this->mediaMetadataMatches($purpose, $mimeType, $extension, $sizeBytes)
            ) {
                $this->addError($errors, 'INVALID_MEDIA_METADATA');

                continue;
            }

            if (
                isset($seenMediaIds[$mediaId])
                || isset($seenSourceKeys[$sourceKey])
                || isset($seenDestinationKeys[$destinationKey])
            ) {
                $this->addError($errors, 'DUPLICATE_MANIFEST_ENTRY');

                continue;
            }

            if (isset($ownerMappings[$sourceOwnerId]) && $ownerMappings[$sourceOwnerId] !== $destinationOwnerId) {
                $this->addError($errors, 'OWNER_MAPPING_CONFLICT');

                continue;
            }

            $seenMediaIds[$mediaId] = true;
            $seenSourceKeys[$sourceKey] = true;
            $seenDestinationKeys[$destinationKey] = true;
            $ownerMappings[$sourceOwnerId] = $destinationOwnerId;
            $expectedBytesTotal += $sizeBytes;

            $rows[] = [
                'media_id' => $mediaId,
                'source_owner_id' => $sourceOwnerId,
                'destination_owner_id' => $destinationOwnerId,
                'source_key' => $sourceKey,
                'destination_key' => $destinationKey,
                'original_name' => $originalName,
                'purpose' => $purpose,
                'mime_type' => $mimeType,
                'expected_size_bytes' => $sizeBytes,
                'expected_sha256' => $sha256,
                'created_at' => $createdAt,
                'updated_at' => $updatedAt,
            ];
        }

        return [
            'objects' => $rows,
            'errors' => $errors,
            'expected_bytes_total' => $expectedBytesTotal,
        ];
    }

    private function mediaMetadataMatches(string $purpose, string $mimeType, string $extension, int $sizeBytes): bool
    {
        $mimeTypes = [
            'jpg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'pdf' => 'application/pdf',
            'txt' => 'text/plain',
        ];

        $allowedExtensions = match ($purpose) {
            'avatar' => ['jpg', 'png', 'webp'],
            'attachment' => ['pdf', 'txt'],
            default => [],
        };

        $maximumBytes = match ($purpose) {
            'avatar' => self::MAX_AVATAR_BYTES,
            'attachment' => self::MAX_ATTACHMENT_BYTES,
            default => -1,
        };

        return in_array($extension, $allowedExtensions, true)
            && ($mimeTypes[$extension] ?? null) === $mimeType
            && $sizeBytes <= $maximumBytes;
    }

    private function parseObjectKey(string $key): ?array
    {
        if (preg_match(self::OBJECT_KEY_PATTERN, $key, $matches) !== 1) {
            return null;
        }

        return [
            'owner_id' => $matches[1],
            'media_id' => $matches[2],
            'extension' => $matches[3],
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

    private function listKeys(
        PrivateObjectStorage $storage,
        string $failureCode,
        array &$errors,
    ): array {
        $keys = [];

        try {
            foreach ($storage->listObjects('users') as $object) {
                $key = $object['key'] ?? null;

                if (! is_string($key) || $this->parseObjectKey($key) === null) {
                    $this->addError($errors, 'MALFORMED_STORAGE_OBJECT_KEY');

                    continue;
                }

                if (isset($keys[$key])) {
                    $this->addError($errors, 'DUPLICATE_STORAGE_OBJECT_KEY');

                    continue;
                }

                $keys[$key] = true;
            }
        } catch (Throwable) {
            $this->addError($errors, $failureCode);
        }

        return $keys;
    }

    private function verifyBytes(string $bytes, array $row, string $prefix, array &$errors): void
    {
        if (strlen($bytes) !== $row['expected_size_bytes']) {
            $this->addError($errors, $prefix.'_SIZE_MISMATCH');
        }

        if (! hash_equals($row['expected_sha256'], hash('sha256', $bytes))) {
            $this->addError($errors, $prefix.'_CHECKSUM_MISMATCH');
        }
    }

    private function bytesMatch(string $bytes, array $row): bool
    {
        return strlen($bytes) === $row['expected_size_bytes']
            && hash_equals($row['expected_sha256'], hash('sha256', $bytes));
    }

    private function addError(array &$errors, string $code): void
    {
        $errors[$code] = ($errors[$code] ?? 0) + 1;
    }

    private function report(
        string $status,
        int $objectCount,
        int $expectedBytesTotal,
        int $sourceVerifiedCount,
        int $copiedCount,
        int $alreadyPresentCount,
        array $errors,
    ): array {
        ksort($errors);

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'status' => $status,
            'object_count' => $objectCount,
            'expected_bytes_total' => $expectedBytesTotal,
            'source_verified_count' => $sourceVerifiedCount,
            'copied_count' => $copiedCount,
            'already_present_count' => $alreadyPresentCount,
            'error_count' => array_sum($errors),
            'error_counts' => $errors,
        ];
    }
}
