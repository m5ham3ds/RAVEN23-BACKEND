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

    public function test_admin_reply_and_user_reply_drive_waiting_user_and_in_progress_states(): void
    {
        $userToken = $this->userToken($this->user('reply-owner@example.test'));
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
}
