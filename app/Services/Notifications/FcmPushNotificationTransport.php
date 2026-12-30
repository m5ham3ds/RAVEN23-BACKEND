<?php

namespace App\Services\Notifications;

use App\Contracts\Notifications\FcmAccessTokenProvider;
use App\Contracts\Notifications\PushNotificationTransport;
use App\Models\UserPushSubscription;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class FcmPushNotificationTransport implements PushNotificationTransport
{
    public function __construct(
        private readonly FcmAccessTokenProvider $tokens,
    ) {}

    public function deliver(
        UserPushSubscription $subscription,
        array $message,
        string $idempotencyKey,
    ): void {
        $credentials = $this->credentials();
        $projectId = trim((string) config('services.raven23_push.fcm_project_id', ''));
        if ($projectId === '') {
            $projectId = (string) ($credentials['project_id'] ?? '');
        }

        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9:.-]{2,127}$/', $projectId)) {
            throw new RuntimeException('Firebase project ID is not configured correctly.');
        }

        $token = trim((string) $subscription->token);
        if ($token === '') {
            throw new RuntimeException('The device push token is empty.');
        }

        $notification = $message['notification'] ?? $message;
        if (! is_array($notification)) {
            throw new RuntimeException('The push notification payload is invalid.');
        }
        $title = trim((string) ($notification['title'] ?? ''));
        $body = trim((string) ($notification['body'] ?? ''));
        if ($title === '' || $body === '') {
            throw new RuntimeException('The push notification title and body are required.');
        }

        $data = $message['data'] ?? [];
        if (! is_array($data)) {
            throw new RuntimeException('The push data payload is invalid.');
        }
        $normalizedData = [];
        foreach ($data as $key => $value) {
            if (! is_string($key)
                || preg_match('/^[A-Za-z][A-Za-z0-9_]{0,39}$/', $key) !== 1
                || ! is_scalar($value)) {
                throw new RuntimeException('The push data payload contains an unsupported value.');
            }
            $normalizedData[$key] = (string) $value;
        }

        if (strlen(json_encode($normalizedData, JSON_THROW_ON_ERROR)) > 2048) {
            throw new RuntimeException('The push data payload is too large.');
        }

        $accessToken = $this->tokens->accessToken($credentials);
        $endpoint = 'https://fcm.googleapis.com/v1/projects/'.rawurlencode($projectId).'/messages:send';
        $response = Http::acceptJson()
            ->withToken($accessToken)
            ->connectTimeout(5)
            ->timeout(20)
            ->post($endpoint, [
                'message' => [
                    'token' => $token,
                    'notification' => [
                        'title' => $title,
                        'body' => $body,
                    ],
                    'data' => $normalizedData,
                    'android' => [
                        'priority' => 'HIGH',
                        'collapse_key' => substr(hash('sha256', $idempotencyKey), 0, 32),
                        'notification' => [
                            'channel_id' => 'raven23_notifications',
                        ],
                    ],
                ],
            ]);

        if ($response->successful()) {
            return;
        }

        $details = $response->json('error.details', []);
        $unregistered = is_array($details) && collect($details)->contains(
            static fn (mixed $detail): bool => is_array($detail)
                && ($detail['errorCode'] ?? null) === 'UNREGISTERED'
        );
        if ($response->status() === 404 || $unregistered) {
            $subscription->delete();
        }

        $diagnosticCodes = collect($details)
            ->filter(static fn (mixed $detail): bool => is_array($detail))
            ->flatMap(static function (array $detail): array {
                return array_values(array_filter([
                    $detail['errorCode'] ?? null,
                    $detail['reason'] ?? null,
                ], static fn (mixed $value): bool => is_string($value)
                    && preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $value) === 1));
            });

        $diagnostics = collect([$response->json('error.status')])
            ->filter(static fn (mixed $value): bool => is_string($value)
                && preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $value) === 1)
            ->merge($diagnosticCodes)
            ->unique()
            ->take(5)
            ->implode('; ');

        $suffix = $diagnostics !== '' ? ' ('.$diagnostics.')' : '';
        throw new RuntimeException(
            'Firebase push delivery failed with HTTP '.$response->status().$suffix.'.'
        );
    }

    /** @return array<string, mixed> */
    private function credentials(): array
    {
        $raw = (string) config('services.raven23_push.fcm_service_account_json', '');
        if ($raw === '') {
            throw new RuntimeException('Firebase service-account credentials are not configured.');
        }

        try {
            $credentials = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RuntimeException('Firebase service-account credentials are invalid JSON.', previous: $exception);
        }

        if (! is_array($credentials)
            || ($credentials['type'] ?? null) !== 'service_account'
            || ! is_string($credentials['client_email'] ?? null)
            || ! is_string($credentials['private_key'] ?? null)
            || ! is_string($credentials['project_id'] ?? null)) {
            throw new RuntimeException('Firebase service-account credentials are incomplete.');
        }

        return $credentials;
    }
}
