<?php

namespace App\Http\Middleware;

use App\Services\DeviceAccessService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

final class RequireActiveUserAccount
{
    public function __construct(
        private readonly DeviceAccessService $deviceAccess,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Authentication required.',
            ], 401);
        }

        if (
            Schema::hasTable('user_account_statuses')
            && DB::table('user_account_statuses')
                ->where('user_id', $user->getKey())
                ->value('status') === 'suspended'
        ) {
            return response()->json([
                'success' => false,
                'code' => 'account_suspended',
                'message' => 'This account is suspended. Contact support.',
            ], 403)->header('Cache-Control', 'no-store');
        }

        // A blocked client can still log out locally, but all other protected
        // endpoints remain unavailable until an administrator restores it.
        if (! $request->is('api/v1/auth/logout')) {
            $token = $user->currentAccessToken();
            $deviceId = is_object($token) && method_exists($token, 'getAttribute')
                ? $token->getAttribute('device_id')
                : null;
            $fingerprint = is_object($token) && method_exists($token, 'getAttribute')
                ? $token->getAttribute('device_fingerprint')
                : null;

            if ($this->deviceAccess->isBlocked(
                is_string($deviceId) ? $deviceId : null,
                is_string($fingerprint) ? $fingerprint : null,
            )) {
                return $this->deviceAccess->blockedResponse();
            }
        }

        return $next($request);
    }
}
