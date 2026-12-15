<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use App\Models\UserPushSubscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
        ]);

        return $this->store($request, 'fcm', $data['fcm_token'], $data);
    }

    public function registerOneSignal(Request $request): JsonResponse
    {
        $data = $request->validate([
            'subscription_id' => ['required', 'uuid'],
            'platform' => ['required', 'string', 'min:2', 'max:24'],
            'app_version' => ['sometimes', 'nullable', 'string', 'max:32'],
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

        DB::transaction(function () use ($provider, $token, $hash, $data, $userId, $limit, $staleCutoff): void {
            // Serialize registrations per account so concurrent requests cannot
            // both observe and consume the last available subscription slot.
            User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();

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
                'platform' => $data['platform'],
                'app_version' => $data['app_version'] ?? null,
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
