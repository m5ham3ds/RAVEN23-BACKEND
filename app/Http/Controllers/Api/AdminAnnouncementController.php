<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AdminAnnouncementController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:160'],
            'body' => ['required', 'string', 'min:2', 'max:5000'],
            'category' => ['sometimes', 'in:info,warning,security,update'],
            'target_user_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
        ]);

        return $this->create(
            $request,
            $data,
            isset($data['target_user_id']) ? (int) $data['target_user_id'] : null,
            $data['category'] ?? 'info',
        );
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $row = DB::table('admin_announcements')
            ->where('id', $id)
            ->whereNull('deleted_at')
            ->first();

        if (! $row) {
            return response()->json([
                'success' => false,
                'message' => 'Announcement not found.',
            ], 404);
        }

        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'min:2', 'max:160'],
            'body' => ['sometimes', 'required', 'string', 'min:2', 'max:5000'],
            'category' => ['sometimes', 'required', 'in:info,warning,security,update'],
        ]);

        if ($data === []) {
            return response()->json([
                'success' => false,
                'message' => 'Provide at least one announcement field to update.',
            ], 422);
        }

        $values = ['updated_at' => now()];

        foreach (['title', 'body', 'category'] as $key) {
            if (array_key_exists($key, $data)) {
                $values[$key] = in_array($key, ['title', 'body'], true)
                    ? trim($data[$key])
                    : $data[$key];
            }
        }

        DB::table('admin_announcements')
            ->where('id', $id)
            ->update($values);

        $membership = $request->attributes->get('raven23_admin_membership');
        $this->audit($request, (int) $membership->id, 'admin.announcement.updated', [
            'announcement_id' => $id,
            'fields' => array_keys($data),
        ]);

        $updated = DB::table('admin_announcements')->where('id', $id)->first();

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $id,
                'title' => $updated->title,
                'body' => $updated->body,
                'category' => $updated->category,
                'target_user_id' => $updated->user_id,
                'status' => $updated->status,
                'published_at' => $updated->published_at,
            ],
        ]);
    }

    public function warn(Request $request, int $id): JsonResponse
    {
        User::query()->findOrFail($id);

        $data = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:160'],
            'body' => ['required', 'string', 'min:2', 'max:5000'],
        ]);

        return $this->create($request, $data, $id, 'warning');
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $row = DB::table('admin_announcements')
            ->where('id', $id)
            ->whereNull('deleted_at')
            ->first();

        if (! $row) {
            return response()->json([
                'success' => false,
                'message' => 'Announcement not found.',
            ], 404);
        }

        DB::table('admin_announcements')
            ->where('id', $id)
            ->update([
                'status' => 'deleted',
                'deleted_at' => now(),
                'updated_at' => now(),
            ]);

        $membership = $request->attributes->get('raven23_admin_membership');
        $this->audit($request, (int) $membership->id, 'admin.announcement.deleted', [
            'announcement_id' => $id,
        ]);

        return response()->json([
            'success' => true,
            'data' => ['id' => $id, 'status' => 'deleted'],
        ]);
    }

    private function create(
        Request $request,
        array $data,
        ?int $targetUserId,
        string $category,
    ): JsonResponse {
        $membership = $request->attributes->get('raven23_admin_membership');
        $id = (string) Str::uuid();
        $now = now();

        DB::table('admin_announcements')->insert([
            'id' => $id,
            'user_id' => $targetUserId,
            'created_by_membership_id' => $membership->id,
            'title' => trim($data['title']),
            'body' => trim($data['body']),
            'category' => $category,
            'status' => 'published',
            'published_at' => $now,
            'deleted_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->audit($request, (int) $membership->id, 'admin.announcement.published', [
            'announcement_id' => $id,
            'target_user_id' => $targetUserId,
            'broadcast' => $targetUserId === null,
        ]);

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $id,
                'title' => trim($data['title']),
                'body' => trim($data['body']),
                'category' => $category,
                'target_user_id' => $targetUserId,
                'status' => 'published',
                'published_at' => $now->toISOString(),
            ],
        ], 201);
    }

    private function audit(Request $request, int $actor, string $event, array $metadata): void
    {
        DB::table('admin_audit_logs')->insert([
            'id' => (string) Str::uuid(),
            'actor_membership_id' => $actor,
            'event' => $event,
            'subject_membership_id' => null,
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
            'ip_fingerprint' => hash_hmac(
                'sha256',
                'ip:'.(string) ($request->ip() ?: 'unknown'),
                (string) config('app.key'),
            ),
            'created_at' => now(),
        ]);
    }
}
