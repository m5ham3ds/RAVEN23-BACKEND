<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneQueueWorkerTelemetry extends Command
{
    protected $signature = 'queue-workers:prune {--limit= : Maximum worker and attempt records to delete in this run.}';

    protected $description = 'Prune expired queue worker and attempt telemetry after the approved retention horizon.';

    public function handle(): int
    {
        $limit = (int) ($this->option('limit') ?: config('queue_telemetry.cleanup_batch', 500));
        if ($limit < 1 || $limit > 5000) {
            $this->error('The worker telemetry cleanup limit must be between 1 and 5000.');

            return self::INVALID;
        }

        $cutoff = now()->subDays(max(1, (int) config('queue_telemetry.retention_days', 30)));
        $metricIds = DB::table('queue_worker_attempt_metrics')
            ->where('created_at', '<', $cutoff)
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $metricsDeleted = $metricIds->isEmpty()
            ? 0
            : DB::table('queue_worker_attempt_metrics')->whereIn('id', $metricIds)->delete();

        $ids = DB::table('queue_worker_heartbeats')
            ->where(static function ($query) use ($cutoff): void {
                $query->where('last_seen_at', '<', $cutoff)
                    ->orWhere('stopped_at', '<', $cutoff);
            })
            ->whereNotExists(static function ($query): void {
                $query->selectRaw('1')
                    ->from('queue_worker_attempt_metrics')
                    ->whereColumn('queue_worker_attempt_metrics.worker_id', 'queue_worker_heartbeats.worker_id');
            })
            ->orderBy('last_seen_at')
            ->limit($limit)
            ->pluck('worker_id');

        $workersDeleted = 0;
        if ($ids->isNotEmpty()) {
            $workersDeleted = DB::table('queue_worker_heartbeats')
                ->whereIn('worker_id', $ids)
                ->where(static function ($query) use ($cutoff): void {
                    $query->where('last_seen_at', '<', $cutoff)
                        ->orWhere('stopped_at', '<', $cutoff);
                })
                ->whereNotExists(static function ($query): void {
                    $query->selectRaw('1')
                        ->from('queue_worker_attempt_metrics')
                        ->whereColumn('queue_worker_attempt_metrics.worker_id', 'queue_worker_heartbeats.worker_id');
                })
                ->delete();
        }

        $this->info(sprintf(
            'Deleted %d expired queue worker attempt metric(s) and %d worker record(s).',
            $metricsDeleted,
            $workersDeleted,
        ));

        return self::SUCCESS;
    }
}
