<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class QueueWorkerStatus extends Command
{
    protected $signature = 'queue-workers:status {--json : Emit aggregate worker telemetry as JSON.}';

    protected $description = 'Report aggregate queue worker liveness and attempt telemetry without process or job identifiers.';

    public function handle(): int
    {
        $now = now();
        $staleCutoff = $now->copy()->subSeconds(
            max(1, (int) config('queue_telemetry.stale_after_seconds', 180))
        );
        $query = DB::table('queue_worker_heartbeats');

        $oldestLastSeen = (clone $query)->min('last_seen_at');
        $newestLastSeen = (clone $query)->max('last_seen_at');
        $queueMetrics = $this->queueAttemptSummaries($now);

        $summary = [
            'checked_at_utc' => $now->copy()->utc()->toIso8601String(),
            'heartbeat_interval_seconds' => (int) config('queue_telemetry.heartbeat_interval_seconds', 60),
            'retention_days' => (int) config('queue_telemetry.retention_days', 30),
            'stale_after_seconds' => (int) config('queue_telemetry.stale_after_seconds', 180),
            'worker_count' => (clone $query)->count(),
            'unclosed_instance_count' => (clone $query)->whereNull('stopped_at')->count(),
            'current_job_count' => (clone $query)->whereNotNull('current_job_started_at')->count(),
            'stale_unclosed_instance_count' => (clone $query)
                ->whereNull('stopped_at')
                ->where('last_seen_at', '<=', $staleCutoff)
                ->count(),
            'successful_attempt_count' => (int) (clone $query)->sum('successful_attempts'),
            'failed_attempt_count' => (int) (clone $query)->sum('failed_attempts'),
            'oldest_last_seen_age_seconds' => $oldestLastSeen === null
                ? null
                : max(0, $now->getTimestamp() - Carbon::parse($oldestLastSeen)->getTimestamp()),
            'newest_last_seen_age_seconds' => $newestLastSeen === null
                ? null
                : max(0, $now->getTimestamp() - Carbon::parse($newestLastSeen)->getTimestamp()),
            'attempt_metrics_window_days' => $queueMetrics['window_days'],
            'attempt_metrics_available_count' => $queueMetrics['available_count'],
            'attempt_metrics_sampled_count' => $queueMetrics['sampled_count'],
            'attempt_metrics_sample_limit' => $queueMetrics['sample_limit'],
            'attempt_metrics_sample_truncated' => $queueMetrics['truncated'],
            'attempt_metrics_by_queue' => $queueMetrics['by_queue'],
        ];

        if ($this->option('json')) {
            $this->line(json_encode($summary, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->table(
            ['Metric', 'Value'],
            array_map(
                static fn (string $key, mixed $value): array => [
                    $key,
                    $value === null
                        ? 'n/a'
                        : (is_array($value)
                            ? json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)
                            : (string) $value),
                ],
                array_keys($summary),
                array_values($summary),
            ),
        );

        return self::SUCCESS;
    }

    /**
     * P50/P95 use nearest-rank over the most recent bounded sample window.
     * Enqueue age is filtered to first attempts and includes scheduled delay;
     * execution duration includes first attempts and retries.
     *
     * @return array{
     *     window_days: int,
     *     available_count: int,
     *     sampled_count: int,
     *     sample_limit: int,
     *     truncated: bool,
     *     by_queue: array<string, array<string, int|null>>
     * }
     */
    private function queueAttemptSummaries(Carbon $now): array
    {
        $windowDays = max(1, min(30, (int) config('queue_telemetry.metrics_window_days', 7)));
        $sampleLimit = max(100, min(5000, (int) config('queue_telemetry.metrics_sample_limit', 1000)));
        $windowStart = $now->copy()->subDays($windowDays);

        $query = DB::table('queue_worker_attempt_metrics')
            ->where('created_at', '>=', $windowStart);
        $availableCount = (clone $query)->count();
        $samples = (clone $query)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($sampleLimit)
            ->get([
                'queue_name',
                'first_attempt',
                'enqueue_to_attempt_age_ms',
                'duration_ms',
                'successful',
            ]);

        $queues = [];
        foreach ($samples as $sample) {
            $queueName = trim((string) $sample->queue_name);
            if ($queueName === '') {
                $queueName = 'default';
            }

            $queues[$queueName] ??= [
                'attempt_count' => 0,
                'successful_attempt_count' => 0,
                'failed_attempt_count' => 0,
                'first_attempt_count' => 0,
                'first_attempt_enqueue_age_p50_ms' => null,
                'first_attempt_enqueue_age_p95_ms' => null,
                'first_attempt_enqueue_age_p99_ms' => null,
                'execution_duration_p50_ms' => null,
                'execution_duration_p95_ms' => null,
                'execution_duration_p99_ms' => null,
                '_enqueue_ages' => [],
                '_durations' => [],
            ];

            $queues[$queueName]['attempt_count']++;
            if (filter_var($sample->successful, FILTER_VALIDATE_BOOLEAN)) {
                $queues[$queueName]['successful_attempt_count']++;
            } else {
                $queues[$queueName]['failed_attempt_count']++;
            }

            if ($sample->duration_ms !== null) {
                $queues[$queueName]['_durations'][] = (int) $sample->duration_ms;
            }

            if (filter_var($sample->first_attempt, FILTER_VALIDATE_BOOLEAN)) {
                $queues[$queueName]['first_attempt_count']++;
                if ($sample->enqueue_to_attempt_age_ms !== null) {
                    $queues[$queueName]['_enqueue_ages'][] = (int) $sample->enqueue_to_attempt_age_ms;
                }
            }
        }

        ksort($queues);
        foreach ($queues as &$queue) {
            $queue['first_attempt_enqueue_age_p50_ms'] = $this->nearestRankPercentile($queue['_enqueue_ages'], 50);
            $queue['first_attempt_enqueue_age_p95_ms'] = $this->nearestRankPercentile($queue['_enqueue_ages'], 95);
            $queue['first_attempt_enqueue_age_p99_ms'] = $this->nearestRankPercentile($queue['_enqueue_ages'], 99);
            $queue['execution_duration_p50_ms'] = $this->nearestRankPercentile($queue['_durations'], 50);
            $queue['execution_duration_p95_ms'] = $this->nearestRankPercentile($queue['_durations'], 95);
            $queue['execution_duration_p99_ms'] = $this->nearestRankPercentile($queue['_durations'], 99);
            unset($queue['_enqueue_ages'], $queue['_durations']);
        }
        unset($queue);

        return [
            'window_days' => $windowDays,
            'available_count' => $availableCount,
            'sampled_count' => $samples->count(),
            'sample_limit' => $sampleLimit,
            'truncated' => $availableCount > $sampleLimit,
            'by_queue' => $queues,
        ];
    }

    /**
     * Nearest-rank percentile. Returns null when the sample set is empty.
     *
     * @param  array<int, int>  $values
     */
    private function nearestRankPercentile(array $values, int $percentile): ?int
    {
        if ($values === []) {
            return null;
        }

        sort($values, SORT_NUMERIC);
        $rank = max(1, (int) ceil(($percentile / 100) * count($values)));

        return $values[$rank - 1];
    }
}
