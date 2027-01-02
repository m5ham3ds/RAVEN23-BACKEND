<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

final class SupportTicketsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'cache.default' => 'array', 'queue.default' => 'sync']);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
    }

    private function user(string $email, bool $guest = false): User
    {
        return User::query()->forceCreate([
            'name' => 'Support Test User',
            'email' => $email,
            'username' => 'u_'.Str::lower(Str::random(10)),
            'password' => Hash::make('Strong-test-password-123!'),
            'provider' => 'email',
            'email_verified_at' => now(),
            'is_verified' => true,
            'is_account_verified' => true,
            'is_guest' => $guest,
            'profile_id' => 0,
        ]);
    }

    private function userToken(User $user): string
    {
        return $user->createToken('support-test')->plainTextToken;
    }

    private function adminToken(array $permissions): string
    {
        $user = $this->user('admin-'.Str::lower(Str::random(8)).'@example.test');
        $membershipId = DB::table('admin_memberships')->insertGetId([
            'user_id' => $user->id,
            'role' => 'administrator',
            'permissions' => json_encode($permissions, JSON_THROW_ON_ERROR),
            'status' => 'active',
            'mfa_enabled' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $token = bin2hex(random_bytes(32));
        DB::table('admin_sessions')->insert([
            'id' => (string) Str::uuid(),
            'membership_id' => $membershipId,
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addHour(),
            'last_used_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $token;
    }

    private function createTicket(string $token): string
    {
        return (string) $this->withToken($token)->postJson('/api/v1/support/tickets', [
            'category' => 'playback',
            'subject' => 'Playback stops unexpectedly',
            'message' => 'The video stops after playback starts.',
        ])->assertCreated()->json('data.id');
    }

    public function test_user_can_create_list_and_read_their_ticket_with_initial_message(): void
    {
        $user = $this->user('ticket-owner@example.test');
        $token = $this->userToken($user);
        $created = $this->withToken($token)->postJson('/api/v1/support/tickets', [
            'category' => 'playback',
            'subject' => 'Playback stops unexpectedly',
            'message' => 'The video stops after playback starts.',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.messages.0.sender_type', 'user')
            ->assertJsonPath('data.messages.0.body', 'The video stops after playback starts.');

        $ticketId = (string) $created->json('data.id');
        $this->assertDatabaseHas('support_tickets', ['id' => $ticketId, 'user_id' => $user->id, 'status' => 'open']);
        $this->withToken($token)->getJson('/api/v1/support/tickets')
            ->assertOk()->assertJsonPath('data.items.0.id', $ticketId);
        $this->withToken($token)->getJson('/api/v1/support/tickets/'.$ticketId)
            ->assertOk()->assertJsonPath('data.messages.0.sender_label', 'Support Test User');
    }

    public function test_users_cannot_read_or_enumerate_another_accounts_tickets(): void
    {
        $ownerToken = $this->userToken($this->user('first-owner@example.test'));
        $otherToken = $this->userToken($this->user('second-owner@example.test'));
        $ticketId = $this->createTicket($ownerToken);

        Auth::forgetGuards();
        $this->withToken($otherToken)->getJson('/api/v1/support/tickets')
            ->assertOk()->assertJsonPath('data.items', []);
        Auth::forgetGuards();
        $this->withToken($otherToken)->getJson('/api/v1/support/tickets/'.$ticketId)->assertNotFound();
        Auth::forgetGuards();
        $this->withToken($otherToken)->postJson('/api/v1/support/tickets/'.$ticketId.'/messages', [
            'message' => 'Attempted unauthorized reply.',
        ])->assertNotFound();
    }

    public function test_guest_accounts_cannot_create_or_read_support_tickets(): void
    {
        $token = $this->userToken($this->user('guest-support@example.test', true));
        $payload = [
            'category' => 'account',
            'subject' => 'Guest support request',
            'message' => 'This guest account should not open tickets.',
        ];
        $this->withToken($token)->postJson('/api/v1/support/tickets', $payload)->assertForbidden();
        $this->withToken($token)->getJson('/api/v1/support/tickets')->assertForbidden();
    }

    public function test_admin_read_reply_and_manage_permissions_are_independent_and_audited(): void
    {
        $customerToken = $this->userToken($this->user('customer-support@example.test'));
        $ticketId = $this->createTicket($customerToken);
        $reader = $this->adminToken(['support.tickets.read']);

        $this->withToken($reader)->getJson('/api/v1/admin/support/tickets')
            ->assertOk()->assertJsonPath('data.items.0.id', $ticketId)
            ->assertJsonPath('data.items.0.customer.email', 'customer-support@example.test');
        $this->withToken($reader)->getJson('/api/v1/admin/support/tickets/'.$ticketId)->assertOk();
        $this->withToken($reader)->postJson('/api/v1/admin/support/tickets/'.$ticketId.'/messages', [
            'message' => 'Read-only staff cannot reply.',
        ])->assertForbidden();
        $this->withToken($reader)->patchJson('/api/v1/admin/support/tickets/'.$ticketId.'/status', [
            'status' => 'in_progress',
        ])->assertForbidden();

        $replyOnly = $this->adminToken(['support.tickets.reply']);
        $this->withToken($replyOnly)->getJson('/api/v1/admin/support/tickets')->assertForbidden();
        $this->withToken($replyOnly)->postJson('/api/v1/admin/support/tickets/'.$ticketId.'/messages', [
            'message' => 'Our support team is looking into this report.',
        ])->assertOk()->assertJsonPath('data.status', 'waiting_user');

        $manager = $this->adminToken(['support.tickets.manage']);
        $this->withToken($manager)->patchJson('/api/v1/admin/support/tickets/'.$ticketId.'/status', [
            'status' => 'in_progress',
        ])->assertOk()->assertJsonPath('data.status', 'in_progress');

        $this->assertDatabaseHas('admin_audit_logs', ['event' => 'admin.support.ticket.replied']);
        $this->assertDatabaseHas('admin_audit_logs', ['event' => 'admin.support.ticket.status_changed']);
        $metadata = (string) DB::table('admin_audit_logs')
            ->where('event', 'admin.support.ticket.replied')->value('metadata');
        $this->assertStringNotContainsString('Our support team is looking into this report.', $metadata);
    }

    public function test_admin_reply_publishes_a_private_in_app_notice_for_only_the_ticket_owner(): void
    {
        $owner = $this->user('reply-alert-owner@example.test');
        $other = $this->user('reply-alert-other@example.test');
        $ownerToken = $this->userToken($owner);
        $otherToken = $this->userToken($other);
        $ticketId = $this->createTicket($ownerToken);
        $privateReply = 'Internal troubleshooting detail must remain in the private ticket thread.';
        $replyToken = $this->adminToken(['support.tickets.reply']);

        $this->withToken($replyToken)->postJson('/api/v1/admin/support/tickets/'.$ticketId.'/messages', [
            'message' => $privateReply,
        ])->assertOk()->assertJsonPath('data.status', 'waiting_user');

        $notice = DB::table('admin_announcements')
            ->where('user_id', $owner->id)
            ->where('category', 'info')
            ->where('status', 'published')
            ->first();

        $this->assertNotNull($notice);
        $this->assertStringContainsString('support request', strtolower((string) $notice->title));
        $this->assertStringContainsString('RV-', (string) $notice->body);
        $this->assertStringNotContainsString($privateReply, (string) $notice->body);
        $auditMetadata = (string) DB::table('admin_audit_logs')
            ->where('event', 'admin.support.ticket.replied')
            ->value('metadata');
        $this->assertStringNotContainsString($privateReply, $auditMetadata);
        $this->assertDatabaseHas('admin_announcements', [
            'id' => $notice->id,
            'user_id' => $owner->id,
            'status' => 'published',
            'category' => 'info',
        ]);

        Auth::forgetGuards();
        $this->withToken($ownerToken)->getJson('/api/v1/user/announcements')
            ->assertOk()
            ->assertJsonPath('data.items.0.id', $notice->id)
            ->assertJsonPath('data.items.0.read_at', null);

        Auth::forgetGuards();
        $this->withToken($otherToken)->getJson('/api/v1/user/announcements')
            ->assertOk()
            ->assertJsonPath('data.items', []);
    }

    public function test_admin_status_change_publishes_a_private_in_app_notice_for_only_the_ticket_owner(): void
    {
        $owner = $this->user('status-alert-owner@example.test');
        $other = $this->user('status-alert-other@example.test');
        $ownerToken = $this->userToken($owner);
        $otherToken = $this->userToken($other);
        $ticketId = $this->createTicket($ownerToken);
        $manager = $this->adminToken(['support.tickets.manage']);

        $this->withToken($manager)->patchJson('/api/v1/admin/support/tickets/'.$ticketId.'/status', [
            'status' => 'in_progress',
        ])->assertOk()->assertJsonPath('data.status', 'in_progress');

        $notice = DB::table('admin_announcements')
            ->where('user_id', $owner->id)
            ->where('category', 'info')
            ->where('status', 'published')
            ->first();

        $this->assertNotNull($notice);
        $this->assertStringContainsString('support request status changed', strtolower((string) $notice->title));
        $this->assertStringContainsString('RV-', (string) $notice->body);
        $this->assertStringContainsString('in progress', strtolower((string) $notice->body));
        $this->assertStringNotContainsString($owner->email, (string) $notice->body);
        $this->assertDatabaseHas('admin_announcements', [
            'id' => $notice->id,
            'user_id' => $owner->id,
            'created_by_membership_id' => DB::table('admin_memberships')
                ->where('role', 'administrator')
                ->where('status', 'active')
                ->value('id'),
            'status' => 'published',
            'category' => 'info',
        ]);

        Auth::forgetGuards();
        $this->withToken($ownerToken)->getJson('/api/v1/user/announcements')
            ->assertOk()
            ->assertJsonPath('data.items.0.id', $notice->id)
            ->assertJsonPath('data.items.0.read_at', null);

        Auth::forgetGuards();
        $this->withToken($otherToken)->getJson('/api/v1/user/announcements')
            ->assertOk()
            ->assertJsonPath('data.items', []);

        $noticeCount = DB::table('admin_announcements')->where('user_id', $owner->id)->count();
        $this->withToken($manager)->patchJson('/api/v1/admin/support/tickets/'.$ticketId.'/status', [
            'status' => 'in_progress',
        ])->assertUnprocessable()->assertJsonPath('code', 'support_ticket_invalid_transition');
        $this->assertSame(
            $noticeCount,
            DB::table('admin_announcements')->where('user_id', $owner->id)->count(),
        );
    }

    public function test_admin_reply_and_user_reply_drive_waiting_user_and_in_progress_states(): void
    {
        $owner = $this->user('reply-owner@example.test');
        $userToken = $this->userToken($owner);
        $ticketId = $this->createTicket($userToken);
        $replyToken = $this->adminToken(['support.tickets.reply']);

        $this->withToken($replyToken)->postJson('/api/v1/admin/support/tickets/'.$ticketId.'/messages', [
            'message' => 'Please provide one more detail about the playback issue.',
        ])->assertOk()->assertJsonPath('data.status', 'waiting_user');
        $this->withToken($userToken)->postJson('/api/v1/support/tickets/'.$ticketId.'/messages', [
            'message' => 'The issue happens on Wi-Fi after several minutes.',
        ])->assertOk()->assertJsonPath('data.status', 'in_progress');

        $manager = $this->adminToken(['support.tickets.manage']);
        $this->withToken($manager)->patchJson('/api/v1/admin/support/tickets/'.$ticketId.'/status', [
            'status' => 'closed',
        ])->assertOk()->assertJsonPath('data.status', 'closed');
        $ownerNoticeCount = DB::table('admin_announcements')->where('user_id', $owner->id)->count();
        $this->withToken($replyToken)->postJson('/api/v1/admin/support/tickets/'.$ticketId.'/messages', [
            'message' => 'A closed ticket cannot publish a new support notice.',
        ])->assertStatus(409)->assertJsonPath('code', 'support_ticket_not_replyable');
        $this->assertSame(
            $ownerNoticeCount,
            DB::table('admin_announcements')->where('user_id', $owner->id)->count(),
        );
        $this->withToken($userToken)->postJson('/api/v1/support/tickets/'.$ticketId.'/messages', [
            'message' => 'This reply must be rejected after closure.',
        ])->assertStatus(409)->assertJsonPath('code', 'support_ticket_not_replyable');
        $this->withToken($manager)->patchJson('/api/v1/admin/support/tickets/'.$ticketId.'/status', [
            'status' => 'in_progress',
        ])->assertUnprocessable()->assertJsonPath('code', 'support_ticket_invalid_transition');
    }

    public function test_normal_sanctum_user_token_never_authorizes_admin_ticket_endpoints(): void
    {
        $token = $this->userToken($this->user('ordinary-account@example.test'));
        $this->withToken($token)->getJson('/api/v1/admin/support/tickets')->assertUnauthorized();
    }

    public function test_plain_text_request_size_and_category_limits_are_enforced(): void
    {
        $token = $this->userToken($this->user('validation-support@example.test'));
        $this->withToken($token)->postJson('/api/v1/support/tickets', [
            'category' => 'unknown',
            'subject' => 'Unsupported category',
            'message' => 'This category should be rejected.',
        ])->assertUnprocessable();
        $this->withToken($token)->postJson('/api/v1/support/tickets', [
            'category' => 'other',
            'subject' => 'HTML is not accepted',
            'message' => '<script>alert(1)</script>',
        ])->assertUnprocessable();
        $this->withToken($token)->postJson('/api/v1/support/tickets', [
            'category' => 'other',
            'subject' => 'Oversized request body',
            'message' => str_repeat('A', 9000),
        ])->assertStatus(413)->assertJsonPath('code', 'support_ticket_payload_too_large');
    }

    public function test_user_ticket_list_is_paginated_and_creation_rate_limit_is_enforced(): void
    {
        config(['support_tickets.create_limit_per_minute' => 2]);
        $token = $this->userToken($this->user('pagination-support@example.test'));

        for ($index = 1; $index <= 2; $index++) {
            Auth::forgetGuards();
            $this->withToken($token)->postJson('/api/v1/support/tickets', [
                'category' => 'other',
                'subject' => 'Pagination ticket '.$index,
                'message' => 'Please help with the request number '.$index.'.',
            ])->assertCreated();
        }

        Auth::forgetGuards();
        $firstPage = $this->withToken($token)
            ->getJson('/api/v1/support/tickets?per_page=1&page=1')
            ->assertOk()
            ->assertJsonPath('data.pagination.current_page', 1)
            ->assertJsonPath('data.pagination.per_page', 1)
            ->assertJsonPath('data.pagination.total', 2)
            ->assertJsonPath('data.pagination.last_page', 2);
        $this->assertCount(1, $firstPage->json('data.items'));

        Auth::forgetGuards();
        $secondPage = $this->withToken($token)
            ->getJson('/api/v1/support/tickets?per_page=1&page=2')
            ->assertOk()
            ->assertJsonPath('data.pagination.current_page', 2);
        $this->assertCount(1, $secondPage->json('data.items'));

        Auth::forgetGuards();
        $this->withToken($token)->postJson('/api/v1/support/tickets', [
            'category' => 'other',
            'subject' => 'Rate limited ticket',
            'message' => 'This request should hit the user creation limit.',
        ])->assertStatus(429);
    }

    public function test_user_ticket_message_history_is_paginated_and_reply_rate_limit_is_enforced(): void
    {
        config([
            'support_tickets.reply_limit_per_minute' => 2,
            'support_tickets.message_page_size' => 2,
        ]);
        $user = $this->user('message-pagination@example.test');
        $token = $this->userToken($user);
        $ticketId = $this->createTicket($token);

        for ($index = 1; $index <= 3; $index++) {
            DB::table('support_ticket_messages')->insert([
                'id' => (string) Str::uuid(),
                'ticket_id' => $ticketId,
                'sender_type' => 'user',
                'sender_user_id' => $user->id,
                'sender_admin_membership_id' => null,
                'body' => 'Historical pagination fixture '.$index.'.',
                'created_at' => now()->addSeconds($index),
                'updated_at' => now()->addSeconds($index),
            ]);
        }

        Auth::forgetGuards();
        $page = $this->withToken($token)
            ->getJson('/api/v1/support/tickets/'.$ticketId.'?message_page=2')
            ->assertOk()
            ->assertJsonPath('data.messages_pagination.current_page', 2)
            ->assertJsonPath('data.messages_pagination.per_page', 2)
            ->assertJsonPath('data.messages_pagination.total', 4);
        $this->assertCount(2, $page->json('data.messages'));

        for ($index = 1; $index <= 2; $index++) {
            Auth::forgetGuards();
            $this->withToken($token)->postJson('/api/v1/support/tickets/'.$ticketId.'/messages', [
                'message' => 'Follow-up message number '.$index.'.',
            ])->assertOk();
        }

        Auth::forgetGuards();
        $this->withToken($token)->postJson('/api/v1/support/tickets/'.$ticketId.'/messages', [
            'message' => 'This follow-up should hit the user reply limit.',
        ])->assertStatus(429);
    }
}
