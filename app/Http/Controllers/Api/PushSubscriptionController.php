<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use App\Models\UserPushSubscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\PersonalAccessToken;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class PushSubscriptionController
{
    public function registerFcm(Request $request): JsonResponse
    {
        $data = $request->validate([
            'fcm_token' => ['required', 'string', 'min:20', 'max:4096', 'regex:/^\\S+$/'],
            'platform' => ['required', 'string', 'min:2', 'max:24'],
            'app_version' => ['sometimes', 'nullable', 'string', 'max:32'],
            'device_id' => ['sometimes', 'nullable', 'uuid'],
            'device_fingerprint' => ['sometimes', 'nullable', 'string', 'regex:/^[a-f0-9]{64}$/i'],
            'device_name' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        return $this->store($request, 'fcm', $data['fcm_token'], $data);
    }

    public function registerOneSignal(Request $request): JsonResponse
    {
        $data = $request->validate([
            'subscription_id' => ['required', 'uuid'],
            'platform' => ['required', 'string', 'min:2', 'max:24'],
            'app_version' => ['sometimes', 'nullable', 'string', 'max:32'],
            'device_id' => ['sometimes', 'nullable', 'uuid'],
            'device_fingerprint' => ['sometimes', 'nullable', 'string', 'regex:/^[a-f0-9]{64}$/i'],
            'device_name' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        return $this->store($request, 'onesignal', $data['subscription_id'], $data);
    }

    public function unregisterOneSignal(Request $request, string $subscriptionId): JsonResponse
    {
        abort_unless(
            preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $subscriptionId) === 1,
            404
        );

        $hash = $this->tokenHash('onesignal', $subscriptionId);

        UserPushSubscription::query()
            ->where('user_id', $request->user()->getKey())
            ->where('provider', 'onesignal')
            ->where('token_hash', $hash)
            ->delete();

        return response()->json(['success' => true]);
    }

    private function store(Request $request, string $provider, string $token, array $data): JsonResponse
    {
        $hash = $this->tokenHash($provider, $token);
        $userId = (int) $request->user()->getKey();
        $limit = max(1, (int) config('notifications.push_subscription_limit_per_user_provider', 10));
        $staleCutoff = now()->subDays(
            max(1, (int) config('notifications.push_subscription_stale_days', 90))
        );

        DB::transaction(function () use ($request, $provider, $token, $hash, $data, $userId, $limit, $staleCutoff): void {
            // Serialize registrations per account so concurrent requests cannot
            // both observe and consume the last available subscription slot.
            $user = User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();

            $deviceId = $data['device_id'] ?? null;
            $fingerprint = isset($data['device_fingerprint'])
                ? strtolower(trim((string) $data['device_fingerprint']))
                : null;
            $deviceName = $data['device_name'] ?? null;
            $platform = $data['platform'];

            // A refreshed app can identify an existing session even when that
            // session was created by an older client without a stable fingerprint.
            // Enrich both the account registry and its current Sanctum token.
            if (is_string($deviceId) && $deviceId !== '') {
                $deviceRow = [
                    'user_id' => $userId,
                    'device_id' => $deviceId,
                    'device_name' => $deviceName,
                    'platform' => $platform,
                    'first_seen_at' => now(),
                    'last_seen_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
                $updates = ['device_name', 'platform', 'last_seen_at', 'updated_at'];
                if ($fingerprint !== null && Schema::hasColumn('user_devices', 'device_fingerprint')) {
                    $deviceRow['device_fingerprint'] = $fingerprint;
                    $updates[] = 'device_fingerprint';
                }
                DB::table('user_devices')->upsert(
                    [$deviceRow],
                    ['user_id', 'device_id'],
                    $updates,
                );

                // Use the authenticated request user: the freshly queried
                // row used for locking does not carry Sanctum's current token.
                $authenticatedUser = $request->user();
                $currentToken = $authenticatedUser instanceof User
                    ? $authenticatedUser->currentAccessToken()
                    : null;
                if ($currentToken instanceof PersonalAccessToken && Schema::hasColumn('personal_access_tokens', 'device_id')) {
                    $tokenMetadata = [
                        'device_id' => $deviceId,
                        'device_name' => $deviceName,
                        'platform' => $platform,
                    ];
                    if ($fingerprint !== null && Schema::hasColumn('personal_access_tokens', 'device_fingerprint')) {
                        $tokenMetadata['device_fingerprint'] = $fingerprint;
                    }
                    $currentToken->forceFill($tokenMetadata)->save();
                }
            }

            $existing = UserPushSubscription::query()
                ->where('provider', $provider)
                ->where('token_hash', $hash)
                ->lockForUpdate()
                ->first();

            $active = UserPushSubscription::query()
                ->where('user_id', $userId)
                ->where('provider', $provider)
                ->where(static function ($query) use ($staleCutoff): void {
                    // Unknown legacy last_seen_at values are retained conservatively.
                    $query->whereNull('last_seen_at')
                        ->orWhere('last_seen_at', '>=', $staleCutoff);
                });

            if ($existing !== null && (int) $existing->user_id === $userId) {
                $active->whereKeyNot($existing->getKey());
            }

            if ($active->count() >= $limit) {
                $field = $provider === 'fcm' ? 'fcm_token' : 'subscription_id';

                throw ValidationException::withMessages([
                    $field => ["This account already has the maximum of {$limit} active subscriptions for this provider."],
                ]);
            }

            $attributes = [
                'user_id' => $userId,
                'token' => $token,
                'platform' => $platform,
                'app_version' => $data['app_version'] ?? null,
                'device_id' => $deviceId,
                'device_fingerprint' => $fingerprint,
                'device_name' => $deviceName,
                'last_seen_at' => now(),
            ];

            if ($existing === null) {
                UserPushSubscription::query()->create($attributes + [
                    'provider' => $provider,
                    'token_hash' => $hash,
                ]);

                return;
            }

            $existing->fill($attributes)->save();
        });

        return response()->json(['success' => true]);
    }

    private function tokenHash(string $provider, string $token): string
    {
        $key = (string) config('app.key');
        if ($key === '') {
            throw new RuntimeException('Application encryption key is unavailable.');
        }

        return hash_hmac('sha256', $provider.':'.$token, $key);
    }
}
