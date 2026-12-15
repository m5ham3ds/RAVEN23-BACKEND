<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Queue\Failed\CountableFailedJobProvider;
use Illuminate\Queue\Failed\NullFailedJobProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Throwable;

class NotificationOutboxStatus extends Command
{
    protected $signature = 'notifications:outbox-status {--json : Emit machine-readable aggregate counts.}';

    protected $description = 'Report notification outbox health without exposing user or message data.';

    private const CLAIM_LEASE_SECONDS = 60;

    /**
     * Read queue-driver metrics without pretending that every driver exposes
     * the same operational detail. The oldest reference timestamp is
     * intentionally driver-defined, not a normalized ready-queue wait.
     *
     * @return array{
     *     driver_reported_pending_size: int|null,
     *     pending_size_status: string,
     *     driver_reported_delayed_size: int|null,
     *     delayed_size_status: string,
     *     driver_reported_reserved_size: int|null,
     *     reserved_size_status: string,
     *     oldest_pending_reference_age_seconds: int|null,
     *     oldest_pending_reference_status: string
     * }
     */
    private function queueDepthMetrics(object $queueConnection, string $queueName, Carbon $now): array
    {
        [$pendingSize, $pendingStatus] = $this->readQueueMetric(
            $queueConnection,
            'pendingSize',
            $queueName,
        );
        [$delayedSize, $delayedStatus] = $this->readQueueMetric(
            $queueConnection,
            'delayedSize',
            $queueName,
        );
        [$reservedSize, $reservedStatus] = $this->readQueueMetric(
            $queueConnection,
            'reservedSize',
            $queueName,
        );

        $oldestPendingAge = null;
        if ($pendingStatus !== 'available') {
            $oldestPendingStatus = 'pending_size_'.$pendingStatus;
        } elseif ($pendingSize === 0) {
            $oldestPendingStatus = 'empty';
        } else {
            [$oldestReferenceTimestamp, $oldestReferenceStatus] = $this->readQueueMetric(
                $queueConnection,
                'creationTimeOfOldestPendingJob',
                $queueName,
            );

            if ($oldestReferenceStatus === 'available' && $oldestReferenceTimestamp > 0) {
                $oldestPendingAge = max(0, $now->getTimestamp() - $oldestReferenceTimestamp);
                $oldestPendingStatus = 'available';
            } elseif ($oldestReferenceStatus === 'unsupported') {
                $oldestPendingStatus = 'unsupported';
            } elseif ($oldestReferenceStatus === 'read_failed') {
                $oldestPendingStatus = 'read_failed';
            } else {
                $oldestPendingStatus = 'not_reported_by_driver';
            }
        }

        return [
            'driver_reported_pending_size' => $pendingSize,
            'pending_size_status' => $pendingStatus,
            'driver_reported_delayed_size' => $delayedSize,
            'delayed_size_status' => $delayedStatus,
            'driver_reported_reserved_size' => $reservedSize,
            'reserved_size_status' => $reservedStatus,
            'oldest_pending_reference_age_seconds' => $oldestPendingAge,
            'oldest_pending_reference_status' => $oldestPendingStatus,
        ];
    }

    /**
     * Invoke an optional Laravel queue-driver metric only when the connection
     * exposes it. Exceptions are represented by a generic status; their
     * messages and queue payloads are never emitted.
     *
     * @return array{int|null, string}
     */
    private function readQueueMetric(object $queueConnection, string $method, string $queueName): array
    {
        if (! method_exists($queueConnection, $method)) {
            return [null, 'unsupported'];
        }

        try {
            $value = $queueConnection->{$method}($queueName);
        } catch (Throwable) {
            return [null, 'read_failed'];
        }

        if (! is_numeric($value) || (int) $value < 0) {
            return [null, 'unavailable'];
        }

        return [(int) $value, 'available'];
    }

    /**
     * DynamoDB and null failed-job providers are deliberately not initialized
     * for this summary: DynamoDB does not expose Laravel's countable provider
     * contract, and a null provider does not retain failed jobs.
     *
     * @return array{CountableFailedJobProvider|null, string}
     */
    private function resolveFailedJobProvider(): array
    {
        $driver = config('queue.failed.driver');

        if ($driver === null || $driver === 'null') {
            return [null, 'disabled'];
        }

        if ($driver === 'dynamodb') {
            return [null, 'unsupported'];
        }

        try {
            $provider = app('queue.failer');
        } catch (Throwable) {
            return [null, 'read_failed'];
        }

        if ($provider instanceof NullFailedJobProvider) {
            return [null, 'disabled'];
        }

        if (! $provider instanceof CountableFailedJobProvider) {
            return [null, 'unsupported'];
        }

        return [$provider, 'available'];
    }

    /**
     * @return array{int|null, string}
     */
    private function failedJobCountForQueue(
        ?CountableFailedJobProvider $provider,
        string $providerStatus,
        string $connectionName,
        string $queueName,
    ): array {
        if ($providerStatus !== 'available' || $provider === null) {
            return [null, $providerStatus];
        }

        try {
            return [
                (int) $provider->count($connectionName, $queueName),
                'available',
            ];
        } catch (Throwable) {
            return [null, 'read_failed'];
        }
    }

    public function handle(): int
    {
        $now = now();
        $queueConnectionName = (string) config('queue.default', 'database');
        $workerQueues = array_values(array_unique(array_filter(array_map(
            static fn (mixed $queue): string => trim((string) $queue),
            (array) config('notifications.worker_queues', ['mail', 'push', 'default']),
        ), static fn (string $queue): bool => $queue !== '')));
        $queueConnection = Queue::connection($queueConnectionName);
        [$failedJobProvider, $failedJobProviderStatus] = $this->resolveFailedJobProvider();
        $queueDepthByQueue = [];
        $failedJobsByQueue = [];

        foreach ($workerQueues as $queueName) {
            $queueDepthByQueue[] = [
                'queue' => $queueName,
                'reported_size' => (int) $queueConnection->size($queueName),
                ...$this->queueDepthMetrics($queueConnection, $queueName, $now),
            ];

            [$failedJobCount, $failedJobCountStatus] = $this->failedJobCountForQueue(
                $failedJobProvider,
                $failedJobProviderStatus,
                $queueConnectionName,
                $queueName,
            );

            $failedJobsByQueue[] = [
                'queue' => $queueName,
                'failed_job_count' => $failedJobCount,
                'status' => $failedJobCountStatus,
            ];
        }

        $groups = DB::table('notification_outbox')
            ->select('notification_type', 'status')
            ->selectRaw('COUNT(*) as record_count')
            ->groupBy('notification_type', 'status')
            ->orderBy('notification_type')
            ->orderBy('status')
            ->get()
            ->map(static fn ($row): array => [
                'notification_type' => (string) $row->notification_type,
                'status' => (string) $row->status,
                'record_count' => (int) $row->record_count,
            ])
            ->all();

        $pendingDueQuery = DB::table('notification_outbox')
            ->where('status', 'pending')
            ->where('available_at', '<=', $now);
        $pendingDue = (clone $pendingDueQuery)->count();
        $oldestDue = (clone $pendingDueQuery)->orderBy('created_at')->value('created_at');
        $pendingScheduled = DB::table('notification_outbox')
            ->where('status', 'pending')
            ->where('available_at', '>', $now)
            ->count();
        $processing = DB::table('notification_outbox')
            ->where('status', 'processing')
            ->count();
        $claimCutoff = $now->copy()->subSeconds(self::CLAIM_LEASE_SECONDS);
        $expiredClaims = DB::table('notification_outbox')
            ->where('status', 'processing')
            ->where(static function ($query) use ($claimCutoff): void {
                $query->whereNull('claimed_at')
                    ->orWhere('claimed_at', '<=', $claimCutoff);
            })
            ->count();
        $failed = DB::table('notification_outbox')
            ->where('status', 'failed')
            ->count();
        $sent = DB::table('notification_outbox')
            ->where('status', 'sent')
            ->count();

        $oldestDueAge = $oldestDue === null
            ? null
            : max(0, $now->getTimestamp() - Carbon::parse($oldestDue)->getTimestamp());

        $summary = [
            'checked_at_utc' => $now->copy()->utc()->toIso8601String(),
            'queue_connection' => $queueConnectionName,
            'queue_depth_by_queue' => $queueDepthByQueue,
            'failed_jobs_by_queue' => $failedJobsByQueue,
            'by_type_and_status' => $groups,
            'pending_due_count' => $pendingDue,
            'pending_scheduled_count' => $pendingScheduled,
            'processing_count' => $processing,
            'expired_claim_count' => $expiredClaims,
            'failed_count' => $failed,
            'sent_count' => $sent,
            'oldest_due_pending_age_seconds' => $oldestDueAge,
        ];

        if ($this->option('json')) {
            $this->line(json_encode($summary, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->table(
            ['Notification type', 'Status', 'Records'],
            array_map(
                static fn (array $group): array => [
                    $group['notification_type'],
                    $group['status'],
                    $group['record_count'],
                ],
                $groups,
            ),
        );
        $this->line(sprintf(
            'pending_due=%d pending_scheduled=%d processing=%d expired_claims=%d failed=%d sent=%d oldest_due_age_seconds=%s',
            $pendingDue,
            $pendingScheduled,
            $processing,
            $expiredClaims,
            $failed,
            $sent,
            $oldestDueAge === null ? 'n/a' : (string) $oldestDueAge,
        ));

        return self::SUCCESS;
    }
}
