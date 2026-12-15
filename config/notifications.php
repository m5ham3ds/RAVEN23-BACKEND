<?php

return [
    'outbox_redispatch_after_seconds' => (int) env('NOTIFICATION_OUTBOX_REDISPATCH_AFTER_SECONDS', 300),
    'outbox_dispatch_batch' => (int) env('NOTIFICATION_OUTBOX_DISPATCH_BATCH', 100),
    'worker_queues' => array_values(array_unique(array_filter(array_map(
        static fn (string $queue): string => trim($queue),
        explode(',', (string) env('QUEUE_WORKER_QUEUES', 'mail,push,default')),
    ), static fn (string $queue): bool => $queue !== ''))),

    'outbox_retention' => [
        'sent_payload_days' => max(1, (int) env('NOTIFICATION_OUTBOX_SENT_PAYLOAD_RETENTION_DAYS', 7)),
        'failed_payload_days' => max(1, (int) env('NOTIFICATION_OUTBOX_FAILED_PAYLOAD_RETENTION_DAYS', 30)),
        'cleanup_batch' => max(1, min(5000, (int) env('NOTIFICATION_OUTBOX_CLEANUP_BATCH', 500))),
    ],

    'push_subscription_limit_per_user_provider' => max(1, min(100, (int) env('RAVEN23_PUSH_SUBSCRIPTION_LIMIT', 10))),
    'push_subscription_stale_days' => max(1, (int) env('RAVEN23_PUSH_SUBSCRIPTION_STALE_DAYS', 90)),
    'push_subscription_cleanup_batch' => max(1, min(5000, (int) env('RAVEN23_PUSH_SUBSCRIPTION_CLEANUP_BATCH', 500))),
];
