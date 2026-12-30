<?php

namespace Tests\Feature;

use App\Contracts\Notifications\FcmAccessTokenProvider;
use App\Models\UserPushSubscription;
use App\Services\Notifications\FcmPushNotificationTransport;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

final class FcmPushNotificationTransportTest extends TestCase
{
    public function test_fcm_http_errors_include_safe_google_error_codes(): void
    {
        config([
            'services.raven23_push.fcm_project_id' => 'raven23-m5ham3ds',
            'services.raven23_push.fcm_service_account_json' => json_encode([
                'type' => 'service_account',
                'project_id' => 'raven23-m5ham3ds',
                'client_email' => 'synthetic-fcm-sender@raven23-m5ham3ds.iam.gserviceaccount.com',
                'private_key' => 'synthetic-private-key-not-used-by-this-test',
            ], JSON_THROW_ON_ERROR),
        ]);

        Http::fake([
            'https://fcm.googleapis.com/*' => Http::response([
                'error' => [
                    'code' => 403,
                    'message' => 'Permission denied.',
                    'status' => 'PERMISSION_DENIED',
                    'details' => [
                        [
                            '@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError',
                            'errorCode' => 'SENDER_ID_MISMATCH',
                        ],
                        [
                            '@type' => 'type.googleapis.com/google.rpc.ErrorInfo',
                            'reason' => 'IAM_PERMISSION_DENIED',
                        ],
                    ],
                ],
            ], 403),
        ]);

        $tokens = new class implements FcmAccessTokenProvider
        {
            public function accessToken(array $credentials): string
            {
                return 'synthetic-oauth-access-token';
            }
        };

        $subscription = new UserPushSubscription([
            'token' => 'synthetic-device-registration-token',
        ]);

        $transport = new FcmPushNotificationTransport($tokens);

        try {
            $transport->deliver($subscription, [
                'notification' => [
                    'title' => 'RAVEN23 test',
                    'body' => 'Synthetic notification',
                ],
                'data' => ['type' => 'admin_push'],
            ], 'synthetic-idempotency-key');

            $this->fail('The FCM transport should reject a synthetic HTTP 403 response.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Firebase push delivery failed with HTTP 403 (PERMISSION_DENIED; SENDER_ID_MISMATCH; IAM_PERMISSION_DENIED).',
                $exception->getMessage(),
            );
            $this->assertStringNotContainsString('synthetic-private-key', $exception->getMessage());
            $this->assertStringNotContainsString('synthetic-device-registration-token', $exception->getMessage());
        }

        Http::assertSent(static fn ($request): bool => $request->method() === 'POST'
            && $request->url() === 'https://fcm.googleapis.com/v1/projects/raven23-m5ham3ds/messages:send'
            && $request->hasHeader('Authorization', 'Bearer synthetic-oauth-access-token'));
    }
}
