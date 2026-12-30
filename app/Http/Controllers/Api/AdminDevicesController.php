<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class AdminDevicesController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q', ''));

        // Android reinstalls can produce a new installation UUID while the
        // app-scoped fingerprint remains stable. Group by that fingerprint
        // when present; legacy UUID-only installations remain separate.
        $identityExpression = "COALESCE(NULLIF(LOWER(TRIM(registered_devices.device_fingerprint)), ''), registered_devices.device_id)";
        $aliasIdentityExpression = "COALESCE(NULLIF(LOWER(TRIM(identity_alias.device_fingerprint)), ''), identity_alias.device_id)";
        $registered = DB::table('user_devices as registered_devices')
            ->selectRaw("$identityExpression AS identity_key")
            ->selectRaw("(SELECT identity_alias.device_id FROM user_devices AS identity_alias WHERE $aliasIdentityExpression = $identityExpression ORDER BY identity_alias.first_seen_at ASC, identity_alias.device_id ASC LIMIT 1) AS device_id")
            ->selectRaw("MAX(NULLIF(LOWER(TRIM(registered_devices.device_fingerprint)), '')) AS device_fingerprint")
            ->selectRaw('MAX(registered_devices.device_name) AS device_name')
            ->selectRaw('MAX(registered_devices.platform) AS platform')
            ->selectRaw('MIN(registered_devices.first_seen_at) AS first_seen_at')
            ->selectRaw('MAX(registered_devices.last_seen_at) AS last_seen_at')
            ->selectRaw('COUNT(DISTINCT registered_devices.user_id) AS linked_accounts')
            ->selectRaw('COUNT(DISTINCT registered_devices.device_id) AS installation_count')
            ->groupByRaw($identityExpression);

        $accessIdentityExpression = "COALESCE(NULLIF(LOWER(TRIM(device_fingerprint)), ''), device_id)";
        $access = DB::table('device_access_controls')
            ->selectRaw("$accessIdentityExpression AS identity_key")
            ->selectRaw("CASE WHEN MAX(CASE WHEN status = 'blocked' THEN 1 ELSE 0 END) = 1 THEN 'blocked' ELSE 'active' END AS status")
            ->selectRaw('MAX(reason) AS reason')
            ->selectRaw('MAX(blocked_at) AS blocked_at')
            ->selectRaw('MAX(restored_at) AS restored_at')
            ->groupByRaw($accessIdentityExpression);

        $query = DB::query()
            ->fromSub($registered, 'devices')
            ->leftJoinSub($access, 'access', function (JoinClause $join): void {
                $join->on('access.identity_key', '=', 'devices.identity_key');
            })
            ->select([
                'devices.device_id',
                'devices.device_fingerprint',
                'devices.device_name',
                'devices.platform',
                'devices.first_seen_at',
                'devices.last_seen_at',
                'devices.linked_accounts',
                'devices.installation_count',
                'access.status AS access_status',
                'access.reason AS block_reason',
                'access.blocked_at',
                'access.restored_at',
            ]);

        if ($term !== '') {
            $pattern = '%'.mb_strtolower($term).'%';
            $query->where(function ($where) use ($pattern): void {
                $where->whereRaw('LOWER(devices.device_id) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(devices.device_name) LIKE ?', [$pattern])
                    ->orWhereRaw("LOWER(COALESCE(devices.device_fingerprint, '')) LIKE ?", [$pattern]);
            });
        }

        $items = $query->orderByDesc('devices.last_seen_at')
            ->limit(250)
            ->get()
            ->map(static fn (object $row): array => [
                'device_id' => (string) $row->device_id,
                'device_name' => (string) ($row->device_name ?? ''),
                'platform' => (string) ($row->platform ?? ''),
                'first_seen_at' => $row->first_seen_at,
                'last_seen_at' => $row->last_seen_at,
                'linked_accounts' => (int) $row->linked_accounts,
                'installation_count' => (int) $row->installation_count,
                'stable_identity_available' => is_string($row->device_fingerprint)
                    && preg_match('/^[a-f0-9]{64}$/iD', $row->device_fingerprint) === 1,
                'access_status' => $row->access_status === 'blocked' ? 'blocked' : 'active',
                'block_reason' => $row->block_reason,
                'blocked_at' => $row->blocked_at,
                'restored_at' => $row->restored_at,
            ])
            ->values();

        return response()->json([
            'success' => true,
            'data' => [
                'items' => $items,
                'limit' => 250,
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function block(Request $request, string $deviceId): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:2', 'max:500'],
        ]);

        $registeredDevice = DB::table('user_devices')
            ->where('device_id', $deviceId)
            ->first();

        if ($registeredDevice === null) {
            return response()->json([
                'success' => false,
                'message' => 'The registered device was not found.',
            ], 404);
        }

        $fingerprint = is_string($registeredDevice->device_fingerprint ?? null)
            ? strtolower($registeredDevice->device_fingerprint)
            : null;
        $existingQuery = DB::table('device_access_controls')
            ->where('device_id', $deviceId);
        if ($fingerprint !== null && $fingerprint !== '') {
            $existingQuery->orWhere('device_fingerprint', $fingerprint);
        }
        $existing = $existingQuery->first();

        if ($existing?->status === 'blocked') {
            return response()->json([
                'success' => false,
                'message' => 'This device is already blocked.',
            ], 409);
        }

        $membership = $request->attributes->get('raven23_admin_membership');
        if ($membership === null) {
            return response()->json([
                'success' => false,
                'message' => 'Administrator membership is required.',
            ], 403);
        }

        try {
            DB::transaction(function () use ($request, $data, $membership, $deviceId, $fingerprint, $existing): void {
                $values = [
                    'status' => 'blocked',
                    'reason' => trim($data['reason']),
                    'blocked_by_membership_id' => (int) $membership->id,
                    'restored_by_membership_id' => null,
                    'blocked_at' => now(),
                    'restored_at' => null,
                    'updated_at' => now(),
                ];
                if ($fingerprint !== null && $fingerprint !== '') {
                    $values['device_fingerprint'] = $fingerprint;
                }

                if ($existing !== null) {
                    DB::table('device_access_controls')
                        ->where('id', $existing->id)
                        ->update($values);
                } else {
                    DB::table('device_access_controls')->insert([
                        'device_id' => $deviceId,
                        ...$values,
                        'created_at' => now(),
                    ]);
                }

                $this->audit($request, 'admin.device.blocked', $deviceId, [
                    'reason' => trim($data['reason']),
                    'stable_identity_available' => $fingerprint !== null,
                ]);
            });
        } catch (QueryException) {
            return response()->json([
                'success' => false,
                'message' => 'The device access state could not be saved.',
            ], 409);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'device_id' => $deviceId,
                'access_status' => 'blocked',
                'stable_identity_available' => $fingerprint !== null,
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function restore(Request $request, string $deviceId): JsonResponse
    {
        $registeredDevice = DB::table('user_devices')
            ->where('device_id', $deviceId)
            ->first();
        $fingerprint = is_string($registeredDevice->device_fingerprint ?? null)
            ? strtolower($registeredDevice->device_fingerprint)
            : null;

        $recordQuery = DB::table('device_access_controls')
            ->where('device_id', $deviceId);
        if ($fingerprint !== null && $fingerprint !== '') {
            $recordQuery->orWhere('device_fingerprint', $fingerprint);
        }
        $record = $recordQuery->first();

        if ($record === null || $record->status !== 'blocked') {
            return response()->json([
                'success' => false,
                'message' => 'This device is not blocked.',
            ], 409);
        }

        $membership = $request->attributes->get('raven23_admin_membership');
        DB::transaction(function () use ($request, $membership, $deviceId, $record, $fingerprint): void {
            DB::table('device_access_controls')
                ->where('id', $record->id)
                ->where('status', 'blocked')
                ->update([
                    'status' => 'active',
                    'reason' => null,
                    'restored_by_membership_id' => (int) $membership->id,
                    'restored_at' => now(),
                    'updated_at' => now(),
                ]);

            $this->audit($request, 'admin.device.restored', $deviceId, [
                'stable_identity_available' => $fingerprint !== null,
            ]);
        });

        return response()->json([
            'success' => true,
            'data' => [
                'device_id' => $deviceId,
                'access_status' => 'active',
                'stable_identity_available' => $fingerprint !== null,
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function destroy(Request $request, string $deviceId): JsonResponse
    {
        $registeredDevice = DB::table('user_devices')
            ->where('device_id', $deviceId)
            ->first();

        if ($registeredDevice === null) {
            return response()->json([
                'success' => false,
                'message' => 'The registered device was not found.',
            ], 404)->header('Cache-Control', 'no-store');
        }

        $fingerprint = is_string($registeredDevice->device_fingerprint ?? null)
            ? strtolower(trim($registeredDevice->device_fingerprint))
            : null;
        if ($fingerprint !== null && preg_match('/^[a-f0-9]{64}$/D', $fingerprint) !== 1) {
            $fingerprint = null;
        }

        $deviceIdsQuery = DB::table('user_devices')->select('device_id');
        if ($fingerprint !== null) {
            $deviceIdsQuery->whereRaw('LOWER(TRIM(device_fingerprint)) = ?', [$fingerprint]);
        } else {
            $deviceIdsQuery->where('device_id', $deviceId);
        }
        $deviceIds = $deviceIdsQuery->pluck('device_id')
            ->map(static fn ($id): string => (string) $id)
            ->unique()
            ->values()
            ->all();
        if ($deviceIds === []) {
            $deviceIds = [$deviceId];
        }

        $matchesDevice = static function ($query) use ($deviceIds, $fingerprint): void {
            $query->whereIn('device_id', $deviceIds);
            if ($fingerprint !== null) {
                $query->orWhere('device_fingerprint', $fingerprint);
            }
        };

        // Never erase a ban through the delete action; restore it explicitly first.
        $blocked = DB::table('device_access_controls')
            ->where('status', 'blocked')
            ->where($matchesDevice)
            ->exists();
        if ($blocked) {
            return response()->json([
                'success' => false,
                'message' => 'Restore the blocked device before deleting its registration.',
                'code' => 'device_blocked',
            ], 409)->header('Cache-Control', 'no-store');
        }

        $membership = $request->attributes->get('raven23_admin_membership');
        if ($membership === null) {
            return response()->json([
                'success' => false,
                'message' => 'Administrator membership is required.',
            ], 403)->header('Cache-Control', 'no-store');
        }

        $result = DB::transaction(function () use ($request, $membership, $deviceId, $deviceIds, $fingerprint, $matchesDevice): array {
            $sessions = DB::table('personal_access_tokens')
                ->where('tokenable_type', User::class)
                ->where($matchesDevice)
                ->delete();

            $pushSubscriptions = Schema::hasTable('user_push_subscriptions')
                ? DB::table('user_push_subscriptions')->where($matchesDevice)->delete()
                : 0;

            $controls = DB::table('device_access_controls')
                ->where($matchesDevice)
                ->delete();

            $registrations = DB::table('user_devices')
                ->where($matchesDevice)
                ->delete();

            $this->audit($request, 'admin.device.deleted', $deviceId, [
                'stable_identity_available' => $fingerprint !== null,
                'installation_count' => count($deviceIds),
                'deleted_device_records' => $registrations,
                'revoked_sessions' => $sessions,
                'deleted_push_subscriptions' => $pushSubscriptions,
                'deleted_access_controls' => $controls,
            ]);

            return [
                'device_id' => $deviceId,
                'stable_identity_available' => $fingerprint !== null,
                'installation_count' => count($deviceIds),
                'deleted_device_records' => $registrations,
                'revoked_sessions' => $sessions,
                'deleted_push_subscriptions' => $pushSubscriptions,
            ];
        });

        return response()->json([
            'success' => true,
            'message' => 'Device registrations and associated sessions were deleted.',
            'data' => $result,
        ])->header('Cache-Control', 'no-store');
    }

    private function audit(Request $request, string $event, string $deviceId, array $extra = []): void
    {
        $membership = $request->attributes->get('raven23_admin_membership');

        DB::table('admin_audit_logs')->insert([
            'id' => (string) Str::uuid(),
            'actor_membership_id' => (int) $membership->id,
            'event' => $event,
            'subject_membership_id' => null,
            'metadata' => json_encode([
                'device_id' => $deviceId,
                ...$extra,
            ], JSON_THROW_ON_ERROR),
            'ip_fingerprint' => hash_hmac(
                'sha256',
                'ip:'.(string) ($request->ip() ?: 'unknown'),
                (string) config('app.key'),
            ),
            'created_at' => now(),
        ]);
    }
}
