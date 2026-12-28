<?php

namespace App\Services;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class DeviceAccessService
{
    public function isBlocked(?string $deviceId): bool
    {
        if (
            ! is_string($deviceId)
            || trim($deviceId) === ''
            || ! Schema::hasTable('device_access_controls')
        ) {
            return false;
        }

        return DB::table('device_access_controls')
            ->where('device_id', trim($deviceId))
            ->where('status', 'blocked')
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
