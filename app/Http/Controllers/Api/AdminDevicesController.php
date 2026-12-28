<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AdminDevicesController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q', ''));

        $registered = DB::table('user_devices')
            ->select('device_id')
            ->selectRaw('MAX(device_fingerprint) AS device_fingerprint')
            ->selectRaw('MAX(device_name) AS device_name')
            ->selectRaw('MAX(platform) AS platform')
            ->selectRaw('MIN(first_seen_at) AS first_seen_at')
            ->selectRaw('MAX(last_seen_at) AS last_seen_at')
            ->selectRaw('COUNT(DISTINCT user_id) AS linked_accounts')
            ->groupBy('device_id');

        $query = DB::query()
            ->fromSub($registered, 'devices')
            ->leftJoin('device_access_controls as access', function (JoinClause $join): void {
                $join->on('access.device_id', '=', 'devices.device_id')
                    ->orOn('access.device_fingerprint', '=', 'devices.device_fingerprint');
            })
            ->select([
                'devices.device_id',
                'devices.device_fingerprint',
                'devices.device_name',
                'devices.platform',
                'devices.first_seen_at',
                'devices.last_seen_at',
                'devices.linked_accounts',
                'access.status AS access_status',
                'access.reason AS block_reason',
                'access.blocked_at',
                'access.restored_at',
            ]);

        if ($term !== '') {
            $pattern = '%'.mb_strtolower($term).'%';
            $query->where(function ($where) use ($pattern): void {
                $where->whereRaw('LOWER(devices.device_id) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(devices.device_name) LIKE ?', [$pattern]);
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
