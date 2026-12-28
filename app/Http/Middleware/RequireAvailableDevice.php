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
        $deviceId = $request->input('device_id');

        // Let the endpoint validator report malformed identifiers. This layer
        // only rejects a known, valid installation identifier.
        if (
            is_string($deviceId)
            && Str::isUuid($deviceId)
            && $this->deviceAccess->isBlocked($deviceId)
        ) {
            return $this->deviceAccess->blockedResponse();
        }

        return $next($request);
    }
}
