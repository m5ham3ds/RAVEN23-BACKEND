<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PruneSupportTickets extends Command
{
    protected $signature = 'support-tickets:prune';

    protected $description = 'Delete resolved support tickets after the configured retention period.';

    public function handle(): int
    {
        $retentionDays = max(30, min(3650, (int) config('support_tickets.retention_days', 180)));
        $cutoff = now('UTC')->subDays($retentionDays);
        $deleted = DB::table('support_tickets')
            ->whereIn('status', ['resolved', 'closed'])
            ->whereNotNull('closed_at')
            ->where('closed_at', '<', $cutoff)
            ->delete();

        Log::info('Support ticket retention completed.', [
            'deleted_tickets' => $deleted,
            'retention_days' => $retentionDays,
        ]);
        $this->info("Pruned {$deleted} resolved or closed support tickets beyond {$retentionDays} days.");

        return self::SUCCESS;
    }
}
