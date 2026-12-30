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

    public function isReady(): bool
    {
        if (! (bool) config('services.raven23_push.enabled', false)
            || (string) config('services.raven23_push.provider', 'none') !== 'fcm') {
            return false;
        }

        $dispatchDriver = (string) config('services.raven23_push.dispatch_driver', 'database');
        if (! in_array($dispatchDriver, ['database', 'cloudflare'], true)) {
            return false;
        }

        if ($dispatchDriver === 'cloudflare' && ! app(CloudflareQueuePublisher::class)->isConfigured()) {
            return false;
        }

        $raw = (string) config('services.raven23_push.fcm_service_account_json', '');
        if ($raw === '') {
            return false;
        }

        try {
            $credentials = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }

        return is_array($credentials)
            && ($credentials['type'] ?? null) === 'service_account'
            && filled($credentials['client_email'] ?? null)
            && filled($credentials['private_key'] ?? null)
            && filled(config('services.raven23_push.fcm_project_id') ?: ($credentials['project_id'] ?? null));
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
