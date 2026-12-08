<?php

namespace App\Http\Controllers\Api;

use App\Contracts\Storage\PrivateObjectStorage;
use App\Http\Controllers\Controller;
use App\Jobs\DeletePrivateObjectJob;
use App\Models\UserMedia;
use App\Services\Storage\PrivateMediaMigrationJournal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class UserMediaController extends Controller
{
    public function __construct(
        private readonly PrivateObjectStorage $storage,
        private readonly PrivateMediaMigrationJournal $migrationJournal,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $purpose = (string) $request->input('purpose');
        $fileRules = $purpose === 'avatar'
            ? [
                'required',
                'file',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'mimetypes:image/jpeg,image/png,image/webp',
                'dimensions:max_width=4096,max_height=4096',
                'max:5120',
            ]
            : [
                'required',
                'file',
                'mimes:pdf,txt',
                'mimetypes:application/pdf,text/plain',
                'max:10240',
            ];

        $request->validate([
            'purpose' => ['required', 'string', 'in:avatar,attachment'],
            'file' => $fileRules,
        ]);

        $file = $request->file('file');
        $mimeType = (string) $file->getMimeType();
        $extension = match ($mimeType) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'application/pdf' => 'pdf',
            'text/plain' => 'txt',
            default => throw new \RuntimeException('The validated media type is not supported.'),
        };

        $mediaId = (string) Str::uuid();
        $objectKey = sprintf(
            'users/%d/media/%s.%s',
            (int) $request->user()->getKey(),
            $mediaId,
            $extension,
        );
        $realPath = $file->getRealPath();
        $sizeBytes = (int) $file->getSize();
        $checksum = is_string($realPath) ? hash_file('sha256', $realPath) : false;

        if (! is_string($realPath) || ! is_string($checksum)) {
            throw new \RuntimeException('The uploaded media could not be read safely.');
        }

        $stream = fopen($realPath, 'rb');
        if (! is_resource($stream)) {
            throw new \RuntimeException('The uploaded media stream could not be opened.');
        }

        $originalName = basename(str_replace('\\', '/', (string) $file->getClientOriginalName()));
        $originalName = preg_replace('/[\x00-\x1F\x7F]/u', '', $originalName) ?? 'upload';
        $originalName = trim(mb_substr($originalName, 0, 180));
        $originalName = $originalName !== '' ? $originalName : 'upload';

        $quotaBytes = max(0, (int) config('filesystems.user_media_quota_bytes', 0));

        try {
            $media = DB::transaction(function () use (
                $request,
                $purpose,
                $objectKey,
                $originalName,
                $mimeType,
                $stream,
                $mediaId,
                $sizeBytes,
                $checksum,
                $quotaBytes,
            ) {
                // Lock the account row to serialize quota checks across concurrent uploads.
                $owner = $request->user()->newQuery()
                    ->lockForUpdate()
                    ->findOrFail($request->user()->getKey());

                $this->migrationJournal->lockAndGetRevision();

                if ($quotaBytes > 0) {
                    $usedBytes = (int) $owner->media()->sum('size_bytes');

                    if ($usedBytes + $sizeBytes > $quotaBytes) {
                        throw ValidationException::withMessages([
                            'file' => 'The account media storage quota would be exceeded.',
                        ]);
                    }
                }

                $this->storage->putStream($objectKey, $stream, $sizeBytes);

                $media = new UserMedia([
                    'purpose' => $purpose,
                    'object_key' => $objectKey,
                    'original_name' => $originalName,
                    'mime_type' => $mimeType,
                    'size_bytes' => $sizeBytes,
                    'checksum_sha256' => $checksum,
                ]);
                $media->setAttribute('id', $mediaId);
                $owner->media()->save($media);
                $this->migrationJournal->recordUpsert($media);

                return $media;
            });
        } catch (Throwable $exception) {
            try {
                // A delete for a key that was never written is harmless.
                $this->storage->delete($objectKey);
            } catch (Throwable $cleanupException) {
                Log::warning('RAVEN23 private media upload compensation failed', [
                    'media_id' => $mediaId,
                    'exception_type' => get_class($cleanupException),
                ]);
            }

            throw $exception;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return response()->json([
            'success' => true,
            'media' => $this->serializeMedia($media),
        ], 201);
    }

    public function show(Request $request, string $mediaId): Response|JsonResponse
    {
        $media = $request->user()->media()->whereKey($mediaId)->firstOrFail();

        return $this->mediaResponse($media);
    }

    public function showTemporary(string $ownerId, string $mediaId): Response|JsonResponse
    {
        $media = UserMedia::query()
            ->where('user_id', $ownerId)
            ->whereKey($mediaId)
            ->firstOrFail();

        return $this->mediaResponse($media);
    }

    public function destroy(Request $request, string $mediaId): JsonResponse
    {
        DB::transaction(function () use ($request, $mediaId): void {
            // Keep the same owner -> journal -> media lock order as uploads and account deletion.
            $owner = $request->user()->newQuery()
                ->lockForUpdate()
                ->findOrFail($request->user()->getKey());

            $this->migrationJournal->lockAndGetRevision();

            $media = $owner->media()
                ->whereKey($mediaId)
                ->lockForUpdate()
                ->firstOrFail();

            $this->migrationJournal->recordDelete($media, 'user_delete');
            DeletePrivateObjectJob::dispatch($media->object_key);
            $media->delete();
        });

        return response()->json([
            'success' => true,
            'deletion_queued' => true,
        ], 202);
    }

    private function mediaResponse(UserMedia $media): Response|JsonResponse
    {
        $stream = $this->storage->getStream($media->object_key);

        if ($stream === null) {
            return response()->json([
                'success' => false,
                'message' => 'The requested media file was not found.',
            ], 404);
        }

        $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', $media->original_name) ?: 'download';
        $disposition = $media->purpose === 'avatar' ? 'inline' : 'attachment';

        return response()->stream(
            static function () use ($stream): void {
                try {
                    fpassthru($stream);
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
            },
            200,
            [
                'Content-Type' => $media->mime_type,
                'Content-Length' => (string) ((int) $media->size_bytes),
                'Content-Disposition' => $disposition.'; filename="'.$filename.'"',
                'Cache-Control' => 'private, no-store, max-age=0',
                'Pragma' => 'no-cache',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    private function serializeMedia(UserMedia $media): array
    {
        $expiresAt = now()->addMinutes((int) config('filesystems.private_media_url_ttl_minutes', 5));

        return [
            'id' => (string) $media->getKey(),
            'purpose' => $media->purpose,
            'original_name' => $media->original_name,
            'mime_type' => $media->mime_type,
            'size_bytes' => (int) $media->size_bytes,
            'checksum_sha256' => $media->checksum_sha256,
            'created_at' => optional($media->created_at)->toISOString(),
            'download_url' => route('api.v1.user.media.show', ['media' => $media->getKey()]),
            'temporary_download_url' => URL::temporarySignedRoute(
                'api.v1.user.media.temporary',
                $expiresAt,
                ['owner' => $media->user_id, 'media' => $media->getKey()],
            ),
            'download_url_expires_at' => $expiresAt->toISOString(),
        ];
    }
}
