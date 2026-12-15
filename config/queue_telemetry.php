<?php

$heartbeatInterval = max(1, (int) env('QUEUE_WORKER_HEARTBEAT_INTERVAL_SECONDS', 60));

return [
    'heartbeat_interval_seconds' => $heartbeatInterval,
    'retention_days' => max(1, (int) env('QUEUE_WORKER_TELEMETRY_RETENTION_DAYS', 30)),
    'stale_after_seconds' => max(
        $heartbeatInterval + 1,
        (int) env('QUEUE_WORKER_STALE_AFTER_SECONDS', 180),
    ),
    'cleanup_batch' => max(1, min(5000, (int) env('QUEUE_WORKER_TELEMETRY_CLEANUP_BATCH', 500))),
    'metrics_window_days' => max(1, min(30, (int) env('QUEUE_WORKER_METRICS_WINDOW_DAYS', 7))),
    'metrics_sample_limit' => max(100, min(5000, (int) env('QUEUE_WORKER_METRICS_SAMPLE_LIMIT', 1000))),
];
