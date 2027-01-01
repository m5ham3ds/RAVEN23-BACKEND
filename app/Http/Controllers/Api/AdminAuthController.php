<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Admin\AdminTotp;
use App\Support\GoogleIdTokenVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Throwable;

class AdminAuthController extends Controller
{
    private readonly GoogleIdTokenVerifier $googleVerifier;

    private readonly AdminTotp $totp;

    public function __construct(GoogleIdTokenVerifier $googleVerifier, AdminTotp $totp)
    {
        $this->googleVerifier = $googleVerifier;
        $this->totp = $totp;
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:190'],
            'password' => ['required', 'string', 'max:128'],
        ]);

        $email = Str::lower(trim($data['email']));
        $user = User::query()->where('email', $email)->first();

        if ($user === null || $user->is_guest || is_string($user->password) === false || Hash::check($data['password'], $user->password) === false) {
            return response()->json([
                'success' => false,
                'message' => 'The supplied RAVEN23 credentials are invalid.',
            ], 401)->header('Cache-Control', 'no-store');
        }

        if ($this->isVerifiedUser($user) === false) {
            return response()->json([
                'success' => false,
                'message' => 'Verify this RAVEN23 account email before using administrator access.',
            ], 403)->header('Cache-Control', 'no-store');
        }

        return $this->issueChallenge($user, 'password');
    }

    public function google(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id_token' => ['required', 'string', 'min:20', 'max:8192'],
        ]);

        if (filled(config('services.google.client_id')) === false) {
            return response()->json([
                'success' => false,
                'message' => 'Google authentication is not configured on the backend.',
            ], 503)->header('Cache-Control', 'no-store');
        }

        try {
            $claims = $this->googleVerifier->verify($data['id_token']);
        } catch (Throwable $exception) {
            return response()->json([
                'success' => false,
                'message' => 'Google authentication is temporarily unavailable.',
            ], 503, ['Retry-After' => '30'])->header('Cache-Control', 'no-store');
        }

        if (
            is_array($claims) === false
            || is_string($claims['sub'] ?? null) === false
            || trim($claims['sub']) === ''
            || is_string($claims['email'] ?? null) === false
            || trim($claims['email']) === ''
            || ($claims['email_verified'] ?? false) !== true
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Google identity token is invalid or its email is not verified.',
            ], 401)->header('Cache-Control', 'no-store');
        }

        $googleId = trim($claims['sub']);
        $email = Str::lower(trim($claims['email']));

        $user = DB::transaction(function () use ($claims, $googleId, $email): ?User {
            $user = User::query()
                ->where('google_id', $googleId)
                ->lockForUpdate()
                ->first();

            if ($user === null) {
                $user = User::query()
                    ->where('email', $email)
                    ->lockForUpdate()
                    ->first();
            }

            if ($user === null || $user->is_guest || hash_equals(Str::lower((string) $user->email), $email) === false) {
                return null;
            }

            if ($user->google_id && hash_equals((string) $user->google_id, $googleId) === false) {
                return null;
            }

            if (empty($user->google_id)) {
                $domain = Str::lower(Str::afterLast($email, '@'));
                $hostedDomain = Str::lower(trim((string) ($claims['hd'] ?? '')));
                $googleControlsEmail = $domain === 'gmail.com'
                    || ($hostedDomain !== '' && hash_equals($domain, $hostedDomain));

                if ($googleControlsEmail === false) {
                    return null;
                }
            }

            $updates = ['google_id' => $googleId, 'is_verified' => true];
            if ($user->email_verified_at === null) {
                $updates['email_verified_at'] = now();
            }
            $user->forceFill($updates)->save();

            return $user->fresh();
        });

        if ($user === null || $this->isVerifiedUser($user) === false) {
            return response()->json([
                'success' => false,
                'message' => 'This Google identity is not linked to an eligible RAVEN23 account.',
            ], 401)->header('Cache-Control', 'no-store');
        }

        return $this->issueChallenge($user, 'google');
    }

    public function verifyMfa(Request $request): JsonResponse
    {
        $data = $request->validate([
            'challenge_id' => ['required', 'uuid'],
            'code' => ['required', 'digits:6'],
        ]);

        $result = DB::transaction(function () use ($data, $request): array {
            $challenge = DB::table('admin_login_challenges')
                ->where('id', $data['challenge_id'])
                ->lockForUpdate()
                ->first();

            if (
                $challenge === null
                || $challenge->consumed_at !== null
                || now()->greaterThanOrEqualTo($challenge->expires_at)
                || (int) $challenge->attempts >= 5
            ) {
                return ['error' => 'challenge_invalid'];
            }

            $membership = DB::table('admin_memberships')
                ->where('id', $challenge->membership_id)
                ->where('user_id', $challenge->user_id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if ($membership === null || empty($membership->mfa_secret)) {
                return ['error' => 'challenge_invalid'];
            }

            try {
                $secret = Crypt::decryptString((string) $membership->mfa_secret);
            } catch (Throwable) {
                return ['error' => 'mfa_unavailable'];
            }

            if ($this->totp->verify($secret, (string) $data['code']) === false) {
                DB::table('admin_login_challenges')
                    ->where('id', $challenge->id)
                    ->update(['attempts' => DB::raw('attempts + 1'), 'updated_at' => now()]);

                return ['error' => 'code_invalid'];
            }

            $user = User::query()->find($membership->user_id);
            if ($user === null || $this->isVerifiedUser($user) === false) {
                return ['error' => 'challenge_invalid'];
            }

            $now = now();

            if ((bool) $membership->mfa_enabled === false || $membership->mfa_confirmed_at === null) {
                DB::table('admin_memberships')
                    ->where('id', $membership->id)
                    ->update([
                        'mfa_enabled' => true,
                        'mfa_confirmed_at' => $now,
                        'updated_at' => $now,
                    ]);
            }

            DB::table('admin_login_challenges')
                ->where('id', $challenge->id)
                ->update(['consumed_at' => $now, 'updated_at' => $now]);

            $plainToken = bin2hex(random_bytes(32));
            $expiresAt = $now->copy()->addHours(max(1, (int) config('security.admin_session_hours', 12)));
            $sessionId = (string) Str::uuid();

            DB::table('admin_sessions')->insert([
                'id' => $sessionId,
                'membership_id' => $membership->id,
                'token_hash' => hash('sha256', $plainToken),
                'expires_at' => $expiresAt,
                'last_used_at' => $now,
                'revoked_at' => null,
                'ip_fingerprint' => $this->fingerprint('ip', (string) ($request->ip() ?: 'unknown')),
                'user_agent_hash' => hash('sha256', (string) $request->userAgent()),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit((int) $membership->id, 'admin.session.created', (int) $membership->id, [
                'method' => (string) $challenge->method,
            ], $request);

            return [
                'token' => $plainToken,
                'admin' => $this->adminDto($user, $membership),
                'expires_at' => $expiresAt->toISOString(),
            ];
        });

        if (isset($result['error'])) {
            $unavailable = $result['error'] === 'mfa_unavailable';

            return response()->json([
                'success' => false,
                'message' => $unavailable
                    ? 'Administrator MFA is temporarily unavailable.'
                    : 'The verification challenge or code is invalid or expired.',
            ], $unavailable ? 503 : 422)->header('Cache-Control', 'no-store');
        }

        return response()->json([
            'success' => true,
            'token' => $result['token'],
            'admin' => $result['admin'],
            'expires_at' => $result['expires_at'],
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * Safe, credential-less capability check for the authenticated RAVEN23
     * account. This never creates an administrator session or returns
     * membership details; it mirrors the membership and owner checks required
     * before the ADMIN app can use its own session.
     */
    public function access(Request $request): JsonResponse
    {
        $user = $request->user();
        $canAccessAdmin = false;

        if ($user instanceof User && $this->isVerifiedUser($user)) {
            $membership = DB::table('admin_memberships')
                ->where('user_id', $user->getKey())
                ->where('status', 'active')
                ->first();

            $membershipCanAuthenticate = $membership !== null
                && (
                    (bool) $membership->mfa_enabled === false
                    || (
                        $membership->mfa_confirmed_at !== null
                        && filled($membership->mfa_secret)
                    )
                );

            if ($membershipCanAuthenticate) {
                $canAccessAdmin = $membership->role !== 'owner'
                    || (int) DB::table('admin_owner_registry')
                        ->where('id', 1)
                        ->value('user_id') === (int) $user->getKey();
            }
        }

        return response()->json([
            'success' => true,
            'can_access_admin' => $canAccessAdmin,
        ])->header('Cache-Control', 'no-store');
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'admin' => $this->adminDto(
                $request->attributes->get('raven23_admin_user'),
                $request->attributes->get('raven23_admin_membership'),
            ),
        ])->header('Cache-Control', 'no-store');
    }

    public function logout(Request $request): JsonResponse
    {
        $session = $request->attributes->get('raven23_admin_session');
        if (is_object($session)) {
            DB::table('admin_sessions')
                ->where('id', $session->id)
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'updated_at' => now()]);

            $membership = $request->attributes->get('raven23_admin_membership');
            $this->audit((int) $membership->id, 'admin.session.revoked', (int) $membership->id, [], $request);
        }

        return response()->json(['success' => true]);
    }

    private function issueChallenge(User $user, string $method): JsonResponse
    {
        $membership = DB::table('admin_memberships')
            ->where('user_id', $user->getKey())
            ->where('status', 'active')
            ->first();

        if ($membership === null) {
            return response()->json([
                'success' => false,
                'message' => 'Administrator access has not been assigned to this RAVEN23 account.',
            ], 403)->header('Cache-Control', 'no-store');
        }

        // MFA is opt-in for each administrator membership. A disabled factor
        // must never create a challenge or disclose a pending enrollment seed.

        if ((int) $membership->mfa_enabled === 0) {
            return $this->issueAdminSession($user, $membership, $method);
        }

        if (empty($membership->mfa_secret) || $membership->mfa_confirmed_at === null) {
            return response()->json([
                'success' => false,
                'message' => 'Administrator MFA is enabled but is not correctly enrolled. Contact the RAVEN23 owner.',
            ], 503)->header('Cache-Control', 'no-store');
        }

        try {
            $secret = Crypt::decryptString((string) $membership->mfa_secret);
        } catch (Throwable) {
            return response()->json([
                'success' => false,
                'message' => 'Administrator MFA could not be verified securely.',
            ], 503)->header('Cache-Control', 'no-store');
        }

        $challengeId = (string) Str::uuid();
        $now = now();
        DB::table('admin_login_challenges')->insert([
            'id' => $challengeId,
            'user_id' => $user->getKey(),
            'membership_id' => $membership->id,
            'method' => $method,
            'attempts' => 0,
            'expires_at' => $now->copy()->addMinutes(5),
            'consumed_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return response()->json([
            'success' => true,
            'mfa_required' => true,
            'challenge' => ['id' => $challengeId],
            'mfa_setup_required' => false,
        ])->header('Cache-Control', 'no-store');
    }

    private function issueAdminSession(User $user, object $membership, string $method): JsonResponse
    {
        $now = now();
        $plainToken = bin2hex(random_bytes(32));
        $expiresAt = $now->copy()->addHours(
            max(1, (int) config('security.admin_session_hours', 12))
        );
        $sessionId = (string) Str::uuid();

        DB::table('admin_sessions')->insert([
            'id' => $sessionId,
            'membership_id' => $membership->id,
            'token_hash' => hash('sha256', $plainToken),
            'expires_at' => $expiresAt,
            'last_used_at' => $now,
            'revoked_at' => null,
            'ip_fingerprint' => $this->fingerprint('ip', (string) (request()->ip() ?: 'unknown')),
            'user_agent_hash' => hash('sha256', (string) request()->userAgent()),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->audit(
            (int) $membership->id,
            'admin.session.created',
            (int) $membership->id,
            ['method' => $method, 'mfa' => 'disabled'],
            request(),
        );

        return response()->json([
            'success' => true,
            'mfa_required' => false,
            'token' => $plainToken,
            'admin' => $this->adminDto($user, $membership),
            'expires_at' => $expiresAt->toISOString(),
        ])->header('Cache-Control', 'no-store');
    }

    private function adminDto(User $user, object $membership): array
    {
        $permissions = json_decode((string) ($membership->permissions ?? '[]'), true);

        return [
            'id' => (string) $membership->id,
            'user_id' => (string) $user->getKey(),
            'display_name' => (string) $user->name,
            'email' => (string) $user->email,
            'role' => (string) $membership->role,
            'permissions' => is_array($permissions)
                ? array_values(array_filter($permissions, 'is_string'))
                : [],
        ];
    }

    private function isVerifiedUser(User $user): bool
    {
        return (bool) $user->is_guest === false && ($user->email_verified_at !== null || (bool) $user->is_verified);
    }

    private function audit(
        int $actorMembershipId,
        string $event,
        ?int $subjectMembershipId,
        array $metadata,
        Request $request,
    ): void {
        DB::table('admin_audit_logs')->insert([
            'id' => (string) Str::uuid(),
            'actor_membership_id' => $actorMembershipId,
            'event' => $event,
            'subject_membership_id' => $subjectMembershipId,
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
            'ip_fingerprint' => $this->fingerprint('ip', (string) ($request->ip() ?: 'unknown')),
            'created_at' => now(),
        ]);
    }

    private function fingerprint(string $purpose, string $value): string
    {
        return hash_hmac('sha256', $purpose.':'.$value, (string) config('app.key'));
    }
}
