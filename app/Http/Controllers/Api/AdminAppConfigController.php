<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Admin\AdminPushCampaignService;
use App\Services\Admin\PublicAppConfigSchema;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AdminAppConfigController extends Controller
{
    public function index(): JsonResponse
    {
        $activeId = DB::table('admin_app_config_state')->where('id', 1)->value('active_revision_id');
        $active = $activeId
            ? DB::table('admin_app_config_revisions')->where('id', $activeId)->first()
            : null;
        $drafts = DB::table('admin_app_config_revisions')
            ->where('status', 'draft')
            ->orderByDesc('id')
            ->limit(10)
            ->get();
        $history = DB::table('admin_app_config_revisions')
            ->where('status', 'published')
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'active' => $active ? $this->resource($active) : null,
                'drafts' => $drafts->map(fn (object $row): array => $this->resource($row))->values(),
                'history' => $history->map(fn (object $row): array => $this->resource($row))->values(),
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function createDraft(Request $request, PublicAppConfigSchema $schema): JsonResponse
    {
        $validated = $request->validate([
            'schema_version' => ['sometimes', 'integer', 'in:1'],
            'payload' => ['required', 'array'],
        ]);
        $payload = $schema->normalize($validated['payload']);
        $actor = $request->attributes->get('raven23_admin_membership');

        $revisionId = DB::table('admin_app_config_revisions')->insertGetId([
            'schema_version' => 1,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'status' => 'draft',
            'created_by_membership_id' => $actor->id,
            'published_by_membership_id' => null,
            'rollback_of_revision_id' => null,
            'published_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->audit($request, $actor, 'admin.app_config.draft_created', $revisionId, ['schema_version' => 1]);

        $revision = DB::table('admin_app_config_revisions')->where('id', $revisionId)->first();

        return response()->json(['success' => true, 'data' => ['revision' => $this->resource($revision)]], 201);
    }

    public function updateDraft(Request $request, int $revision, PublicAppConfigSchema $schema): JsonResponse
    {
        $validated = $request->validate([
            'payload' => ['required', 'array'],
        ]);
        $payload = $schema->normalize($validated['payload']);
        $actor = $request->attributes->get('raven23_admin_membership');

        $updated = DB::transaction(function () use ($revision, $payload): ?object {
            $row = DB::table('admin_app_config_revisions')->where('id', $revision)->lockForUpdate()->first();
            if (! $row || $row->status !== 'draft') {
                return null;
            }
            DB::table('admin_app_config_revisions')->where('id', $revision)->update([
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
            ]);

            return DB::table('admin_app_config_revisions')->where('id', $revision)->first();
        });

        if (! $updated) {
            return response()->json(['success' => false, 'message' => 'Only an existing draft can be edited.'], 409);
        }

        $this->audit($request, $actor, 'admin.app_config.draft_updated', $revision, []);

        return response()->json(['success' => true, 'data' => ['revision' => $this->resource($updated)]]);
    }

    public function publishDraft(Request $request, int $revision, AdminPushCampaignService $pushCampaigns): JsonResponse
    {
        $actor = $request->attributes->get('raven23_admin_membership');

        $published = DB::transaction(function () use ($request, $actor, $revision): ?object {
            $state = DB::table('admin_app_config_state')->where('id', 1)->lockForUpdate()->first();
            $draft = DB::table('admin_app_config_revisions')->where('id', $revision)->lockForUpdate()->first();
            if (! $state || ! $draft || $draft->status !== 'draft') {
                return null;
            }
            $now = now();
            DB::table('admin_app_config_revisions')->where('id', $revision)->update([
                'status' => 'published',
                'published_by_membership_id' => $actor->id,
                'published_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('admin_app_config_state')->where('id', 1)->update([
                'active_revision_id' => $revision,
                'updated_by_membership_id' => $actor->id,
                'updated_at' => $now,
            ]);
            $this->audit($request, $actor, 'admin.app_config.published', $revision, [
                'previous_active_revision_id' => $state->active_revision_id,
            ]);

            return DB::table('admin_app_config_revisions')->where('id', $revision)->first();
        });

        if (! $published) {
            return response()->json(['success' => false, 'message' => 'Only an existing draft can be published.'], 409);
        }

        $refresh = $pushCampaigns->queueAppConfigRefresh((int) $published->id);

        return response()->json(['success' => true, 'data' => [
            'revision' => $this->resource($published),
            'push_refresh' => $refresh,
        ]]);
    }

    public function restore(Request $request, int $revision, AdminPushCampaignService $pushCampaigns): JsonResponse
    {
        $actor = $request->attributes->get('raven23_admin_membership');

        $restored = DB::transaction(function () use ($request, $actor, $revision): ?object {
            $state = DB::table('admin_app_config_state')->where('id', 1)->lockForUpdate()->first();
            $source = DB::table('admin_app_config_revisions')->where('id', $revision)->lockForUpdate()->first();
            if (! $state || ! $source || $source->status !== 'published') {
                return null;
            }
            $id = DB::table('admin_app_config_revisions')->insertGetId([
                'schema_version' => $source->schema_version,
                'payload' => $source->payload,
                'status' => 'published',
                'created_by_membership_id' => $actor->id,
                'published_by_membership_id' => $actor->id,
                'rollback_of_revision_id' => $source->id,
                'published_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('admin_app_config_state')->where('id', 1)->update([
                'active_revision_id' => $id,
                'updated_by_membership_id' => $actor->id,
                'updated_at' => now(),
            ]);
            $this->audit($request, $actor, 'admin.app_config.restored', $id, [
                'source_revision_id' => $source->id,
                'previous_active_revision_id' => $state->active_revision_id,
            ]);

            return DB::table('admin_app_config_revisions')->where('id', $id)->first();
        });

        if (! $restored) {
            return response()->json(['success' => false, 'message' => 'Only a previously published revision can be restored.'], 409);
        }

        $refresh = $pushCampaigns->queueAppConfigRefresh((int) $restored->id);

        return response()->json(['success' => true, 'data' => [
            'revision' => $this->resource($restored),
            'push_refresh' => $refresh,
        ]]);
    }

    private function resource(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'schema_version' => (int) $row->schema_version,
            'payload' => is_array($row->payload) ? $row->payload : json_decode((string) $row->payload, true),
            'status' => (string) $row->status,
            'rollback_of_revision_id' => $row->rollback_of_revision_id === null ? null : (int) $row->rollback_of_revision_id,
            'created_at' => $row->created_at,
            'published_at' => $row->published_at,
        ];
    }

    private function audit(Request $request, object $actor, string $event, int $subjectId, array $metadata): void
    {
        DB::table('admin_audit_logs')->insert([
            'id' => (string) Str::uuid(),
            'actor_membership_id' => $actor->id,
            'event' => $event,
            'subject_membership_id' => null,
            'metadata' => json_encode(['revision_id' => $subjectId, ...$metadata], JSON_THROW_ON_ERROR),
            'ip_fingerprint' => hash_hmac('sha256', 'ip:'.(string) ($request->ip() ?: 'unknown'), (string) config('app.key')),
            'created_at' => now(),
        ]);
    }
}
