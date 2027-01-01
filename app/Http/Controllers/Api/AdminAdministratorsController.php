<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminAdministratorsController extends Controller
{
    private const PERMISSIONS = [
        'dashboard.read',
        'system.health.read',
        'billing.read',
        'support.playback.read',
        'support.tickets.read',
        'support.tickets.reply',
        'support.tickets.manage',
        'users.read',
        'users.suspend',
        'users.restore',
        'users.sessions.revoke',
        'users.delete',
        'users.subscription.manage',
        'users.warn',
        'devices.read',
        'devices.block',
        'devices.restore',
        'devices.delete',
        'notifications.read',
        'notifications.publish',
        'notifications.push',
        'notifications.delete',
        'releases.read',
        'releases.publish',
        'releases.block',
        'releases.restore',
        'releases.delete',
        'config.read',
        'config.write',
        'config.publish',
        'system.maintenance',
        'admins.read',
        'admins.invite',
        'admins.update_permissions',
        'admins.revoke',
        'audit.read',
    ];

    public function index(): JsonResponse
    {
        $rows = DB::table('admin_memberships as memberships')
            ->join('users', 'users.id', '=', 'memberships.user_id')
            ->select([
                'memberships.id',
                'memberships.user_id',
                'memberships.role',
                'memberships.permissions',
                'memberships.status',
                'memberships.mfa_enabled',
                'memberships.created_at',
                'users.name',
                'users.email',
            ])
            ->orderBy('memberships.id')
            ->get()
            ->map(static function (object $row): array {
                $permissions = json_decode((string) $row->permissions, true);

                return [
                    'id' => (string) $row->id,
                    'user_id' => (string) $row->user_id,
                    'name' => (string) $row->name,
                    'email' => (string) $row->email,
                    'role' => (string) $row->role,
                    'permissions' => is_array($permissions) ? $permissions : [],
                    'status' => (string) $row->status,
                    'mfa_enabled' => (bool) $row->mfa_enabled,
                    'created_at' => $row->created_at,
                ];
            });

        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:230'],
            'permissions' => ['required', 'array', 'max:36'],
            'permissions.*' => ['required', 'string', 'distinct'],
        ]);

        $permissions = array_values(array_unique($data['permissions']));
        if (array_diff($permissions, self::PERMISSIONS) !== []) {
            return response()->json([
                'success' => false,
                'message' => 'One or more requested permissions are not recognized.',
            ], 422);
        }

        $actor = $request->attributes->get('raven23_admin_membership');
        if (! $this->mayDelegate($actor, $permissions, 'admins.invite')) {
            return $this->forbidden();
        }

        $email = Str::lower(trim($data['email']));
        $user = User::query()->where('email', $email)->first();
        if (! $user || $user->is_guest || ($user->email_verified_at === null && ! $user->is_verified)) {
            return response()->json([
                'success' => false,
                'message' => 'Only an existing, verified RAVEN23 account can be granted administrator access.',
            ], 422);
        }

        $existing = DB::table('admin_memberships')->where('user_id', $user->getKey())->first();
        if ($existing && $existing->status === 'active') {
            return response()->json([
                'success' => false,
                'message' => 'This RAVEN23 account already has an administrator membership.',
            ], 409);
        }

        $now = now();
        if ($existing) {
            DB::table('admin_memberships')->where('id', $existing->id)->update([
                'role' => 'administrator',
                'permissions' => json_encode($permissions, JSON_THROW_ON_ERROR),
                'status' => 'active',
                'mfa_secret' => null,
                'mfa_enabled' => false,
                'mfa_confirmed_at' => null,
                'created_by_user_id' => $request->attributes->get('raven23_admin_user')->getKey(),
                'updated_at' => $now,
            ]);
            DB::table('admin_sessions')->where('membership_id', $existing->id)->whereNull('revoked_at')
                ->update(['revoked_at' => $now, 'updated_at' => $now]);
            DB::table('admin_login_challenges')->where('membership_id', $existing->id)->whereNull('consumed_at')
                ->update(['consumed_at' => $now, 'updated_at' => $now]);
            $membershipId = (int) $existing->id;
        } else {
            $membershipId = (int) DB::table('admin_memberships')->insertGetId([
                'user_id' => $user->getKey(),
                'role' => 'administrator',
                'permissions' => json_encode($permissions, JSON_THROW_ON_ERROR),
                'status' => 'active',
                'mfa_secret' => null,
                'mfa_enabled' => false,
                'mfa_confirmed_at' => null,
                'created_by_user_id' => $request->attributes->get('raven23_admin_user')->getKey(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $this->audit($actor, 'admin.membership.granted', $membershipId, ['permissions' => $permissions], $request);

        return response()->json([
            'success' => true,
            'data' => [
                'id' => (string) $membershipId,
                'user_id' => (string) $user->getKey(),
                'name' => (string) $user->name,
                'email' => (string) $user->email,
                'role' => 'administrator',
                'permissions' => $permissions,
                'status' => 'active',
                'mfa_enabled' => false,
                'mfa_setup_on_first_sign_in' => true,
            ],
        ], 201);
    }

    public function updatePermissions(Request $request, int $administrator): JsonResponse
    {
        $data = $request->validate([
            'permissions' => ['required', 'array', 'max:36'],
            'permissions.*' => ['required', 'string', 'distinct'],
        ]);
        $permissions = array_values(array_unique($data['permissions']));
        if (array_diff($permissions, self::PERMISSIONS) !== []) {
            return response()->json(['success' => false, 'message' => 'One or more permissions are not recognized.'], 422);
        }

        $actor = $request->attributes->get('raven23_admin_membership');
        if (! $this->mayDelegate($actor, $permissions, 'admins.update_permissions')) {
            return $this->forbidden();
        }

        $target = DB::table('admin_memberships')->where('id', $administrator)->first();
        if (! $target || $target->status !== 'active') {
            return response()->json(['success' => false, 'message' => 'Administrator not found.'], 404);
        }

        if ($target->role === 'owner' || (int) $target->id === (int) $actor->id) {
            return $this->forbidden();
        }

        DB::table('admin_memberships')->where('id', $target->id)->update([
            'permissions' => json_encode($permissions, JSON_THROW_ON_ERROR),
            'updated_at' => now(),
        ]);
        $this->audit($actor, 'admin.membership.permissions_updated', (int) $target->id, ['permissions' => $permissions], $request);

        return response()->json(['success' => true]);
    }

    public function revoke(Request $request, int $administrator): JsonResponse
    {
        $actor = $request->attributes->get('raven23_admin_membership');
        $target = DB::table('admin_memberships')->where('id', $administrator)->first();

        if (! $target || $target->status !== 'active') {
            return response()->json(['success' => false, 'message' => 'Administrator not found.'], 404);
        }

        if ($target->role === 'owner' || (int) $target->id === (int) $actor->id) {
            return $this->forbidden();
        }

        $now = now();
        DB::transaction(function () use ($target, $now): void {
            DB::table('admin_memberships')->where('id', $target->id)->update([
                'status' => 'revoked',
                'updated_at' => $now,
            ]);
            DB::table('admin_sessions')->where('membership_id', $target->id)->whereNull('revoked_at')
                ->update(['revoked_at' => $now, 'updated_at' => $now]);
            DB::table('admin_login_challenges')->where('membership_id', $target->id)->whereNull('consumed_at')
                ->update(['consumed_at' => $now, 'updated_at' => $now]);
        });

        $this->audit($actor, 'admin.membership.revoked', (int) $target->id, [], $request);

        return response()->json(['success' => true]);
    }

    private function mayDelegate(object $actor, array $requested, string $permission): bool
    {
        if ($actor->role === 'owner') {
            $registeredOwnerId = DB::table('admin_owner_registry')->where('id', 1)->value('user_id');
            if ((int) $registeredOwnerId === (int) $actor->user_id) {
                return true;
            }
        }

        $own = json_decode((string) ($actor->permissions ?? '[]'), true);

        return is_array($own)
            && in_array($permission, $own, true)
            && array_diff($requested, $own) === [];
    }

    private function audit(object $actor, string $event, int $subjectId, array $metadata, Request $request): void
    {
        DB::table('admin_audit_logs')->insert([
            'id' => (string) Str::uuid(),
            'actor_membership_id' => $actor->id,
            'event' => $event,
            'subject_membership_id' => $subjectId,
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
            'ip_fingerprint' => hash_hmac('sha256', 'ip:'.(string) ($request->ip() ?: 'unknown'), (string) config('app.key')),
            'created_at' => now(),
        ]);
    }

    private function forbidden(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'This administrator cannot grant or change the requested permissions.',
        ], 403);
    }
}
