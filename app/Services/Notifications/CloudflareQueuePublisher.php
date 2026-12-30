<?php

namespace App\Services\Notifications;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

final class CloudflareQueuePublisher
{
    public function isConfigured(): bool
    {
        $queue = (array) config('services.raven23_push.cloudflare_queue', []);

        return preg_match('/^[a-f0-9]{32}$/i', (string) ($queue['account_id'] ?? '')) === 1
            && preg_match('/^[a-f0-9]{32}$/i', (string) ($queue['queue_id'] ?? '')) === 1
            && trim((string) ($queue['api_token'] ?? '')) !== ''
            && strlen((string) ($queue['delivery_secret'] ?? '')) >= 32;
    }

    public function publish(string $outboxId): void
    {
        if (! Str::isUuid($outboxId)) {
            throw new RuntimeException('The notification outbox ID is invalid.');
        }

        if (! $this->isConfigured()) {
            throw new RuntimeException('Cloudflare Queue delivery is not configured.');
        }

        $queue = (array) config('services.raven23_push.cloudflare_queue', []);
        $url = sprintf(
            'https://api.cloudflare.com/client/v4/accounts/%s/queues/%s/messages',
            rawurlencode((string) $queue['account_id']),
            rawurlencode((string) $queue['queue_id']),
        );

        $response = Http::acceptJson()
            ->withToken((string) $queue['api_token'])
            ->connectTimeout(5)
            ->timeout(10)
            ->post($url, [
                'body' => ['outbox_id' => $outboxId],
            ]);

        if (! $response->successful() || $response->json('success') !== true) {
            throw new RuntimeException('Cloudflare Queue rejected the notification with HTTP '.$response->status().'.');
        }
    }
}
