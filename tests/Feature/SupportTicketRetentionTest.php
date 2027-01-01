<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

final class SupportTicketRetentionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'cache.default' => 'array',
            'queue.default' => 'sync',
            'support_tickets.retention_days' => 180,
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
    }

    private function user(): User
    {
        return User::query()->forceCreate([
            'name' => 'Retention Test',
            'email' => 'retention@example.test',
            'username' => 'retention_'.Str::lower(Str::random(8)),
            'password' => Hash::make('Strong-test-password-123!'),
            'provider' => 'email',
            'email_verified_at' => now(),
            'is_verified' => true,
            'is_account_verified' => true,
            'is_guest' => false,
            'profile_id' => 0,
        ]);
    }

    private function ticket(User $user, string $status, Carbon $date, string $label): string
    {
        $id = (string) Str::uuid();
        DB::table('support_tickets')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'category' => 'other',
            'subject' => $label,
            'status' => $status,
            'last_message_at' => $date,
            'closed_at' => $date,
            'created_at' => $date,
            'updated_at' => $date,
        ]);
        DB::table('support_ticket_messages')->insert([
            'id' => (string) Str::uuid(),
            'ticket_id' => $id,
            'sender_type' => 'user',
            'sender_user_id' => $user->id,
            'sender_admin_membership_id' => null,
            'body' => 'Retention fixture.',
            'created_at' => $date,
            'updated_at' => $date,
        ]);

        return $id;
    }

    public function test_prune_removes_only_resolved_or_closed_tickets_past_retention_and_logs_safe_counts(): void
    {
        $previous = Carbon::getTestNow();
        $now = Carbon::parse('2027-01-02 04:30:00', 'UTC');
        Carbon::setTestNow($now);

        try {
            $user = $this->user();
            $oldResolved = $this->ticket($user, 'resolved', $now->copy()->subDays(181), 'Old resolved');
            $oldClosed = $this->ticket($user, 'closed', $now->copy()->subDays(181), 'Old closed');
            $recentResolved = $this->ticket($user, 'resolved', $now->copy()->subDays(179), 'Recent resolved');
            $open = $this->ticket($user, 'open', $now->copy()->subDays(300), 'Old open');
            DB::table('support_tickets')->where('id', $open)->update(['closed_at' => null]);

            Log::spy();
            $this->artisan('support-tickets:prune')->assertExitCode(0);
            $this->assertDatabaseMissing('support_tickets', ['id' => $oldResolved]);
            $this->assertDatabaseMissing('support_tickets', ['id' => $oldClosed]);
            $this->assertDatabaseHas('support_tickets', ['id' => $recentResolved]);
            $this->assertDatabaseHas('support_tickets', ['id' => $open]);
            $this->assertDatabaseCount('support_ticket_messages', 2);
            Log::shouldHaveReceived('info')->once()->with('Support ticket retention completed.', [
                'deleted_tickets' => 2,
                'retention_days' => 180,
            ]);
        } finally {
            Carbon::setTestNow($previous);
        }
    }

    public function test_retention_is_scheduled_once_daily_at_0430_utc_and_is_testable_without_waiting(): void
    {
        $events = app(Schedule::class)->events();
        $matches = array_values(array_filter(
            $events,
            static fn ($event): bool => str_contains((string) $event->command, 'support-tickets:prune'),
        ));
        $this->assertCount(1, $matches);
        $this->assertSame('30 4 * * *', $matches[0]->expression);
        $this->assertSame('UTC', $matches[0]->timezone);

        $previous = Carbon::getTestNow();
        try {
            Carbon::setTestNow(Carbon::parse('2027-01-02 04:30:00', 'UTC'));
            $this->assertTrue($matches[0]->isDue(app()));
        } finally {
            Carbon::setTestNow($previous);
        }
    }
}
