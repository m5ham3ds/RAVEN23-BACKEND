<?php

namespace App\Services\Storage;

use App\Contracts\Storage\PrivateObjectStorage;
use App\Jobs\DeletePrivateObjectJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

final class PrivateMediaMigrationSnapshotService
{
    private const REPORT_SCHEMA_VERSION = 1;

    public function __construct(
        private readonly PrivateMediaMigrationJournal $journal,
        private readonly PrivateMediaMigrationVerifier $verifier,
        private readonly PrivateObjectStorage $storage,
    ) {}

    /**
     * Capture a consistent read-only snapshot under the shared write barrier.
     * The snapshot contains restricted identifiers and must never be published
     * as a normal CI artifact. Only report is safe for public evidence.
     */
    public function capture(): array
    {
        if (! $this->journal->enabled()) {
            return [
                'report' => $this->snapshotReport(
                    'blocked',
                    0, 0, 0, 0, 0, 0, 0, 0,
                    ['MIGRATION_JOURNAL_DISABLED' => 1],
                ),
                'snapshot' => null,
            ];
        }

        return DB::transaction(function (): array {
            $revision = $this->journal->lockAndGetRevision();
            $queue = $this->inspectDeleteQueue();
            $rows = DB::table('user_media')
                ->orderBy('id')
                ->get([
                    'id',
                    'user_id',
                    'purpose',
                    'object_key',
                    'original_name',
                    'mime_type',
                    'size_bytes',
                    'checksum_sha256',
                    'created_at',
                    'updated_at',
                ]);

            $inventory = $this->verifier->reconcileInventory(
                $rows->pluck('object_key')->all(),
                $this->storage,
            );
            $errors = $inventory['error_counts'];

            foreach ($queue['errors'] as $code => $count) {
                $this->addError($errors, $code, $count);
            }

            if ($queue['pending'] > 0) {
                $this->addError($errors, 'PENDING_PRIVATE_DELETE_JOBS', $queue['pending']);
            }

            if ($queue['failed'] > 0) {
                $this->addError($errors, 'FAILED_PRIVATE_DELETE_JOBS', $queue['failed']);
            }

            $bytesTotal = 0;
            $sourceVerified = 0;
            $sizeMismatch = 0;
            $checksumMismatch = 0;
            $records = [];

            foreach ($rows as $row) {
                $size = (int) $row->size_bytes;
                $bytesTotal += $size;

                if (! $this->metadataKeyMatchesOwnerAndMedia(
                    (string) $row->object_key,
                    (int) $row->user_id,
                    (string) $row->id,
                )) {
                    $this->addError($errors, 'OWNER_OR_MEDIA_PATH_MISMATCH');

                    continue;
                }

                try {
                    $contents = $this->storage->get((string) $row->object_key);
                } catch (Throwable) {
                    $this->addError($errors, 'SOURCE_READ_FAILED');

                    continue;
                }

                if (! is_string($contents)) {
                    $this->addError($errors, 'SOURCE_OBJECT_MISSING');

                    continue;
                }

                $valid = true;

                if (strlen($contents) !== $size) {
                    $sizeMismatch++;
                    $valid = false;
                    $this->addError($errors, 'SOURCE_SIZE_MISMATCH');
                }

                $expectedHash = (string) $row->checksum_sha256;
                $actualHash = hash('sha256', $contents);

                if (
                    preg_match('/^[a-f0-9]{64}$/D', $expectedHash) !== 1
                    || ! hash_equals($expectedHash, $actualHash)
                ) {
                    $checksumMismatch++;
                    $valid = false;
                    $this->addError($errors, 'SOURCE_CHECKSUM_MISMATCH');
                }

                if (! $valid) {
                    continue;
                }

                $sourceVerified++;
                $records[] = [
                    'media_id' => (string) $row->id,
                    'owner_id' => (int) $row->user_id,
                    'object_key' => (string) $row->object_key,
                    'original_name' => (string) $row->original_name,
                    'purpose' => (string) $row->purpose,
                    'mime_type' => (string) $row->mime_type,
                    'size_bytes' => $size,
                    'checksum_sha256' => $expectedHash,
                    'created_at' => $row->created_at,
                    'updated_at' => $row->updated_at,
                ];
            }

            $status = $errors === [] ? 'passed' : 'blocked';
            $report = $this->snapshotReport(
                $status,
                (int) $inventory['metadata_key_count'],
                (int) $inventory['object_key_count'],
                $bytesTotal,
                $sourceVerified,
                (int) $inventory['missing_object_count'],
                (int) $inventory['orphan_object_count'],
                $sizeMismatch,
                $checksumMismatch,
                $errors,
                $revision,
                $queue['pending'],
                $queue['failed'],
            );

            return [
                'report' => $report,
                'snapshot' => $status === 'passed' ? [
                    'schema_version' => self::REPORT_SCHEMA_VERSION,
                    'snapshot_id' => (string) Str::uuid(),
                    'revision' => $revision,
                    'records' => $records,
                ] : null,
            ];
        });
    }

    /**
     * Capture ordered journal events after a snapshot high-water mark.
     * Events contain restricted identifiers; only report is public evidence.
     */
    public function captureDelta(int $afterRevision): array
    {
        if (! $this->journal->enabled()) {
            return [
                'report' => $this->deltaReport(
                    'blocked', 0, 0, 0, 0, 0,
                    ['MIGRATION_JOURNAL_DISABLED' => 1],
                ),
                'events' => [],
            ];
        }

        return DB::transaction(function () use ($afterRevision): array {
            $currentRevision = $this->journal->lockAndGetRevision();
            $queue = $this->inspectDeleteQueue();
            $errors = [];

            foreach ($queue['errors'] as $code => $count) {
                $this->addError($errors, $code, $count);
            }

            $validCursor = $afterRevision >= 0 && $afterRevision <= $currentRevision;
            if (! $validCursor) {
                $this->addError($errors, 'INVALID_DELTA_CURSOR');
            }

            $events = $validCursor
                ? DB::table('private_media_migration_events')
                    ->where('revision', '>', $afterRevision)
                    ->orderBy('revision')
                    ->get([
                        'revision',
                        'event_uuid',
                        'media_id',
                        'owner_id',
                        'event_type',
                        'object_key',
                        'original_name',
                        'purpose',
                        'mime_type',
                        'size_bytes',
                        'checksum_sha256',
                        'media_created_at',
                        'media_updated_at',
                        'reason',
                        'recorded_at',
                    ])
                : collect();

            $expectedEventCount = $validCursor ? $currentRevision - $afterRevision : 0;
            if ($events->count() !== $expectedEventCount) {
                $this->addError($errors, 'JOURNAL_REVISION_GAP');
            }

            $upserts = $events->where('event_type', 'upsert')->count();
            $deletes = $events->where('event_type', 'delete')->count();

            if ($queue['failed'] > 0) {
                $this->addError($errors, 'FAILED_PRIVATE_DELETE_JOBS', $queue['failed']);
            }

            $status = $errors !== []
                ? 'blocked'
                : ($queue['pending'] > 0 ? 'pending' : 'passed');

            return [
                'report' => $this->deltaReport(
                    $status,
                    max(0, $afterRevision),
                    $currentRevision,
                    $events->count(),
                    $upserts,
                    $deletes,
                    $errors,
                    $queue['pending'],
                    $queue['failed'],
                ),
                'events' => $events->map(static fn (object $event): array => (array) $event)->all(),
            ];
        });
    }

    /**
     * @return array{pending:int,failed:int,errors:array<string,int>}
     */
    private function inspectDeleteQueue(): array
    {
        $queueName = (string) config('queue.default', '');
        $connection = (array) config('queue.connections.'.$queueName, []);
        $queueDatabase = $connection['connection'] ?: DB::getDefaultConnection();
        $failedDatabase = config('queue.failed.database') ?: DB::getDefaultConnection();
        $jobsTable = (string) ($connection['table'] ?? 'jobs');
        $failedTable = (string) config('queue.failed.table', 'failed_jobs');

        if (
            ($connection['driver'] ?? null) !== 'database'
            || $queueDatabase !== DB::getDefaultConnection()
            || $failedDatabase !== DB::getDefaultConnection()
            || ! Schema::hasTable($jobsTable)
            || ! Schema::hasTable($failedTable)
        ) {
            return [
                'pending' => 0,
                'failed' => 0,
                'errors' => ['DELETE_QUEUE_NOT_INSPECTABLE' => 1],
            ];
        }

        $pending = 0;
        $failed = 0;
        $errors = [];

        try {
            DB::table($jobsTable)
                ->select(['id', 'payload'])
                ->orderBy('id')
                ->chunkById(100, function ($jobs) use (&$pending, &$errors): void {
                    foreach ($jobs as $job) {
                        $displayName = $this->payloadDisplayName((string) $job->payload);

                        if ($displayName === null) {
                            $this->addError($errors, 'QUEUE_PAYLOAD_UNREADABLE');
                        } elseif ($displayName === DeletePrivateObjectJob::class) {
                            $pending++;
                        }
                    }
                });

            DB::table($failedTable)
                ->select(['id', 'payload'])
                ->orderBy('id')
                ->chunkById(100, function ($jobs) use (&$failed, &$errors): void {
                    foreach ($jobs as $job) {
                        $displayName = $this->payloadDisplayName((string) $job->payload);

                        if ($displayName === null) {
                            $this->addError($errors, 'FAILED_QUEUE_PAYLOAD_UNREADABLE');
                        } elseif ($displayName === DeletePrivateObjectJob::class) {
                            $failed++;
                        }
                    }
                });
        } catch (Throwable) {
            $this->addError($errors, 'DELETE_QUEUE_INSPECTION_FAILED');
        }

        return ['pending' => $pending, 'failed' => $failed, 'errors' => $errors];
    }

    private function payloadDisplayName(string $payload): ?string
    {
        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        $displayName = is_array($decoded) ? ($decoded['displayName'] ?? null) : null;

        return is_string($displayName) ? $displayName : null;
    }

    private function metadataKeyMatchesOwnerAndMedia(string $key, int $ownerId, string $mediaId): bool
    {
        if (preg_match(
            '#^users/([1-9][0-9]*)/media/([0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12})\.(?:jpg|png|webp|pdf|txt)$#D',
            $key,
            $matches,
        ) !== 1) {
            return false;
        }

        return (int) $matches[1] === $ownerId && $matches[2] === strtolower($mediaId);
    }

    private function snapshotReport(
        string $status,
        int $metadataCount,
        int $objectCount,
        int $bytesTotal,
        int $sourceVerified,
        int $missing,
        int $orphans,
        int $sizeMismatch,
        int $checksumMismatch,
        array $errors,
        int $revision = 0,
        int $pendingJobs = 0,
        int $failedJobs = 0,
    ): array {
        ksort($errors);

        return [
            'schema_version' => self::REPORT_SCHEMA_VERSION,
            'status' => $status,
            'snapshot_revision' => $revision,
            'metadata_count' => $metadataCount,
            'object_count' => $objectCount,
            'bytes_total' => $bytesTotal,
            'source_verified_count' => $sourceVerified,
            'missing_object_count' => $missing,
            'orphan_object_count' => $orphans,
            'size_mismatch_count' => $sizeMismatch,
            'checksum_mismatch_count' => $checksumMismatch,
            'pending_delete_jobs_count' => $pendingJobs,
            'failed_delete_jobs_count' => $failedJobs,
            'error_count' => array_sum($errors),
            'error_counts' => $errors,
        ];
    }

    private function deltaReport(
        string $status,
        int $fromRevision,
        int $toRevision,
        int $eventCount,
        int $upserts,
        int $deletes,
        array $errors,
        int $pendingJobs = 0,
        int $failedJobs = 0,
    ): array {
        ksort($errors);

        return [
            'schema_version' => self::REPORT_SCHEMA_VERSION,
            'status' => $status,
            'from_revision' => $fromRevision,
            'to_revision' => $toRevision,
            'event_count' => $eventCount,
            'upsert_count' => $upserts,
            'delete_count' => $deletes,
            'pending_delete_jobs_count' => $pendingJobs,
            'failed_delete_jobs_count' => $failedJobs,
            'error_count' => array_sum($errors),
            'error_counts' => $errors,
        ];
    }

    private function addError(array &$errors, string $code, int $count = 1): void
    {
        $errors[$code] = ($errors[$code] ?? 0) + $count;
    }
}
