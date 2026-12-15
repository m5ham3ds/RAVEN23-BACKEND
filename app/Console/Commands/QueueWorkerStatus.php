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
        ];

        if ($this->option('json')) {
            $this->line(json_encode($summary, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->table(
            ['Metric', 'Value'],
            array_map(
                static fn (string $key, mixed $value): array => [$key, $value === null ? 'n/a' : (string) $value],
                array_keys($summary),
                array_values($summary),
            ),
        );

        return self::SUCCESS;
    }
}
