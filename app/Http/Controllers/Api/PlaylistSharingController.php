<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PlaylistSharingController extends Controller
{
    public function update(Request $request, string $playlist): JsonResponse
    {
        $validated = $request->validate([
            'public' => ['required', 'boolean'],
        ]);

        $userId = (int) $request->user()->getAuthIdentifier();
        $isPublic = (bool) $validated['public'];

        $payload = DB::transaction(function () use ($userId, $playlist, $isPublic): ?array {
            $connection = DB::connection();

            $connection->table('user_sync_revisions')->insertOrIgnore([
                'user_id' => $userId,
                'domain' => 'playlists',
                'revision' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Use the same lock order as PlaylistSyncController to serialize
            // visibility changes with playlist edits and snapshot revisions.
            $state = $connection->table('user_sync_revisions')
                ->where('user_id', $userId)
                ->where('domain', 'playlists')
                ->lockForUpdate()
                ->first();

            $row = $connection->table('user_playlists')
                ->where('user_id', $userId)
                ->where('id', $playlist)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                return null;
            }

            $shareCode = $row->share_code;
            if ($isPublic && $shareCode === null) {
                $shareCode = $this->newShareCode($connection);
            }

            $wasPublic = (bool) $row->is_public;
            if ($wasPublic !== $isPublic || $row->share_code !== $shareCode) {
                $nextRevision = (int) $state->revision + 1;

                $connection->table('user_playlists')
                    ->where('user_id', $userId)
                    ->where('id', $playlist)
                    ->update([
                        'is_public' => $isPublic,
                        'share_code' => $shareCode,
                        'version' => (int) $row->version + 1,
                        'updated_at' => now(),
                    ]);

                $fresh = $connection->table('user_playlists')
                    ->where('user_id', $userId)
                    ->where('id', $playlist)
                    ->first();
                $payload = $this->playlistPayload($fresh);

                $connection->table('user_playlist_changes')->insert([
                    'user_id' => $userId,
                    'revision' => $nextRevision,
                    'entity_type' => 'playlist',
                    'entity_key' => $playlist,
                    'payload' => json_encode(
                        $payload,
                        JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
                    ),
                    'deleted' => false,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $connection->table('user_sync_revisions')
                    ->where('id', $state->id)
                    ->update([
                        'revision' => $nextRevision,
                        'updated_at' => now(),
                    ]);

                return $payload;
            }

            return $this->playlistPayload($row);
        });

        if ($payload === null) {
            return response()->json([
                'success' => false,
                'code' => 'playlist_not_found',
                'message' => 'The playlist was not found.',
            ], 404)->header('Cache-Control', 'no-store');
        }

        return response()->json([
            'success' => true,
            'playlist' => $payload,
        ])->header('Cache-Control', 'no-store');
    }

    public function show(string $code): JsonResponse
    {
        $playlist = DB::table('user_playlists as playlists')
            ->join('users', 'users.id', '=', 'playlists.user_id')
            ->where('playlists.share_code', $code)
            ->where('playlists.is_public', true)
            ->select([
                'playlists.id',
                'playlists.name',
                'playlists.description',
                'playlists.share_code',
                'users.name as owner_name',
            ])
            ->first();

        if ($playlist === null) {
            // Private and unknown codes are deliberately indistinguishable.
            return response()->json([
                'success' => false,
                'code' => 'list_not_found',
                'message' => 'The shared list was not found.',
            ], 404)->header('Cache-Control', 'no-store');
        }

        $items = DB::table('user_playlist_items')
            ->where('playlist_id', $playlist->id)
            ->orderBy('position')
            ->orderBy('media_type')
            ->orderBy('media_id')
            ->get([
                'media_type',
                'media_id',
                'position',
                'title',
                'poster_path',
                'backdrop_path',
                'vote_average',
                'release_date',
                'genre_ids',
                'added_at',
            ])
            ->map(static function (object $item): array {
                $genreIds = $item->genre_ids ?? [];
                if (is_string($genreIds)) {
                    $decoded = json_decode($genreIds, true);
                    $genreIds = is_array($decoded) ? $decoded : [];
                }

                return [
                    'media_type' => (string) $item->media_type,
                    'media_id' => (int) $item->media_id,
                    'position' => (int) $item->position,
                    'title' => (string) $item->title,
                    'poster_path' => $item->poster_path,
                    'backdrop_path' => $item->backdrop_path,
                    'vote_average' => $item->vote_average === null ? null : (float) $item->vote_average,
                    'release_date' => $item->release_date,
                    'genre_ids' => $genreIds,
                    'added_at' => $item->added_at,
                ];
            })
            ->all();

        return response()->json([
            'success' => true,
            'list' => [
                'code' => (string) $playlist->share_code,
                'url' => $this->shareUrl((string) $playlist->share_code),
                'name' => (string) $playlist->name,
                'description' => $playlist->description,
                'owner_name' => $playlist->owner_name,
            ],
            'items' => $items,
        ])->header('Cache-Control', 'no-store');
    }

    private function newShareCode($connection): string
    {
        for ($attempt = 0; $attempt < 8; $attempt++) {
            // The stable client contract requires the fq- plus ten-character form.
            $code = 'fq-'.Str::upper(Str::random(10));
            if (! $connection->table('user_playlists')->where('share_code', $code)->exists()) {
                return $code;
            }
        }

        throw new \RuntimeException('Unable to allocate a unique playlist share code.');
    }

    private function playlistPayload(object $row): array
    {
        $isPublic = (bool) $row->is_public;
        $shareCode = $row->share_code;
        return [
            'id' => (string) $row->id,
            'name' => (string) $row->name,
            'description' => $row->description,
            'version' => (int) $row->version,
            'created_at' => (string) $row->created_at,
            'share_code' => $shareCode,
            'visibility' => $isPublic ? 'public' : 'private',
            'share_url' => $isPublic && $shareCode !== null
                ? $this->shareUrl((string) $shareCode)
                : null,
        ];
    }

    private function shareUrl(string $code): string
    {
        $base = rtrim((string) config(
            'services.raven23_playlists.public_url_base',
            'https://flix.quest/list',
        ), '/');

        return $base.'/'.rawurlencode($code);
    }
}
