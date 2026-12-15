<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneStalePushSubscriptions extends Command
{
    protected $signature = 'notifications:push-subscriptions-prune {--limit= : Maximum stale subscriptions to delete in this run.}';

    protected $description = 'Delete Push subscriptions that have not been seen for the approved inactivity window.';

    public function handle(): int
    {
        $limit = (int) ($this->option('limit') ?: config('notifications.push_subscription_cleanup_batch', 500));
        if ($limit < 1 || $limit > 5000) {
            $this->error('The Push subscription cleanup limit must be between 1 and 5000.');

            return self::INVALID;
        }

        $cutoff = now()->subDays(
            max(1, (int) config('notifications.push_subscription_stale_days', 90))
        );

        $ids = DB::table('user_push_subscriptions')
            ->whereNotNull('last_seen_at')
            ->where('last_seen_at', '<', $cutoff)
            ->orderBy('last_seen_at')
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $deleted = 0;
        if ($ids->isNotEmpty()) {
            $deleted = DB::table('user_push_subscriptions')
                ->whereIn('id', $ids)
                ->whereNotNull('last_seen_at')
                ->where('last_seen_at', '<', $cutoff)
                ->delete();
        }

        $this->info(sprintf('Deleted %d stale Push subscription(s).', $deleted));

        return self::SUCCESS;
    }
}
