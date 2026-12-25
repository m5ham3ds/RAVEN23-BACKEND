<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class RequireAdminPermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $membership = $request->attributes->get('raven23_admin_membership');
        if (! is_object($membership)) {
            return $this->forbidden();
        }

        if ($membership->role === 'owner') {
            $registeredOwnerId = DB::table('admin_owner_registry')->where('id', 1)->value('user_id');
            if ((int) $registeredOwnerId === (int) $membership->user_id) {
                return $next($request);
            }
        }

        $permissions = json_decode((string) ($membership->permissions ?? '[]'), true);
        if (! is_array($permissions) || ! in_array($permission, $permissions, true)) {
            return $this->forbidden();
        }

        return $next($request);
    }

    private function forbidden(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'This administrator does not have the required permission.',
        ], 403)->header('Cache-Control', 'no-store');
    }
}
