<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminReleasesController extends Controller
{
    public function index(): JsonResponse
    {
        $items = DB::table('admin_releases')
            ->orderByDesc('build_number')
            ->orderByDesc('id')
            ->limit(100)
            ->get([
                'id', 'platform', 'channel', 'version', 'build_number',
                'minimum_supported_build', 'download_url', 'release_notes',
                'status', 'force_update', 'published_at', 'created_at', 'updated_at',
            ])
            ->map(fn (object $row): array => $this->releaseDto($row))
            ->values();

        return response()->json([
            'success' => true,
            'data' => ['items' => $items],
        ])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'platform' => ['required', 'string', 'in:android,android_tv'],
            'channel' => ['required', 'string', 'in:stable,beta'],
            'version' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9.+_-]+$/'],
            'build_number' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'minimum_supported_build' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:2147483647'],
            'grace_period_hours' => ['sometimes', 'integer', 'min:0', 'max:2160'],
            'download_url' => ['required', 'url', 'max:2048', 'regex:/^https:\/\//i'],
            'release_notes' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'force_update' => ['sometimes', 'boolean'],
        ]);

        if (
            isset($data['minimum_supported_build'])
            && $data['minimum_supported_build'] !== null
            && (int) $data['minimum_supported_build'] > (int) $data['build_number']
        ) {
            return response()->json([
                'success' => false,
                'message' => 'The minimum supported build cannot be greater than this release build.',
            ], 422);
        }

        $now = now();
        try {
            $id = DB::table('admin_releases')->insertGetId([
                'platform' => $data['platform'],
                'channel' => $data['channel'],
                'version' => $data['version'],
                'build_number' => (int) $data['build_number'],
                'minimum_supported_build' => $data['minimum_supported_build'] ?? null,
                'grace_period_hours' => (int) ($data['grace_period_hours'] ?? 168),
                'download_url' => $data['download_url'],
                'release_notes' => $data['release_notes'] ?? null,
                'status' => 'draft',
                'force_update' => (bool) ($data['force_update'] ?? false),
                'published_at' => null,
                'created_by_user_id' => (int) $request->attributes->get('raven23_admin_user')->getKey(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (QueryException) {
            return response()->json([
                'success' => false,
                'message' => 'A release with this platform, channel and build number already exists.',
            ], 409);
        }

        $this->audit($request, 'admin.release.created', $id);

        return response()->json([
            'success' => true,
            'data' => $this->releaseDto(DB::table('admin_releases')->where('id', $id)->first()),
        ], 201)->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, int $release): JsonResponse
    {
        $row = DB::table('admin_releases')->where('id', $release)->first();
        if ($row === null) {
            return $this->notFound();
        }
        $data = $request->validate([
            'platform' => ['required', 'string', 'in:android,android_tv'],
            'channel' => ['required', 'string', 'in:stable,beta'],
            'version' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9.+_-]+$/'],
            'build_number' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'minimum_supported_build' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:2147483647'],
            'grace_period_hours' => ['sometimes', 'integer', 'min:0', 'max:2160'],
            'download_url' => ['required', 'url', 'max:2048', 'regex:/^https:\/\//i'],
            'release_notes' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'force_update' => ['sometimes', 'boolean'],
        ]);

        if (
            isset($data['minimum_supported_build'])
            && $data['minimum_supported_build'] !== null
            && (int) $data['minimum_supported_build'] > (int) $data['build_number']
        ) {
            return response()->json([
                'success' => false,
                'message' => 'The minimum supported build cannot be greater than this release build.',
            ], 422);
        }

        try {
            DB::table('admin_releases')->where('id', $release)->update([
                'platform' => $data['platform'],
                'channel' => $data['channel'],
                'version' => $data['version'],
                'build_number' => (int) $data['build_number'],
                'minimum_supported_build' => $data['minimum_supported_build'] ?? null,
                'grace_period_hours' => (int) ($data['grace_period_hours'] ?? 168),
                'download_url' => $data['download_url'],
                'release_notes' => $data['release_notes'] ?? null,
                'force_update' => (bool) ($data['force_update'] ?? false),
                'updated_at' => now(),
            ]);
        } catch (QueryException) {
            return response()->json([
                'success' => false,
                'message' => 'A release with this platform, channel and build number already exists.',
            ], 409);
        }

        $this->audit($request, 'admin.release.updated', $release, [
            'status' => (string) $row->status,
            'version' => (string) $data['version'],
            'build_number' => (int) $data['build_number'],
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->releaseDto(DB::table('admin_releases')->where('id', $release)->first()),
        ])->header('Cache-Control', 'no-store');
    }

    public function destroy(Request $request, int $release): JsonResponse
    {
        $deleted = DB::transaction(function () use ($request, $release): bool {
            $row = DB::table('admin_releases')
                ->where('id', $release)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                return false;
            }

            DB::table('admin_releases')->where('id', $release)->delete();
            $this->audit($request, 'admin.release.deleted', $release, [
                'platform' => (string) $row->platform,
                'channel' => (string) $row->channel,
                'version' => (string) $row->version,
                'build_number' => (int) $row->build_number,
                'status' => (string) $row->status,
                'published_at' => $row->published_at,
            ]);

            return true;
        });

        if (! $deleted) {
            return $this->notFound();
        }

        return response()->json([
            'success' => true,
            'data' => ['id' => (string) $release, 'deleted' => true],
        ])->header('Cache-Control', 'no-store');
    }

    public function publish(Request $request, int $release): JsonResponse
    {
        $row = DB::table('admin_releases')->where('id', $release)->first();
        if ($row === null) {
            return $this->notFound();
        }
        if ($row->status === 'blocked') {
            return response()->json([
                'success' => false,
                'message' => 'Restore this release before publishing it again.',
            ], 409);
        }

        $publishedAt = $row->published_at ?: now();
        DB::table('admin_releases')->where('id', $release)->update([
            'status' => 'published',
            'published_at' => $publishedAt,
            'updated_at' => now(),
        ]);
        $this->audit($request, 'admin.release.published', $release);

        return response()->json(['success' => true, 'data' => $this->releaseDto(DB::table('admin_releases')->where('id', $release)->first())]);
    }

    public function block(Request $request, int $release): JsonResponse
    {
        $row = DB::table('admin_releases')->where('id', $release)->first();
        if (! $row) {
            return $this->notFound();
        }
        if ($row->status !== 'published') {
            return response()->json([
                'success' => false,
                'message' => 'Only a published release can be blocked.',
            ], 409);
        }

        DB::table('admin_releases')->where('id', $release)->update([
            'status' => 'blocked',
            'updated_at' => now(),
        ]);
        $this->audit($request, 'admin.release.blocked', $release);

        return response()->json(['success' => true, 'data' => $this->releaseDto(DB::table('admin_releases')->where('id', $release)->first())]);
    }

    public function restore(Request $request, int $release): JsonResponse
    {
        $row = DB::table('admin_releases')->where('id', $release)->first();
        if (! $row) {
            return $this->notFound();
        }
        if ($row->status !== 'blocked') {
            return response()->json([
                'success' => false,
                'message' => 'Only a blocked release can be restored.',
            ], 409);
        }

        $status = $row->published_at === null ? 'draft' : 'published';
        DB::table('admin_releases')->where('id', $release)->update([
            'status' => $status,
            'updated_at' => now(),
        ]);
        $this->audit($request, 'admin.release.restored', $release);

        return response()->json(['success' => true, 'data' => $this->releaseDto(DB::table('admin_releases')->where('id', $release)->first())]);
    }

    private function releaseDto(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'platform' => (string) $row->platform,
            'channel' => (string) $row->channel,
            'version' => (string) $row->version,
            'build_number' => (int) $row->build_number,
            'minimum_supported_build' => $row->minimum_supported_build === null ? null : (int) $row->minimum_supported_build,
            'grace_period_hours' => (int) ($row->grace_period_hours ?? 168),
            'download_url' => (string) $row->download_url,
            'release_notes' => $row->release_notes,
            'status' => (string) $row->status,
            'force_update' => (bool) $row->force_update,
            'published_at' => $row->published_at,
            'created_at' => $row->created_at,
            'updated_at' => $row->updated_at,
        ];
    }

    private function audit(Request $request, string $event, int $releaseId, array $metadata = []): void
    {
        $membership = $request->attributes->get('raven23_admin_membership');
        DB::table('admin_audit_logs')->insert([
            'id' => (string) Str::uuid(),
            'actor_membership_id' => (int) $membership->id,
            'event' => $event,
            'subject_membership_id' => null,
            'metadata' => json_encode(['release_id' => $releaseId, ...$metadata], JSON_THROW_ON_ERROR),
            'ip_fingerprint' => hash_hmac(
                'sha256',
                'ip:'.(string) ($request->ip() ?: 'unknown'),
                (string) config('app.key')
            ),
            'created_at' => now(),
        ]);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'Release not found.'], 404);
    }
}
