<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Admin\AdminPushCampaignService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class AdminPushNotificationController extends Controller
{
    public function store(Request $request, AdminPushCampaignService $campaigns): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:100'],
            'body' => ['required', 'string', 'min:2', 'max:1000'],
            'audience' => ['required', 'in:all,user'],
            'target_email' => ['exclude_unless:audience,user', 'required', 'email:rfc', 'max:230', 'exists:users,email'],
        ]);

        $readiness = $campaigns->readinessStatus();
        if (! $readiness['ready']) {
            $membership = $request->attributes->get('raven23_admin_membership');
            DB::table('admin_audit_logs')->insert([
                'id' => (string) Str::uuid(),
                'actor_membership_id' => $membership->id,
                'event' => 'admin.push_campaign.rejected',
                'subject_membership_id' => null,
                'metadata' => json_encode([
                    'audience' => $data['audience'],
                    'missing' => $readiness['missing'],
                ], JSON_THROW_ON_ERROR),
                'ip_fingerprint' => hash_hmac('sha256', 'ip:'.(string) ($request->ip() ?: 'unknown'), (string) config('app.key')),
                'created_at' => now(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'FCM push is not ready. Review the server push readiness details.',
                'data' => ['push_readiness' => $readiness],
            ], 503)->header('Cache-Control', 'no-store');
        }

        $targetUserId = null;
        if ($data['audience'] === 'user') {
            $target = User::query()
                ->whereRaw('LOWER(email) = ?', [Str::lower(trim($data['target_email']))])
                ->first();
            if (! $target) {
                return response()->json([
                    'success' => false,
                    'message' => 'The target RAVEN23 account could not be found.',
                ], 422)->header('Cache-Control', 'no-store');
            }
            $targetUserId = (int) $target->getKey();
        }

        try {
            $result = $campaigns->send(trim($data['title']), trim($data['body']), $targetUserId);
        } catch (RuntimeException $exception) {
            $membership = $request->attributes->get('raven23_admin_membership');
            DB::table('admin_audit_logs')->insert([
                'id' => (string) Str::uuid(),
                'actor_membership_id' => $membership->id,
                'event' => 'admin.push_campaign.failed',
                'subject_membership_id' => null,
                'metadata' => json_encode([
                    'audience' => $data['audience'],
                    'reason_type' => 'runtime_error',
                ], JSON_THROW_ON_ERROR),
                'ip_fingerprint' => hash_hmac('sha256', 'ip:'.(string) ($request->ip() ?: 'unknown'), (string) config('app.key')),
                'created_at' => now(),
            ]);

            return response()->json([
                'success' => false,
                'message' => $exception->getMessage(),
            ], 503)->header('Cache-Control', 'no-store');
        }

        $membership = $request->attributes->get('raven23_admin_membership');
        DB::table('admin_audit_logs')->insert([
            'id' => (string) Str::uuid(),
            'actor_membership_id' => $membership->id,
            'event' => 'admin.push_campaign.queued',
            'subject_membership_id' => null,
            'metadata' => json_encode([
                'campaign_id' => $result['campaign_id'],
                'audience' => $data['audience'],
                'target_user_id' => $targetUserId,
                'queued_accounts' => $result['queued_accounts'],
                'queued_devices' => $result['queued_devices'],
            ], JSON_THROW_ON_ERROR),
            'ip_fingerprint' => hash_hmac('sha256', 'ip:'.(string) ($request->ip() ?: 'unknown'), (string) config('app.key')),
            'created_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'data' => [
                ...$result,
                'status' => 'queued',
                'message' => $result['queued_devices'] > 0
                    ? 'The push campaign was queued for delivery.'
                    : 'No active FCM subscriptions were found for this audience.',
            ],
        ], 202)->header('Cache-Control', 'no-store');
    }
}
