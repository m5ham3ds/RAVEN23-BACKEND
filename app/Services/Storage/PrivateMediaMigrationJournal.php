<?php

namespace App\Services\Storage;

use App\Models\UserMedia;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class PrivateMediaMigrationJournal
{
    private const STATE_TABLE = 'private_media_migration_state';

    private const EVENT_TABLE = 'private_media_migration_events';

    public function enabled(): bool
    {
        return (bool) config('filesystems.private_media_migration_journal_enabled', false);
    }

    /**
     * Acquire the mutation barrier and return the current high-water mark.
     * The lock is held by the caller's surrounding database transaction.
     */
    public function lockAndGetRevision(): int
    {
        if (! $this->enabled()) {
            return 0;
        }

        $this->assertTransaction();
        $state = $this->lockedState();

        // An UPDATE forces a write lock on SQLite, where SELECT FOR UPDATE
        // is otherwise ignored. It also serializes writers on PostgreSQL.
        DB::table(self::STATE_TABLE)
            ->where('id', 1)
            ->update(['updated_at' => now()]);

        return (int) $state->revision;
    }

    public function recordUpsert(UserMedia $media): ?int
    {
        return $this->append($media, 'upsert', null);
    }

    public function recordDelete(UserMedia $media, string $reason): ?int
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $reason) !== 1) {
            throw new RuntimeException('The private media journal reason is invalid.');
        }

        return $this->append($media, 'delete', $reason);
    }

    private function append(UserMedia $media, string $eventType, ?string $reason): ?int
    {
        if (! $this->enabled()) {
            return null;
        }

        $this->assertTransaction();
        $state = $this->lockedState();
        $revision = (int) $state->revision + 1;

        DB::table(self::STATE_TABLE)
            ->where('id', 1)
            ->update([
                'revision' => $revision,
                'updated_at' => now(),
            ]);

        DB::table(self::EVENT_TABLE)->insert([
            'revision' => $revision,
            'event_uuid' => (string) Str::uuid(),
            'media_id' => (string) $media->getKey(),
            'owner_id' => (int) $media->user_id,
            'event_type' => $eventType,
            'object_key' => (string) $media->object_key,
            'original_name' => (string) $media->original_name,
            'purpose' => (string) $media->purpose,
            'mime_type' => (string) $media->mime_type,
            'size_bytes' => (int) $media->size_bytes,
            'checksum_sha256' => (string) $media->checksum_sha256,
            'media_created_at' => $media->created_at ?? now(),
            'media_updated_at' => $media->updated_at ?? now(),
            'reason' => $reason,
            'recorded_at' => now(),
        ]);

        return $revision;
    }

    private function lockedState(): object
    {
        $state = DB::table(self::STATE_TABLE)
            ->where('id', 1)
            ->lockForUpdate()
            ->first();

        if ($state === null) {
            throw new RuntimeException('The private media migration journal is not initialized.');
        }

        return $state;
    }

    private function assertTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new RuntimeException('Private media journal writes require an active database transaction.');
        }
    }
}
