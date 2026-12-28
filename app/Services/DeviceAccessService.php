<?php

namespace App\Services;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class DeviceAccessService
{
    public function isBlocked(?string $deviceId, ?string $deviceFingerprint = null): bool
    {
        $normalizedId = is_string($deviceId) ? trim($deviceId) : '';
        $normalizedFingerprint = is_string($deviceFingerprint)
            ? strtolower(trim($deviceFingerprint))
            : '';

        $hasId = $normalizedId !== '';
        $hasFingerprint = preg_match('/^[a-f0-9]{64}$/D', $normalizedFingerprint) === 1;

        if (
            (! $hasId && ! $hasFingerprint)
            || ! Schema::hasTable('device_access_controls')
        ) {
            return false;
        }

        $fingerprintColumnAvailable = $hasFingerprint
            && Schema::hasColumn('device_access_controls', 'device_fingerprint');

        return DB::table('device_access_controls')
            ->where('status', 'blocked')
            ->where(function ($query) use ($hasId, $normalizedId, $fingerprintColumnAvailable, $normalizedFingerprint): void {
                if ($hasId) {
                    $query->where('device_id', $normalizedId);
                }

                if ($fingerprintColumnAvailable) {
                    if ($hasId) {
                        $query->orWhere('device_fingerprint', $normalizedFingerprint);
                    } else {
                        $query->where('device_fingerprint', $normalizedFingerprint);
                    }
                }
            })
            ->exists();
    }

    public function blockedResponse(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code' => 'device_blocked',
            'message' => 'This device is blocked from using RAVEN23. Contact support or the administrator.',
        ], 403)->header('Cache-Control', 'no-store');
    }
}
