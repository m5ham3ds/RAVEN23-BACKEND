<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;
use Laravel\Sanctum\PersonalAccessToken;

class RecentlyWatchedSyncController extends Controller
{
    private const MAX_BATCH = 450;

    private const CLOCK_SKEW_LIMIT_MS = 86_400_000;

    private const TOMBSTONE_RETENTION_MS = 7_776_000_000;

    private const SYNC_CURSOR_TTL_SECONDS = 1_800;

    /**
     * Merge progress uploads and return the caller's changes since its cursor.
     * All identifiers and revisions are scoped to the authenticated account.
     */
    public function sync(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'since_revision' => ['sometimes', 'integer', 'min:0'],
            'sync_contract_version' => ['sometimes', 'integer', 'in:1,2'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'cursor' => ['sometimes', 'nullable', 'string', 'max:4096'],
            'client_time_utc' => ['required', 'integer', 'min:1'],
            'upload_only' => ['sometimes', 'boolean', 'prohibits:since_revision,cursor,limit'],

            'movies' => ['sometimes', 'array', 'max:'.self::MAX_BATCH],
            'movies.*' => ['required', 'array'],
            'movies.*.id' => ['sometimes', 'integer', 'min:1'],
            'movies.*.movie_id' => ['required', 'integer', 'min:1'],
            'movies.*.title' => ['sometimes', 'nullable', 'string', 'max:500'],
            'movies.*.release_year' => ['sometimes', 'nullable', 'integer', 'min:1800', 'max:3000'],
            'movies.*.elapsed' => ['required', 'integer', 'min:0'],
            'movies.*.remaining' => ['required', 'integer', 'min:0'],
            'movies.*.date_watched' => ['sometimes', 'nullable', 'string', 'max:64'],
            'movies.*.poster_path' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'movies.*.backdrop_path' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'movies.*.updated_at_utc' => ['required', 'integer', 'min:1'],
            'movies.*.deleted_at_utc' => ['sometimes', 'nullable', 'integer', 'min:1'],

            'episodes' => ['sometimes', 'array', 'max:'.self::MAX_BATCH],
            'episodes.*' => ['required', 'array'],
            'episodes.*.id' => ['sometimes', 'integer', 'min:1'],
            'episodes.*.episode_id' => ['required', 'integer', 'min:1'],
            'episodes.*.series_id' => ['required', 'integer', 'min:1'],
            'episodes.*.series_name' => ['sometimes', 'nullable', 'string', 'max:500'],
            'episodes.*.episode_name' => ['sometimes', 'nullable', 'string', 'max:500'],
            'episodes.*.episode_num' => ['required', 'integer', 'min:0'],
            'episodes.*.season_num' => ['required', 'integer', 'min:0'],
            'episodes.*.elapsed' => ['required', 'integer', 'min:0'],
            'episodes.*.remaining' => ['required', 'integer', 'min:0'],
            'episodes.*.date_added' => ['sometimes', 'nullable', 'string', 'max:64'],
            'episodes.*.poster_path' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'episodes.*.backdrop_path' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'episodes.*.updated_at_utc' => ['required', 'integer', 'min:1'],
            'episodes.*.deleted_at_utc' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);

        $userId = (int) $request->user()->getAuthIdentifier();
        $serverTime = $this->nowUtcMilliseconds();
        $contractVersion = (int) ($validated['sync_contract_version'] ?? 1);
        $sinceRevision = array_key_exists('since_revision', $validated)
            ? (int) $validated['since_revision']
            : 0;
        $full = $sinceRevision === 0;
        $uploadOnly = (bool) ($validated['upload_only'] ?? false);
        if ($uploadOnly && $contractVersion !== 2) {
            return response()->json([
                'success' => false,
                'code' => 'upload_only_requires_v2',
            ], 422);
        }
        $deviceContext = $contractVersion === 2
            ? $this->authenticatedDeviceContext($request, $userId)
            : null;

        if ($contractVersion === 2 && $deviceContext === null) {
            return response()->json([
                'success' => false,
                'code' => 'device_identity_required',
                'message' => 'A registered device-bound Sanctum session is required for sync contract v2.',
            ], 422);
        }

        if ($this->hasFutureTimestamp($validated, $serverTime)) {
            return response()->json([
                'success' => false,
                'error' => 'clock_skew_detected',
                'server_time_utc' => $serverTime,
            ], 422);
        }

        if ($contractVersion !== 2 && (array_key_exists('limit', $validated) || array_key_exists('cursor', $validated))) {
            return response()->json(['success' => false, 'code' => 'pagination_requires_v2'], 422);
        }

        if (isset($validated['cursor'])) {
            return $this->continuePagedSync($request, $validated, $userId);
        }

        $pagedLimit = isset($validated['limit']) ? (int) $validated['limit'] : null;

        $result = DB::transaction(function () use (
            $validated,
            $userId,
            $serverTime,
            $sinceRevision,
            $full,
            $contractVersion,
            $deviceContext,
            $pagedLimit,
            $uploadOnly,
        ): array {
            $connection = DB::connection();
            $connection->table('user_sync_revisions')->insertOrIgnore([
                'user_id' => $userId,
                'domain' => 'recent',
                'revision' => 0,
                'minimum_retained_revision' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $state = $connection->table('user_sync_revisions')
                ->where('user_id', $userId)
                ->where('domain', 'recent')
                ->lockForUpdate()
                ->first();
            $revision = (int) $state->revision;
            $minimumRetainedRevision = (int) $state->minimum_retained_revision;

            if ($contractVersion === 1 && $minimumRetainedRevision > 0) {
                return [
                    'sync_contract_upgrade_required' => true,
                    'minimum_retained_revision' => $minimumRetainedRevision,
                    'revision' => $revision,
                ];
            }

            if ($sinceRevision > $revision) {
                return ['revision_ahead' => true, 'revision' => $revision];
            }

            $effectiveSinceRevision = $sinceRevision;
            $effectiveFull = $full;
            $requiresFullSync = false;
            $checkpointId = null;

            if ($contractVersion === 2 && $uploadOnly === false) {
                $checkpoint = $connection->table('user_device_sync_checkpoints')
                    ->where('user_id', $userId)
                    ->where('user_device_id', $deviceContext['user_device_id'])
                    ->where('domain', 'recent')
                    ->lockForUpdate()
                    ->first();

                if ($checkpoint === null) {
                    $checkpointId = $connection->table('user_device_sync_checkpoints')->insertGetId([
                        'user_id' => $userId,
                        'user_device_id' => $deviceContext['user_device_id'],
                        'domain' => 'recent',
                        'acknowledged_revision' => 0,
                        'issued_revision' => null,
                        'issued_is_full_snapshot' => false,
                        'last_full_snapshot_revision' => null,
                        'last_acknowledged_at' => null,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $checkpoint = $connection->table('user_device_sync_checkpoints')
                        ->where('id', $checkpointId)
                        ->lockForUpdate()
                        ->first();
                } else {
                    $checkpointId = (int) $checkpoint->id;
                }

                $acknowledgedRevision = (int) $checkpoint->acknowledged_revision;
                $hasFullSnapshot = $checkpoint->last_full_snapshot_revision !== null;
                $requiresFullSync = $hasFullSnapshot === false
                    || $acknowledgedRevision < $minimumRetainedRevision
                    || $sinceRevision < $minimumRetainedRevision
                    || $sinceRevision < $acknowledgedRevision;

                if ($requiresFullSync === false && $sinceRevision > $acknowledgedRevision) {
                    return [
                        'ack_required' => true,
                        'acknowledged_revision' => $acknowledgedRevision,
                        'revision' => $revision,
                    ];
                }

                $hasUploads = ($validated['movies'] ?? []) !== []
                    || ($validated['episodes'] ?? []) !== [];

                if ($requiresFullSync && $hasUploads && $uploadOnly === false) {
                    return [
                        'full_sync_required' => true,
                        'minimum_retained_revision' => $minimumRetainedRevision,
                        'revision' => $revision,
                    ];
                }

                if ($requiresFullSync) {
                    $effectiveSinceRevision = 0;
                    $effectiveFull = true;
                }
            }

            $uploads = ['movies' => [], 'episodes' => []];
            $conflicts = ['movie' => [], 'episode' => []];

            foreach ($validated['movies'] ?? [] as $movie) {
                $this->mergeUpload(
                    $connection,
                    $userId,
                    'movie',
                    (int) $movie['movie_id'],
                    $movie,
                    $revision,
                    $conflicts['movie'],
                    $uploads['movies'],
                    $serverTime,
                );
            }

            foreach ($validated['episodes'] ?? [] as $episode) {
                $this->mergeUpload(
                    $connection,
                    $userId,
                    'episode',
                    (int) $episode['episode_id'],
                    $episode,
                    $revision,
                    $conflicts['episode'],
                    $uploads['episodes'],
                    $serverTime,
                );
            }

            $connection->table('user_sync_revisions')
                ->where('id', $state->id)
                ->update(['revision' => $revision, 'updated_at' => now()]);

            $minimumRetainedRevision = $this->pruneExpiredTombstones(
                $connection,
                $userId,
                (int) $state->id,
                $minimumRetainedRevision,
                $serverTime,
            );

            if ($uploadOnly) {
                return [
                    'upload_only' => true,
                    'server_revision' => $revision,
                    'uploads' => $uploads,
                    'conflicts' => $conflicts,
                    'minimum_retained_revision' => $minimumRetainedRevision,
                ];
            }

            $pagination = null;
            if ($contractVersion === 2 && $pagedLimit !== null) {
                $pagination = $this->createSnapshotPage(
                    $connection, $userId, $deviceContext, $effectiveSinceRevision, $revision,
                    $effectiveFull, $requiresFullSync, $minimumRetainedRevision,
                    $pagedLimit, $conflicts, $serverTime,
                );
                $movies = $pagination['movies'];
                $episodes = $pagination['episodes'];
            } else {
                $movies = $this->pullRows($connection, $userId, 'movie', $effectiveSinceRevision, $effectiveFull, $conflicts['movie'], $serverTime);
                $episodes = $this->pullRows($connection, $userId, 'episode', $effectiveSinceRevision, $effectiveFull, $conflicts['episode'], $serverTime);
            }

            if ($contractVersion === 2) {
                $connection->table('user_device_sync_checkpoints')
                    ->where('id', $checkpointId)
                    ->update([
                        'issued_revision' => $revision,
                        'issued_is_full_snapshot' => $effectiveFull,
                        'issued_snapshot_id' => $pagination['snapshot_id'] ?? null,
                        'updated_at' => now(),
                    ]);
            }

            return [
                'revision_ahead' => false,
                'server_revision' => $revision,
                'movies' => $movies,
                'episodes' => $episodes,
                'uploads' => $uploads,
                'requires_full_sync' => $requiresFullSync,
                'minimum_retained_revision' => $minimumRetainedRevision,
                'paged' => $pagination !== null,
                'snapshot_id' => $pagination['snapshot_id'] ?? null,
                'has_more' => $pagination['has_more'] ?? false,
                'next_cursor' => $pagination['next_cursor'] ?? null,
                'page_limit' => $pagination['page_limit'] ?? null,
            ];
        });

        if (($result['sync_contract_upgrade_required'] ?? false) === true) {
            return response()->json([
                'success' => false,
                'code' => 'sync_contract_upgrade_required',
                'requires_full_sync' => true,
                'minimum_retained_revision' => (int) $result['minimum_retained_revision'],
            ], 409);
        }

        if (($result['full_sync_required'] ?? false) === true) {
            return response()->json([
                'success' => false,
                'code' => 'full_sync_required',
                'requires_full_sync' => true,
                'server_revision' => (int) $result['revision'],
                'minimum_retained_revision' => (int) $result['minimum_retained_revision'],
            ], 409);
        }

        if (($result['ack_required'] ?? false) === true) {
            return response()->json([
                'success' => false,
                'code' => 'ack_required',
                'acknowledged_revision' => (int) $result['acknowledged_revision'],
            ], 409);
        }

        if (($result['upload_only'] ?? false) === true) {
            return response()->json([
                'success' => true,
                'upload_only' => true,
                'sync_contract_version' => 2,
                'server_revision' => (int) $result['server_revision'],
                'server_time_utc' => $serverTime,
                'uploads' => $result['uploads'],
                'conflicts' => $result['conflicts'],
            ]);
        }

        if (($result['revision_ahead'] ?? false) === true) {
            return response()->json([
                'success' => false,
                'errors' => [
                    'since_revision' => ['The client revision is ahead of the server. A full sync is required.'],
                ],
            ], 422);
        }

        $response = [
            'success' => true,
            'server_revision' => (int) $result['server_revision'],
            'server_time_utc' => $serverTime,
            'movies' => $result['movies'],
            'episodes' => $result['episodes'],
            'uploads' => $result['uploads'],
            'full' => $contractVersion === 2 && (($result['requires_full_sync'] ?? false) === true)
                ? true
                : $full,
            'requires_full_sync' => $contractVersion === 2
                ? (bool) $result['requires_full_sync']
                : false,
        ];

        if ($contractVersion === 2) {
            $response['sync_contract_version'] = 2;
            $response['snapshot_revision'] = (int) $result['server_revision'];
            $response['minimum_retained_revision'] = (int) $result['minimum_retained_revision'];
            $response['ack_required'] = true;
            if (($result['paged'] ?? false) === true) {
                $response['snapshot_id'] = (string) $result['snapshot_id'];
                $response['page_limit'] = (int) $result['page_limit'];
                $response['has_more'] = (bool) $result['has_more'];
                $response['next_cursor'] = $result['next_cursor'];
            }
        }

        return response()->json($response);
    }

    public function acknowledge(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sync_contract_version' => ['required', 'integer', 'in:2'],
            'snapshot_revision' => ['required', 'integer', 'min:0'],
        ]);

        $userId = (int) $request->user()->getAuthIdentifier();
        $deviceContext = $this->authenticatedDeviceContext($request, $userId);

        if ($deviceContext === null) {
            return response()->json([
                'success' => false,
                'code' => 'device_identity_required',
            ], 422);
        }

        $snapshotRevision = (int) $validated['snapshot_revision'];

        $result = DB::transaction(function () use (
            $userId,
            $deviceContext,
            $snapshotRevision,
        ): array {
            $connection = DB::connection();
            $state = $connection->table('user_sync_revisions')
                ->where('user_id', $userId)
                ->where('domain', 'recent')
                ->lockForUpdate()
                ->first();

            $checkpoint = $connection->table('user_device_sync_checkpoints')
                ->where('user_id', $userId)
                ->where('user_device_id', $deviceContext['user_device_id'])
                ->where('domain', 'recent')
                ->lockForUpdate()
                ->first();

            if ($state === null || $checkpoint === null) {
                return ['valid' => false, 'code' => 'full_sync_required'];
            }

            $issuedSnapshotId = $checkpoint->issued_snapshot_id;
            if ($issuedSnapshotId !== null) {
                $issuedSnapshot = $connection->table('user_recent_media_sync_snapshots')
                    ->where('id', $issuedSnapshotId)
                    ->where('user_id', $userId)
                    ->where('user_device_id', $deviceContext['user_device_id'])
                    ->where('domain', 'recent')
                    ->first();
                if ($issuedSnapshot === null || $issuedSnapshot->completed_at === null
                    || strtotime((string) $issuedSnapshot->expires_at) <= now()->timestamp
                    || (int) $issuedSnapshot->snapshot_revision !== $snapshotRevision) {
                    return ['valid' => false, 'code' => 'invalid_sync_ack'];
                }
            }

            $acknowledgedRevision = (int) $checkpoint->acknowledged_revision;
            if (
                $snapshotRevision === $acknowledgedRevision
                && $checkpoint->last_full_snapshot_revision !== null
            ) {
                return ['valid' => true, 'revision' => $acknowledgedRevision];
            }

            if (
                $snapshotRevision < $acknowledgedRevision
                || $checkpoint->issued_revision === null
                || $snapshotRevision !== (int) $checkpoint->issued_revision
                || $snapshotRevision > (int) $state->revision
            ) {
                return ['valid' => false, 'code' => 'invalid_sync_ack'];
            }

            $updates = [
                'acknowledged_revision' => $snapshotRevision,
                'last_acknowledged_at' => now(),
                'issued_revision' => null,
                'issued_is_full_snapshot' => false,
                'issued_snapshot_id' => null,
                'updated_at' => now(),
            ];

            if ((bool) $checkpoint->issued_is_full_snapshot) {
                $updates['last_full_snapshot_revision'] = $snapshotRevision;
            }

            $connection->table('user_device_sync_checkpoints')
                ->where('id', $checkpoint->id)
                ->update($updates);
            if ($issuedSnapshotId !== null) {
                $connection->table('user_recent_media_sync_snapshots')->where('id', $issuedSnapshotId)->delete();
            }

            return ['valid' => true, 'revision' => $snapshotRevision];
        });

        if ($result['valid'] === false) {
            return response()->json([
                'success' => false,
                'code' => $result['code'],
            ], 409);
        }

        return response()->json([
            'success' => true,
            'sync_contract_version' => 2,
            'acknowledged_revision' => (int) $result['revision'],
        ]);
    }

    private function createSnapshotPage($connection, int $userId, array $deviceContext, int $sinceRevision, int $snapshotRevision, bool $full, bool $requiresFullSync, int $minimumRetainedRevision, int $limit, array $conflicts, int $serverTime): array
    {
        $snapshotId = (string) Str::uuid();
        $now = now();

        $connection->table('user_recent_media_sync_snapshots')
            ->where('user_id', $userId)->where('user_device_id', $deviceContext['user_device_id'])->where('domain', 'recent')->delete();

        $expiredIds = $connection->table('user_recent_media_sync_snapshots')->where('expires_at', '<=', $now)
            ->orderBy('expires_at')->limit(1000)->pluck('id')->all();
        if ($expiredIds !== []) {
            $connection->table('user_recent_media_sync_snapshots')->whereIn('id', $expiredIds)->delete();
        }

        $connection->table('user_recent_media_sync_snapshots')->insert([
            'id' => $snapshotId, 'user_id' => $userId, 'user_device_id' => $deviceContext['user_device_id'],
            'domain' => 'recent', 'since_revision' => $sinceRevision, 'snapshot_revision' => $snapshotRevision,
            'server_time_utc' => $serverTime, 'is_full_snapshot' => $full, 'requires_full_sync' => $requiresFullSync,
            'minimum_retained_revision' => $minimumRetainedRevision, 'page_limit' => $limit, 'completed_at' => null,
            'expires_at' => $now->copy()->addSeconds(self::SYNC_CURSOR_TTL_SECONDS), 'created_at' => $now, 'updated_at' => $now,
        ]);

        foreach (['movie', 'episode'] as $type) {
            $source = $connection->table('user_recent_media')->where('user_id', $userId)->where('media_type', $type);
            if ($full === false) {
                $typeConflicts = array_values(array_unique(array_map(static fn ($id): int => (int) $id, $conflicts[$type] ?? [])));
                $source->where(static function ($query) use ($sinceRevision, $typeConflicts): void {
                    $query->where('revision', '>', $sinceRevision);
                    if ($typeConflicts !== []) {
                        $query->orWhereIn('media_id', $typeConflicts);
                    }
                });
            }
            $selection = $source->selectRaw(
                '? as snapshot_id, media_type, media_id, metadata, elapsed, remaining, updated_at_utc, deleted_at_utc, revision',
                [$snapshotId],
            );
            $connection->table('user_recent_media_sync_snapshot_rows')->insertUsing(
                ['snapshot_id', 'media_type', 'media_id', 'metadata', 'elapsed', 'remaining', 'updated_at_utc', 'deleted_at_utc', 'revision'],
                $selection,
            );
        }

        $rows = $this->snapshotRowsPage($connection, $snapshotId, null, $limit);
        $hasMore = $rows->count() > $limit;
        $visibleRows = $rows->take($limit);
        if ($hasMore === false) {
            $connection->table('user_recent_media_sync_snapshots')->where('id', $snapshotId)
                ->update(['completed_at' => now(), 'updated_at' => now()]);
        }

        $last = $visibleRows->last();
        $next = $hasMore && $last !== null ? $this->encodeSyncCursor([
            'v' => 2, 'domain' => 'recent', 'user_id' => $userId, 'device_id' => $deviceContext['device_id'],
            'snapshot_id' => $snapshotId, 'since_revision' => $sinceRevision, 'snapshot_revision' => $snapshotRevision,
            'last_revision' => (int) $last->revision, 'last_type' => (string) $last->media_type,
            'last_media_id' => (int) $last->media_id, 'limit' => $limit, 'issued_at' => now()->timestamp,
        ]) : null;

        $movies = [];
        $episodes = [];
        foreach ($visibleRows as $row) {
            $item = $this->serializeSnapshotRow($row, (string) $row->media_type, $serverTime);
            if ($row->media_type === 'movie') {
                $movies[] = $item;
            } else {
                $episodes[] = $item;
            }
        }

        return ['snapshot_id' => $snapshotId, 'movies' => $movies, 'episodes' => $episodes,
            'has_more' => $hasMore, 'next_cursor' => $next, 'page_limit' => $limit];
    }

    private function continuePagedSync(Request $request, array $validated, int $userId): JsonResponse
    {
        if (($validated['movies'] ?? []) !== [] || ($validated['episodes'] ?? []) !== []) {
            return response()->json(['success' => false, 'code' => 'paged_pull_read_only', 'requires_full_sync' => false], 409);
        }

        $device = $this->authenticatedDeviceContext($request, $userId);
        $claims = $this->decodeSyncCursor((string) $validated['cursor']);
        if ($device === null || $claims === null || ($claims['v'] ?? null) !== 2
            || ($claims['domain'] ?? null) !== 'recent' || (int) ($claims['user_id'] ?? -1) !== $userId
            || (string) ($claims['device_id'] ?? '') !== $device['device_id']
            || (int) ($claims['limit'] ?? 0) < 1 || (int) ($claims['limit'] ?? 0) > 200
            || isset(
                $claims['snapshot_id'],
                $claims['snapshot_revision'],
                $claims['since_revision'],
                $claims['last_revision'],
                $claims['last_type'],
                $claims['last_media_id'],
                $claims['issued_at'],
            ) === false
            || in_array($claims['last_type'], ['movie', 'episode'], true) === false) {
            return $this->invalidCursorResponse();
        }

        $now = now()->timestamp;
        if ((int) $claims['issued_at'] > $now + 60) {
            return $this->invalidCursorResponse();
        }
        if ($now - (int) $claims['issued_at'] > self::SYNC_CURSOR_TTL_SECONDS) {
            return response()->json(['success' => false, 'code' => 'cursor_expired', 'requires_full_sync' => true], 409);
        }
        if ((array_key_exists('since_revision', $validated) && (int) $validated['since_revision'] !== (int) $claims['since_revision'])
            || (array_key_exists('limit', $validated) && (int) $validated['limit'] !== (int) $claims['limit'])) {
            return $this->invalidCursorResponse();
        }

        $snapshot = DB::table('user_recent_media_sync_snapshots')->where('id', $claims['snapshot_id'])
            ->where('user_id', $userId)->where('user_device_id', $device['user_device_id'])->where('domain', 'recent')->first();
        if ($snapshot === null || strtotime((string) $snapshot->expires_at) <= $now) {
            return response()->json(['success' => false, 'code' => 'cursor_expired', 'requires_full_sync' => true], 409);
        }

        $checkpoint = DB::table('user_device_sync_checkpoints')->where('user_id', $userId)
            ->where('user_device_id', $device['user_device_id'])->where('domain', 'recent')->first();
        if ($checkpoint === null || $checkpoint->issued_snapshot_id === null
            || (string) $checkpoint->issued_snapshot_id !== (string) $snapshot->id
            || (int) $checkpoint->issued_revision !== (int) $snapshot->snapshot_revision
            || (int) $claims['snapshot_revision'] !== (int) $snapshot->snapshot_revision
            || (int) $claims['since_revision'] !== (int) $snapshot->since_revision) {
            return $this->invalidCursorResponse();
        }

        $rows = $this->snapshotRowsPage(DB::connection(), (string) $snapshot->id, [
            'revision' => (int) $claims['last_revision'], 'type' => (string) $claims['last_type'],
            'media_id' => (int) $claims['last_media_id'],
        ], (int) $claims['limit']);
        $hasMore = $rows->count() > (int) $claims['limit'];
        $visibleRows = $rows->take((int) $claims['limit']);
        if ($hasMore === false) {
            DB::table('user_recent_media_sync_snapshots')->where('id', $snapshot->id)->whereNull('completed_at')
                ->update(['completed_at' => now(), 'updated_at' => now()]);
        }

        $last = $visibleRows->last();
        $next = $hasMore && $last !== null ? $this->encodeSyncCursor([
            'v' => 2, 'domain' => 'recent', 'user_id' => $userId, 'device_id' => $device['device_id'],
            'snapshot_id' => (string) $snapshot->id, 'since_revision' => (int) $snapshot->since_revision,
            'snapshot_revision' => (int) $snapshot->snapshot_revision, 'last_revision' => (int) $last->revision,
            'last_type' => (string) $last->media_type, 'last_media_id' => (int) $last->media_id,
            'limit' => (int) $claims['limit'], 'issued_at' => (int) $claims['issued_at'],
        ]) : null;

        $movies = [];
        $episodes = [];
        foreach ($visibleRows as $row) {
            $item = $this->serializeSnapshotRow($row, (string) $row->media_type, (int) $snapshot->server_time_utc);
            if ($row->media_type === 'movie') {
                $movies[] = $item;
            } else {
                $episodes[] = $item;
            }
        }

        return response()->json([
            'success' => true, 'sync_contract_version' => 2,
            'server_revision' => (int) $snapshot->snapshot_revision,
            'snapshot_revision' => (int) $snapshot->snapshot_revision,
            'server_time_utc' => (int) $snapshot->server_time_utc,
            'movies' => $movies, 'episodes' => $episodes,
            'uploads' => ['movies' => [], 'episodes' => []],
            'full' => (bool) $snapshot->is_full_snapshot,
            'requires_full_sync' => (bool) $snapshot->requires_full_sync,
            'minimum_retained_revision' => (int) $snapshot->minimum_retained_revision,
            'ack_required' => true, 'snapshot_id' => (string) $snapshot->id,
            'page_limit' => (int) $snapshot->page_limit, 'has_more' => $hasMore, 'next_cursor' => $next,
        ]);
    }

    private function invalidCursorResponse(): JsonResponse
    {
        return response()->json(['success' => false, 'code' => 'cursor_invalid', 'requires_full_sync' => true], 409);
    }

    private function snapshotRowsPage($connection, string $snapshotId, ?array $after, int $limit)
    {
        $query = $connection->table('user_recent_media_sync_snapshot_rows')->where('snapshot_id', $snapshotId);
        if ($after !== null) {
            $query->where(static function ($outer) use ($after): void {
                $outer->where('revision', '>', $after['revision'])
                    ->orWhere(static function ($sameRevision) use ($after): void {
                        $sameRevision->where('revision', $after['revision'])
                            ->where(static function ($sameType) use ($after): void {
                                $sameType->where('media_type', '>', $after['type'])
                                    ->orWhere(static function ($sameKey) use ($after): void {
                                        $sameKey->where('media_type', $after['type'])->where('media_id', '>', $after['media_id']);
                                    });
                            });
                    });
            });
        }

        return $query->orderBy('revision')->orderBy('media_type')->orderBy('media_id')->limit($limit + 1)->get();
    }

    private function serializeSnapshotRow(object $row, string $type, int $serverTime): array
    {
        $metadata = json_decode((string) $row->metadata, true);
        $metadata = is_array($metadata) ? $metadata : [];
        $idField = $type === 'movie' ? 'movie_id' : 'episode_id';

        return [
            ...$metadata, 'id' => (int) $row->media_id, $idField => (int) $row->media_id,
            'elapsed' => (int) $row->elapsed, 'remaining' => (int) $row->remaining,
            'updated_at_utc' => (int) $row->updated_at_utc,
            'deleted_at_utc' => $row->deleted_at_utc === null ? null : (int) $row->deleted_at_utc,
            'sync_revision' => (int) $row->revision, 'synced_at_utc' => $serverTime,
        ];
    }

    private function encodeSyncCursor(array $claims): string
    {
        $payload = rtrim(strtr(base64_encode(json_encode($claims, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

        return $payload.'.'.hash_hmac('sha256', $payload, (string) config('app.key'));
    }

    private function decodeSyncCursor(string $cursor): ?array
    {
        $parts = explode('.', $cursor);
        if (count($parts) !== 2 || preg_match('/^[A-Za-z0-9_-]+$/D', $parts[0]) !== 1
            || preg_match('/^[a-f0-9]{64}$/D', $parts[1]) !== 1) {
            return null;
        }
        $expected = hash_hmac('sha256', $parts[0], (string) config('app.key'));
        if (hash_equals($expected, $parts[1]) === false) {
            return null;
        }
        $normalized = strtr($parts[0], '-_', '+/');
        $padding = strlen($normalized) % 4;
        if ($padding !== 0) {
            $normalized .= str_repeat('=', 4 - $padding);
        }
        $decoded = base64_decode($normalized, true);
        if ($decoded === false) {
            return null;
        }
        try {
            $claims = json_decode($decoded, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($claims) ? $claims : null;
    }

    private function authenticatedDeviceContext(Request $request, int $userId): ?array
    {
        $token = $request->user()->currentAccessToken();
        if (($token instanceof PersonalAccessToken) === false) {
            return null;
        }

        $deviceId = trim((string) $token->device_id);
        if ($deviceId === '') {
            return null;
        }

        $device = DB::table('user_devices')
            ->where('user_id', $userId)
            ->where('device_id', $deviceId)
            ->first();

        if ($device === null) {
            return null;
        }

        return [
            'device_id' => $deviceId,
            'user_device_id' => (int) $device->id,
        ];
    }

    private function pruneExpiredTombstones(
        $connection,
        int $userId,
        int $revisionStateId,
        int $minimumRetainedRevision,
        int $serverTime,
    ): int {
        $cutoffMilliseconds = $serverTime - self::TOMBSTONE_RETENTION_MS;
        $cutoffTimestamp = gmdate('Y-m-d H:i:s', intdiv($cutoffMilliseconds, 1000));

        $tombstones = $connection->table('user_recent_media')
            ->where('user_id', $userId)
            ->whereNotNull('deleted_at_utc')
            ->where('deleted_at_utc', '<', $cutoffMilliseconds)
            ->get(['id', 'revision']);

        if ($tombstones->isEmpty()) {
            return $minimumRetainedRevision;
        }

        $activeTokens = $connection->table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $userId)
            ->whereNotNull('last_used_at')
            ->where('last_used_at', '>=', $cutoffTimestamp)
            ->where(static function ($query): void {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->get(['device_id']);

        // An active legacy token without a stable device identity cannot ACK.
        // Keep every aged tombstone until that token expires or is revoked.
        $hasActiveUnboundToken = $activeTokens->contains(
            static fn ($token): bool => trim((string) $token->device_id) === '',
        );
        if ($hasActiveUnboundToken) {
            return $minimumRetainedRevision;
        }

        $activeDeviceIds = $activeTokens
            ->pluck('device_id')
            ->map(static fn ($id): string => (string) $id)
            ->unique()
            ->values()
            ->all();

        $acknowledgedByDevice = [];
        if ($activeDeviceIds !== []) {
            $acknowledgedByDevice = $connection->table('user_device_sync_checkpoints as checkpoints')
                ->join('user_devices as devices', 'devices.id', '=', 'checkpoints.user_device_id')
                ->where('checkpoints.user_id', $userId)
                ->where('devices.user_id', $userId)
                ->where('checkpoints.domain', 'recent')
                ->whereIn('devices.device_id', $activeDeviceIds)
                ->pluck('checkpoints.acknowledged_revision', 'devices.device_id')
                ->all();
        }

        $prunableIds = [];
        $highestPrunedRevision = $minimumRetainedRevision;

        foreach ($tombstones as $tombstone) {
            $safeToPrune = true;
            foreach ($activeDeviceIds as $activeDeviceId) {
                if (
                    array_key_exists($activeDeviceId, $acknowledgedByDevice) === false
                    || (int) $acknowledgedByDevice[$activeDeviceId] < (int) $tombstone->revision
                ) {
                    $safeToPrune = false;
                    break;
                }
            }

            if ($safeToPrune) {
                $prunableIds[] = (int) $tombstone->id;
                $highestPrunedRevision = max($highestPrunedRevision, (int) $tombstone->revision);
            }
        }

        if ($prunableIds !== []) {
            $connection->table('user_recent_media')
                ->where('user_id', $userId)
                ->whereIn('id', $prunableIds)
                ->delete();

            if ($highestPrunedRevision > $minimumRetainedRevision) {
                $connection->table('user_sync_revisions')
                    ->where('id', $revisionStateId)
                    ->update([
                        'minimum_retained_revision' => $highestPrunedRevision,
                        'updated_at' => now(),
                    ]);
            }
        }

        return $highestPrunedRevision;
    }

    private function mergeUpload(
        $connection,
        int $userId,
        string $type,
        int $mediaId,
        array $input,
        int &$revision,
        array &$conflicts,
        array &$uploads,
        int $serverTime,
    ): void {
        $idField = $type === 'movie' ? 'movie_id' : 'episode_id';
        $updatedAt = (int) $input['updated_at_utc'];
        $submittedDeletedAt = isset($input['deleted_at_utc']) ? (int) $input['deleted_at_utc'] : null;
        // A later progress update resurrects an older dismissal/finished tombstone.
        $deletedAt = $submittedDeletedAt !== null && $submittedDeletedAt >= $updatedAt
            ? $submittedDeletedAt
            : null;
        $effectiveStamp = max($updatedAt, $deletedAt ?? 0);

        // Acknowledge the exact uploaded row, correcting only its effective
        // UTC stamps so the client can mark the matching local version synced.
        $uploads[] = [
            ...$input,
            'id' => $mediaId,
            $idField => $mediaId,
            'updated_at_utc' => $effectiveStamp,
            'deleted_at_utc' => $deletedAt,
        ];

        $existing = $connection->table('user_recent_media')
            ->where('user_id', $userId)
            ->where('media_type', $type)
            ->where('media_id', $mediaId)
            ->lockForUpdate()
            ->first();

        $existingStamp = $existing === null
            ? 0
            : max((int) $existing->updated_at_utc, (int) ($existing->deleted_at_utc ?? 0));

        if ($effectiveStamp <= $existingStamp) {
            if ($existing !== null) {
                $conflicts[] = $mediaId;
            }

            return;
        }

        $metadata = $this->metadata($input, $type);
        $revision = $revision + 1;

        $values = [
            'metadata' => $this->encodeMetadata($metadata),
            'elapsed' => (int) $input['elapsed'],
            'remaining' => (int) $input['remaining'],
            'updated_at_utc' => $effectiveStamp,
            'deleted_at_utc' => $deletedAt,
            'revision' => $revision,
            'updated_at' => now(),
        ];

        $query = $connection->table('user_recent_media')
            ->where('user_id', $userId)
            ->where('media_type', $type)
            ->where('media_id', $mediaId);

        if ($existing === null) {
            $connection->table('user_recent_media')->insert([
                'user_id' => $userId,
                'media_type' => $type,
                'media_id' => $mediaId,
                ...$values,
                'created_at' => now(),
            ]);
        } else {
            $query->update($values);
        }
    }

    private function pullRows($connection, int $userId, string $type, int $sinceRevision, bool $full, array $conflicts, int $serverTime): array
    {
        $query = $connection->table('user_recent_media')
            ->where('user_id', $userId)
            ->where('media_type', $type);

        if ($full === false) {
            $query->where(function ($builder) use ($sinceRevision, $conflicts): void {
                $builder->where('revision', '>', $sinceRevision);
                if ($conflicts !== []) {
                    $builder->orWhereIn('media_id', array_values(array_unique($conflicts)));
                }
            });
        }

        return $query
            ->orderBy('revision')
            ->orderBy('media_id')
            ->get()
            ->map(function ($row) use ($type, $serverTime): array {
                $metadata = json_decode((string) $row->metadata, true);
                $metadata = is_array($metadata) ? $metadata : [];
                $idField = $type === 'movie' ? 'movie_id' : 'episode_id';

                return [
                    ...$metadata,
                    'id' => (int) $row->media_id,
                    $idField => (int) $row->media_id,
                    'elapsed' => (int) $row->elapsed,
                    'remaining' => (int) $row->remaining,
                    'updated_at_utc' => (int) $row->updated_at_utc,
                    'deleted_at_utc' => $row->deleted_at_utc === null ? null : (int) $row->deleted_at_utc,
                    'sync_revision' => (int) $row->revision,
                    'synced_at_utc' => $serverTime,
                ];
            })
            ->all();
    }

    private function metadata(array $input, string $type): array
    {
        $fields = $type === 'movie'
            ? ['title', 'release_year', 'date_watched', 'poster_path', 'backdrop_path']
            : ['series_id', 'series_name', 'episode_name', 'episode_num', 'season_num', 'date_added', 'poster_path', 'backdrop_path'];

        $metadata = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $input)) {
                $metadata[$field] = $input[$field];
            }
        }

        return $metadata;
    }

    private function hasFutureTimestamp(array $payload, int $serverTime): bool
    {
        $limit = $serverTime + self::CLOCK_SKEW_LIMIT_MS;
        if ((int) $payload['client_time_utc'] > $limit) {
            return true;
        }

        foreach (['movies', 'episodes'] as $field) {
            foreach ($payload[$field] ?? [] as $row) {
                if ((int) $row['updated_at_utc'] > $limit
                    || (isset($row['deleted_at_utc']) && (int) $row['deleted_at_utc'] > $limit)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function nowUtcMilliseconds(): int
    {
        return (int) now()->valueOf();
    }

    /**
     * @throws JsonException
     */
    private function encodeMetadata(array $metadata): string
    {
        return json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
