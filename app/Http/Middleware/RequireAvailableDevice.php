<?php

namespace App\Http\Middleware;

use App\Services\DeviceAccessService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class RequireAvailableDevice
{
    public function __construct(
        private readonly DeviceAccessService $deviceAccess,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $rawDeviceId = $request->input('device_id');
        $rawFingerprint = $request->input('device_fingerprint');

        // Let the endpoint validator report malformed identifiers. This layer
        // only rejects recognized UUIDs and well-formed SHA-256 fingerprints.
        $deviceId = is_string($rawDeviceId) && Str::isUuid($rawDeviceId)
            ? $rawDeviceId
            : null;
        $fingerprint = is_string($rawFingerprint)
            && preg_match('/^[a-f0-9]{64}$/iD', $rawFingerprint) === 1
                ? strtolower($rawFingerprint)
                : null;

        if ($this->deviceAccess->isBlocked($deviceId, $fingerprint)) {
            return $this->deviceAccess->blockedResponse();
        }

        return $next($request);
    }
}
