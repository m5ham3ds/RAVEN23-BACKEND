<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateAdminSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $plainToken = $request->bearerToken();
        if (! is_string($plainToken) || strlen($plainToken) < 40) {
            return $this->unauthorized();
        }

        $session = DB::table('admin_sessions')
            ->where('token_hash', hash('sha256', $plainToken))
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->first();

        if (! $session) {
            return $this->unauthorized();
        }

        $membership = DB::table('admin_memberships')
            ->where('id', $session->membership_id)
            ->where('status', 'active')
            ->first();

        if (
            ! $membership
            || ((bool) $membership->mfa_enabled && $membership->mfa_confirmed_at === null)
            || ((bool) $membership->mfa_enabled && ! $membership->mfa_secret)
        ) {
            return $this->unauthorized();
        }

        if ($membership->role === 'owner') {
            $registeredOwnerId = DB::table('admin_owner_registry')->where('id', 1)->value('user_id');
            if ((int) $registeredOwnerId !== (int) $membership->user_id) {
                return $this->unauthorized();
            }
        }

        $user = User::query()->find($membership->user_id);
        if (! $user || $user->is_guest || ($user->email_verified_at === null && ! $user->is_verified)) {
            return $this->unauthorized();
        }

        DB::table('admin_sessions')
            ->where('id', $session->id)
            ->update(['last_used_at' => now(), 'updated_at' => now()]);

        $request->attributes->set('raven23_admin_session', $session);
        $request->attributes->set('raven23_admin_membership', $membership);
        $request->attributes->set('raven23_admin_user', $user);

        return $next($request);
    }

    private function unauthorized(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'An active administrator session is required.',
        ], 401)->header('Cache-Control', 'no-store');
    }
}
