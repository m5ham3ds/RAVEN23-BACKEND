<?php

namespace App\Services;

use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\WorkerStopReason;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class QueueWorkerTelemetry
{
    private ?string $workerId = null;

    private int $lastHeartbeatTimestamp = 0;

    private string $startedAt = '';

    private string $displayName = 'default';

    private string $connectionName = '';

    /** @var array<int, string> */
    private array $queues = [];

    /**
     * In-flight metadata only. No job ID, class, command, raw payload or exception
     * detail is retained between lifecycle events.
     *
     * @var array{
     *     connection_name: string,
     *     queue_name: string,
     *     attempt_number: int,
     *     enqueued_at: ?Carbon,
     *     enqueue_to_attempt_age_ms: ?int,
     *     started_at: Carbon
     * }|null
     */
    private ?array $currentAttemptContext = null;

    public function onWorkerStarting(WorkerStarting $event): void
    {
        $now = now();
        $this->workerId = (string) Str::uuid();
        $this->lastHeartbeatTimestamp = $now->getTimestamp();
        $this->startedAt = $now->toDateTimeString();
        $this->displayName = Str::limit(trim((string) ($event->workerOptions->name ?? 'default')), 120, '');
        $this->connectionName = Str::limit(trim((string) $event->connectionName), 64, '');
        $this->queues = array_values(array_unique(array_filter(array_map(
            static fn (string $queue): string => trim($queue),
            explode(',', (string) $event->queue),
        ), static fn (string $queue): bool => $queue !== '')));

        $this->safely('worker_start', function () use ($now): void {
            DB::table('queue_worker_heartbeats')->insert([
                'worker_id' => $this->workerId,
                'display_name' => $this->displayName,
                'connection_name' => $this->connectionName,
                'queues' => json_encode($this->queues, JSON_THROW_ON_ERROR),
                'started_at' => $this->startedAt,
                'last_seen_at' => $now,
                'stopped_at' => null,
                'exit_status' => null,
                'stop_reason_code' => null,
                'current_job_started_at' => null,
                'last_attempt_duration_ms' => null,
                'successful_attempts' => 0,
                'failed_attempts' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });
    }

    public function onLooping(Looping $event): void
    {
        if ($this->workerId === null) {
            return;
        }

        $now = now();
        $interval = max(1, (int) config('queue_telemetry.heartbeat_interval_seconds', 60));
        if (($now->getTimestamp() - $this->lastHeartbeatTimestamp) < $interval) {
            return;
        }

        if ($this->writeLastSeen($now)) {
            $this->lastHeartbeatTimestamp = $now->getTimestamp();
        }
    }

    public function onJobProcessing(JobProcessing $event): void
    {
        if ($this->workerId === null) {
            return;
        }

        $now = now();
        $this->currentAttemptContext = $this->captureAttemptContext($event, $now);

        if ($this->write([
            'last_seen_at' => $now,
            'current_job_started_at' => $now,
            'updated_at' => $now,
        ])) {
            $this->lastHeartbeatTimestamp = $now->getTimestamp();
        }
    }

    public function onJobAttempted(JobAttempted $event): void
    {
        if ($this->workerId === null) {
            return;
        }

        $now = now();
        $successful = $event->successful();
        $counter = $successful ? 'successful_attempts' : 'failed_attempts';
        $duration = $this->durationMilliseconds($event->duration);
        $context = $this->currentAttemptContext;
        $this->currentAttemptContext = null;

        if ($context !== null) {
            $this->safely('job_attempt_metric', function () use (
                $context,
                $duration,
                $successful,
                $now,
            ): void {
                DB::table('queue_worker_attempt_metrics')->insert([
                    'worker_id' => $this->workerId,
                    'connection_name' => $context['connection_name'],
                    'queue_name' => $context['queue_name'],
                    'attempt_number' => $context['attempt_number'],
                    'first_attempt' => $context['attempt_number'] === 1,
                    'enqueued_at' => $context['enqueued_at'],
                    'enqueue_to_attempt_age_ms' => $context['enqueue_to_attempt_age_ms'],
                    'started_at' => $context['started_at'],
                    'duration_ms' => $duration,
                    'successful' => $successful,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            });
        }

        if ($this->safely('job_attempt', function () use ($counter, $duration, $now): void {
            DB::table('queue_worker_heartbeats')
                ->where('worker_id', $this->workerId)
                ->increment($counter, 1, [
                    'last_seen_at' => $now,
                    'current_job_started_at' => null,
                    'last_attempt_duration_ms' => $duration,
                    'updated_at' => $now,
                ]);
        })) {
            $this->lastHeartbeatTimestamp = $now->getTimestamp();
        }
    }

    public function onWorkerStopping(WorkerStopping $event): void
    {
        if ($this->workerId === null) {
            return;
        }

        $now = now();
        $reason = $event->reason instanceof WorkerStopReason
            ? $event->reason->value
            : null;
        $this->currentAttemptContext = null;

        $this->write([
            'last_seen_at' => $now,
            'stopped_at' => $now,
            'exit_status' => (int) $event->status,
            'stop_reason_code' => $reason,
            'current_job_started_at' => null,
            'updated_at' => $now,
        ]);
    }

    /**
     * The createdAt age includes scheduled delay and may include retry/backoff
     * age. It is not a pure ready-queue wait measurement.
     *
     * @return array{
     *     connection_name: string,
     *     queue_name: string,
     *     attempt_number: int,
     *     enqueued_at: ?Carbon,
     *     enqueue_to_attempt_age_ms: ?int,
     *     started_at: Carbon
     * }
     */
    private function captureAttemptContext(JobProcessing $event, Carbon $now): array
    {
        $context = [
            'connection_name' => Str::limit(trim((string) $event->connectionName), 64, ''),
            'queue_name' => 'default',
            'attempt_number' => 1,
            'enqueued_at' => null,
            'enqueue_to_attempt_age_ms' => null,
            'started_at' => $now->copy(),
        ];

        try {
            $queueName = trim((string) $event->job->getQueue());
            if ($queueName !== '') {
                $context['queue_name'] = Str::limit($queueName, 120, '');
            }

            $context['attempt_number'] = min(65535, max(1, (int) $event->job->attempts()));

            $payload = $event->job->payload();
            $createdAt = is_array($payload) ? ($payload['createdAt'] ?? null) : null;
            if (
                $context['attempt_number'] === 1
                && is_numeric($createdAt)
                && (int) $createdAt > 0
            ) {
                $createdAtTimestamp = (int) $createdAt;
                $context['enqueued_at'] = Carbon::createFromTimestamp($createdAtTimestamp)->utc();
                // First-attempt age uses second-resolution createdAt and includes intentional delay.
                $context['enqueue_to_attempt_age_ms'] = max(
                    0,
                    $now->getTimestamp() - $createdAtTimestamp,
                ) * 1000;
            }
        } catch (Throwable) {
            // Optional job metadata must never interrupt queue execution.
        }

        return $context;
    }

    private function durationMilliseconds(int|float|null $duration): ?int
    {
        return $duration === null
            ? null
            : min(4294967295, max(0, (int) round((float) $duration)));
    }

    private function writeLastSeen(Carbon $now): bool
    {
        return $this->write([
            'last_seen_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function write(array $attributes): bool
    {
        if ($this->workerId === null) {
            return false;
        }

        return $this->safely('worker_heartbeat', function () use ($attributes): void {
            DB::table('queue_worker_heartbeats')
                ->where('worker_id', $this->workerId)
                ->update($attributes);
        });
    }

    private function safely(string $event, callable $callback): bool
    {
        try {
            $callback();

            return true;
        } catch (Throwable $exception) {
            try {
                Log::warning('RAVEN23 queue worker telemetry write failed', [
                    'event' => $event,
                    'exception_type' => get_class($exception),
                ]);
            } catch (Throwable) {
                // A broken telemetry/logging path must never interrupt a job.
            }

            return false;
        }
    }
}
