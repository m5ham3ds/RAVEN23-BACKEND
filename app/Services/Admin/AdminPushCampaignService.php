<?php

namespace App\Services\Admin;

use App\Models\User;
use App\Services\Notifications\CloudflareQueuePublisher;
use App\Services\Notifications\NotificationOutboxService;
use Illuminate\Support\Str;
use RuntimeException;

final class AdminPushCampaignService
{
    public function __construct(
        private readonly NotificationOutboxService $outbox,
    ) {}

    public function readinessStatus(): array
    {
        $enabled = (bool) config('services.raven23_push.enabled', false);
        $provider = (string) config('services.raven23_push.provider', 'none');
        $dispatchDriver = (string) config('services.raven23_push.dispatch_driver', 'database');
        $raw = (string) config('services.raven23_push.fcm_service_account_json', '');
        $credentials = null;

        if ($raw !== '') {
            try {
                $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                $credentials = is_array($decoded) ? $decoded : null;
            } catch (\JsonException) {
                $credentials = null;
            }
        }

        $serviceAccountValid = is_array($credentials)
            && ($credentials['type'] ?? null) === 'service_account'
            && filled($credentials['client_email'] ?? null)
            && filled($credentials['private_key'] ?? null);
        $projectIdConfigured = filled(
            config('services.raven23_push.fcm_project_id') ?: ($credentials['project_id'] ?? null)
        );
        $driverSupported = $dispatchDriver === 'cloudflare'
            || (app()->environment(['local', 'testing']) && $dispatchDriver === 'database');
        $cloudflareQueueConfigured = $dispatchDriver !== 'cloudflare'
            || app(CloudflareQueuePublisher::class)->isConfigured();

        $missing = [];
        if (! $enabled) {
            $missing[] = 'push_enabled';
        }
        if ($provider !== 'fcm') {
            $missing[] = 'provider_fcm';
        }
        if (! $driverSupported) {
            $missing[] = 'dispatch_driver_supported';
        }
        if ($raw === '') {
            $missing[] = 'service_account_json_present';
        } elseif (! $serviceAccountValid) {
            $missing[] = 'service_account_json_valid';
        }
        if (! $projectIdConfigured) {
            $missing[] = 'project_id_present';
        }
        if (! $cloudflareQueueConfigured) {
            $missing[] = 'cloudflare_queue_configured';
        }

        return [
            'ready' => $missing === [],
            'enabled' => $enabled,
            'provider' => $provider,
            'dispatch_driver' => $dispatchDriver,
            'service_account_json_present' => $raw !== '',
            'service_account_json_valid' => $serviceAccountValid,
            'project_id_configured' => $projectIdConfigured,
            'cloudflare_queue_configured' => $cloudflareQueueConfigured,
            'missing' => $missing,
        ];
    }

    public function isReady(): bool
    {
        return $this->readinessStatus()['ready'];
    }

    /** @return array{campaign_id: string, queued_accounts: int, queued_devices: int} */
    public function send(
        string $title,
        string $body,
        ?int $targetUserId = null,
        ?string $campaignId = null,
        array $additionalData = [],
    ): array {
        if (! $this->isReady()) {
            throw new RuntimeException('FCM delivery is disabled or not configured on the server.');
        }

        $campaignId ??= (string) Str::uuid();
        $query = User::query()->whereHas('pushSubscriptions', function ($subscriptions): void {
            $subscriptions->where('provider', 'fcm')
                ->where(static function ($fresh): void {
                    $fresh->whereNull('last_seen_at')
                        ->orWhere('last_seen_at', '>=', now()->subDays(
                            max(1, (int) config('notifications.push_subscription_stale_days', 90))
                        ));
                });
        });

        if ($targetUserId !== null) {
            $query->whereKey($targetUserId);
        }

        $eligibleAccounts = (clone $query)->count();
        $queuedDevices = 0;
        $query->orderBy('users.id')->chunkById(100, function ($users) use (
            $campaignId,
            $title,
            $body,
            $additionalData,
            &$queuedDevices,
        ): void {
            foreach ($users as $user) {
                $queuedDevices += count($this->outbox->queuePush(
                    $user,
                    'admin-push:'.$campaignId,
                    $title,
                    $body,
                    [
                        ...array_merge([
                            'type' => 'admin_push',
                            'event_id' => $campaignId,
                        ], $additionalData),
                    ],
                ));
            }
        });

        return [
            'campaign_id' => $campaignId,
            'queued_accounts' => $eligibleAccounts,
            'queued_devices' => $queuedDevices,
        ];
    }

    /** @return array{queued_accounts: int, queued_devices: int} */
    public function queueAppConfigRefresh(int $revisionId): array
    {
        if (! $this->isReady()) {
            return ['queued_accounts' => 0, 'queued_devices' => 0];
        }

        $result = $this->send(
            'RAVEN23',
            'Application settings were updated. Open the app to apply the latest settings.',
            null,
            'app-config-updated-'.$revisionId,
            ['type' => 'config_refresh', 'refresh_config' => true],
        );

        return [
            'queued_accounts' => $result['queued_accounts'],
            'queued_devices' => $result['queued_devices'],
        ];
    }
}
