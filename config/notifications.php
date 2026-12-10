<?php

return [
    'outbox_redispatch_after_seconds' => (int) env('NOTIFICATION_OUTBOX_REDISPATCH_AFTER_SECONDS', 300),
    'outbox_dispatch_batch' => (int) env('NOTIFICATION_OUTBOX_DISPATCH_BATCH', 100),
    'worker_queues' => array_values(array_unique(array_filter(array_map(
        static fn (string $queue): string => trim($queue),
        explode(',', (string) env('QUEUE_WORKER_QUEUES', 'mail,push,default')),
    ), static fn (string $queue): bool => $queue !== ''))),
];
