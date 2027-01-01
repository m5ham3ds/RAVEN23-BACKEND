<?php

use App\Models\User;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

Artisan::command('raven23:admin:bootstrap-owner {email}', function (): int {
    $email = Str::lower(trim((string) $this->argument('email')));
    $user = User::query()->where('email', $email)->first();

    if (! $user || $user->is_guest || ($user->email_verified_at === null && ! $user->is_verified)) {
        $this->error('The specified email must belong to an existing, verified, non-guest RAVEN23 account.');

        return self::FAILURE;
    }

    $outcome = DB::transaction(function () use ($user): string {
        $registry = DB::table('admin_owner_registry')->where('id', 1)->lockForUpdate()->first();
        if (! $registry) {
            return 'registry_missing';
        }
        if ($registry->user_id !== null && (int) $registry->user_id !== (int) $user->getKey()) {
            return 'owner_exists';
        }
        $otherOwner = DB::table('admin_memberships')
            ->where('role', 'owner')
            ->where('status', 'active')
            ->where('user_id', '<>', $user->getKey())
            ->exists();
        if ($otherOwner) {
            return 'owner_exists';
        }
        if ((int) ($registry->user_id ?? 0) === (int) $user->getKey()) {
            return 'already_owner';
        }

        $existing = DB::table('admin_memberships')->where('user_id', $user->getKey())->lockForUpdate()->first();
        $now = now();
        $values = [
            'role' => 'owner',
            'permissions' => json_encode([], JSON_THROW_ON_ERROR),
            'status' => 'active',
            'mfa_secret' => null,
            'mfa_enabled' => false,
            'mfa_confirmed_at' => null,
            'created_by_user_id' => null,
            'updated_at' => $now,
        ];
        if ($existing) {
            DB::table('admin_memberships')->where('id', $existing->id)->update($values);
            $membershipId = (int) $existing->id;
        } else {
            $membershipId = (int) DB::table('admin_memberships')->insertGetId([
                'user_id' => $user->getKey(),
                ...$values,
                'created_at' => $now,
            ]);
        }

        DB::table('admin_owner_registry')->where('id', 1)->update([
            'user_id' => $user->getKey(),
            'updated_at' => $now,
        ]);
        DB::table('admin_sessions')->where('membership_id', $membershipId)->whereNull('revoked_at')
            ->update(['revoked_at' => $now, 'updated_at' => $now]);
        DB::table('admin_login_challenges')->where('membership_id', $membershipId)->whereNull('consumed_at')
            ->update(['consumed_at' => $now, 'updated_at' => $now]);
        DB::table('admin_audit_logs')->insert([
            'id' => (string) Str::uuid(),
            'actor_membership_id' => null,
            'event' => 'admin.owner.bootstrapped',
            'subject_membership_id' => $membershipId,
            'metadata' => json_encode(['method' => 'server_cli'], JSON_THROW_ON_ERROR),
            'ip_fingerprint' => null,
            'created_at' => $now,
        ]);

        return 'created';
    });

    if ($outcome === 'owner_exists' || $outcome === 'registry_missing') {
        $this->error($outcome === 'registry_missing'
            ? 'Admin access migration has not been applied.'
            : 'A different active owner already exists. Bootstrap did not change it.');

        return self::FAILURE;
    }

    $this->info($outcome === 'already_owner'
        ? 'This existing RAVEN23 account is already the active owner.'
        : 'Owner access is assigned to the existing RAVEN23 account.');
    $this->comment('No password or session was created. Enroll an authenticator during first ADMIN sign-in.');

    return self::SUCCESS;
})->purpose('Grant first owner access to an existing verified RAVEN23 user from the server CLI only.');

Artisan::command('inspire', function (): void {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('notifications:outbox-dispatch')
    ->cron('0 */2 * * *')
    ->withoutOverlapping(5);

if ((bool) config('filesystems.private_media_orphan_cleanup_enabled', false)) {
    Schedule::command('media:cleanup-orphans --apply')
        ->dailyAt('04:00')
        ->withoutOverlapping();
}

Schedule::command('sync:prune-recent-snapshots')
    ->cron('0 */2 * * *')
    ->withoutOverlapping(5);

Schedule::command('notifications:outbox-prune')
    ->dailyAt('04:00')
    ->withoutOverlapping();

Schedule::command('notifications:push-subscriptions-prune')
    ->dailyAt('04:00')
    ->withoutOverlapping();

Schedule::command('queue-workers:prune')
    ->dailyAt('04:00')
    ->withoutOverlapping();

Schedule::command('playback-diagnostics:prune')
    ->dailyAt('04:20')
    ->timezone('UTC')
    ->withoutOverlapping();

Schedule::command('support-tickets:prune')
    ->dailyAt('04:30')
    ->timezone('UTC')
    ->withoutOverlapping();
