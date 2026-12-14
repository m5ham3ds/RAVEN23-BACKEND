<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PruneExpiredRecentlyWatchedSnapshots extends Command
{
    protected $signature = 'sync:prune-recent-snapshots {--limit=1000}';

    protected $description = 'Delete expired materialized RecentlyWatched snapshots in a bounded batch';

    public function handle(): int
    {
        if (Schema::hasTable('user_recent_media_sync_snapshots') === false) {
            $this->info('Snapshot storage is not installed; nothing to prune.');
            return self::SUCCESS;
        }

        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if (is_int($limit) === false || $limit < 1 || $limit > 10000) {
            $this->error('The cleanup limit must be between 1 and 10000.');
            return self::FAILURE;
        }

        $ids = DB::table('user_recent_media_sync_snapshots')->where('expires_at', '<=', now())
            ->orderBy('expires_at')->limit($limit)->pluck('id')->all();
        if ($ids === []) {
            $this->info('No expired RecentlyWatched snapshots were found.');
            return self::SUCCESS;
        }

        $deleted = DB::table('user_recent_media_sync_snapshots')->whereIn('id', $ids)->delete();
        $this->info(sprintf('Deleted %d expired RecentlyWatched snapshot sessions.', $deleted));
        return self::SUCCESS;
    }
}
