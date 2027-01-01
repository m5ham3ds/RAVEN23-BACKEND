<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PrunePlaybackDiagnostics extends Command
{
    protected $signature = 'playback-diagnostics:prune';

    protected $description = 'Delete expired privacy-safe playback diagnostic samples.';

    public function handle(): int
    {
        $retentionDays = max(1, (int) config('playback_diagnostics.retention_days', 30));
        $cutoff = now('UTC')->subDays($retentionDays);
        $deleted = DB::table('playback_diagnostic_events')
            ->where('created_at', '<', $cutoff)
            ->delete();

        $this->info(sprintf('Pruned %d expired playback diagnostic records.', $deleted));
        Log::info('Playback diagnostics retention completed.', [
            'deleted_records' => $deleted,
            'retention_days' => $retentionDays,
        ]);

        return self::SUCCESS;
    }
}
