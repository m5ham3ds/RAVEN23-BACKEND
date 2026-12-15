<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneQueueWorkerTelemetry extends Command
{
    protected $signature = 'queue-workers:prune {--limit= : Maximum worker records to delete in this run.}';

    protected $description = 'Prune stopped and unclosed queue worker records after the approved retention horizon.';

    public function handle(): int
    {
        $limit = (int) ($this->option('limit') ?: config('queue_telemetry.cleanup_batch', 500));
        if ($limit < 1 || $limit > 5000) {
            $this->error('The worker telemetry cleanup limit must be between 1 and 5000.');

            return self::INVALID;
        }

        $cutoff = now()->subDays(max(1, (int) config('queue_telemetry.retention_days', 30)));
        $ids = DB::table('queue_worker_heartbeats')
            ->where(static function ($query) use ($cutoff): void {
                $query->where('last_seen_at', '<', $cutoff)
                    ->orWhere('stopped_at', '<', $cutoff);
            })
            ->orderBy('last_seen_at')
            ->limit($limit)
            ->pluck('worker_id');

        $deleted = 0;
        if ($ids->isNotEmpty()) {
            $deleted = DB::table('queue_worker_heartbeats')
                ->whereIn('worker_id', $ids)
                ->where(static function ($query) use ($cutoff): void {
                    $query->where('last_seen_at', '<', $cutoff)
                        ->orWhere('stopped_at', '<', $cutoff);
                })
                ->delete();
        }

        $this->info(sprintf('Deleted %d expired queue worker telemetry record(s).', $deleted));

        return self::SUCCESS;
    }
}
