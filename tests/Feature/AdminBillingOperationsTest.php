<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Entitlements\SubscriptionEventLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AdminBillingOperationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'cache.default' => 'array',
            'queue.default' => 'sync',
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
    }

    private function user(string $email): User
    {
        return User::query()->forceCreate([
            'name' => 'Finance Test '.Str::lower(Str::random(5)),
            'email' => $email,
            'username' => 'finance_'.Str::lower(Str::random(12)),
            'password' => bcrypt('Strong-test-password-123!'),
            'provider' => 'email',
            'email_verified_at' => now(),
            'is_verified' => true,
            'is_account_verified' => true,
            'is_guest' => false,
            'profile_id' => 0,
        ]);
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

    private function wallet(User $user, string $currency, int $balance, int $spendable, bool $frozen = false, string $status = 'active'): string
    {
        $id = (string) Str::uuid();
        DB::table('user_wallets')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'currency' => $currency,
            'balance_cents' => $balance,
            'spendable_cents' => $spendable,
            'status' => $status,
            'frozen' => $frozen,
            'revision' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function transaction(string $walletId, string $type, string $source, int $amount, int $balanceAfter, string $reference): string
    {
        $id = (string) Str::uuid();
        DB::table('wallet_transactions')->insert([
            'id' => $id,
            'wallet_id' => $walletId,
            'type' => $type,
            'source' => $source,
            'amount_cents' => $amount,
            'balance_after_cents' => $balanceAfter,
            'reference' => $reference,
            'idempotency_key' => 'finance-test-'.Str::random(16),
            'payload_hash' => hash('sha256', $reference),
            'period_starts_at' => null,
            'period_ends_at' => null,
            'recorded_at' => now(),
        ]);

        return $id;
    }

    public function test_finance_read_uses_a_separate_permission_and_rejects_regular_user_tokens(): void
    {
        $dashboardToken = $this->adminToken(['dashboard.read']);
        $this->withToken($dashboardToken)
            ->getJson('/api/v1/admin/billing/overview')
            ->assertForbidden();

        $regularUser = $this->user('regular-finance-user@example.test');
        $regularToken = $regularUser->createToken('regular-user')->plainTextToken;
        $this->withToken($regularToken)
            ->getJson('/api/v1/admin/billing/overview')
            ->assertUnauthorized();

        $financeToken = $this->adminToken(['billing.read']);
        $this->withoutExceptionHandling();
        $this->withToken($financeToken)
            ->getJson('/api/v1/admin/billing/overview')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'data' => [
                    'generated_at',
                    'summary' => ['wallet_count', 'transaction_count', 'active_plus_entitlements'],
                    'currency_totals',
                    'transaction_totals',
                    'commerce' => ['purchases_enabled', 'topups_available', 'payment_settlement_available', 'coupon_redemption_available'],
                ],
            ]);
    }

    public function test_overview_aggregates_each_currency_separately_and_reports_unimplemented_commerce_honestly(): void
    {
        $user = $this->user('finance-owner@example.test');
        $usdWallet = $this->wallet($user, 'USD', 2500, 2000);
        $eurWallet = $this->wallet($this->user('finance-eur@example.test'), 'EUR', 8000, 0, true);
        $this->transaction($usdWallet, 'topup', 'internal', 3000, 3000, 'synthetic-usd-credit');
        $this->transaction($usdWallet, 'plus_period', 'internal', -500, 2500, 'synthetic-usd-debit');
        $this->transaction($eurWallet, 'topup', 'internal', 8000, 8000, 'synthetic-eur-credit');

        $now = now('UTC');
        DB::table('user_entitlements')->insert([
            [
                'user_id' => $user->id,
                'code' => 'ad_free',
                'starts_at' => $now->copy()->subDay(),
                'expires_at' => $now->copy()->addDays(7),
                'revoked_at' => null,
                'revision' => 2,
                'source' => 'payment',
                'source_reference' => 'synthetic-active',
                'last_event_occurred_at' => $now->copy()->subDay(),
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'user_id' => $user->id,
                'code' => 'ad_free_test_expired',
                'starts_at' => $now->copy()->subDays(5),
                'expires_at' => $now->copy()->subDay(),
                'revoked_at' => null,
                'revision' => 1,
                'source' => 'internal',
                'source_reference' => null,
                'last_event_occurred_at' => $now->copy()->subDays(5),
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
        app(SubscriptionEventLedger::class)->record(
            $user,
            'granted',
            'ad_free',
            'internal',
            'finance-event-0001',
            $now->copy()->subDay(),
            $now->copy()->subDay(),
            $now->copy()->addDays(7),
            'synthetic-support-ref',
        );

        $token = $this->adminToken(['billing.read']);
        $this->withoutExceptionHandling();
        $response = $this->withToken($token)
            ->getJson('/api/v1/admin/billing/overview')
            ->assertOk();

        $this->assertSame(2, $response->json('data.summary.wallet_count'));
        $this->assertSame(3, $response->json('data.summary.transaction_count'));
        $this->assertSame(1, $response->json('data.summary.frozen_wallets'));
        $currency = collect($response->json('data.currency_totals'))->keyBy('currency');
        $this->assertSame(2500, $currency['USD']['balance_cents']);
        $this->assertSame(8000, $currency['EUR']['balance_cents']);
        $this->assertSame(false, $response->json('data.commerce.topups_available'));
        $this->assertSame(false, $response->json('data.commerce.payment_settlement_available'));
        $this->assertSame(false, $response->json('data.commerce.coupon_redemption_available'));
    }

    public function test_wallet_and_transaction_lists_are_paginated_filtered_and_omit_ledger_secrets(): void
    {
        $user = $this->user('wallet-list@example.test');
        $wallet = $this->wallet($user, 'USD', 1450, 1200);
        $transactionId = $this->transaction($wallet, 'topup', 'payment', 1450, 1450, 'provider-reference-01');
        $this->transaction($wallet, 'plus_period', 'internal', -100, 1350, 'subscription-reference-01');

        $token = $this->adminToken(['billing.read']);
        $walletResponse = $this->withToken($token)
            ->getJson('/api/v1/admin/billing/wallets?q=wallet-list%40example.test&per_page=1')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.balance_cents', 1450);

        $transactionResponse = $this->withToken($token)
            ->getJson('/api/v1/admin/billing/transactions?type=topup')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $transactionId);

        $this->assertArrayNotHasKey('payload_hash', $transactionResponse->json('data.items.0'));
        $this->assertArrayNotHasKey('idempotency_key', $transactionResponse->json('data.items.0'));
        $this->assertSame('wallet-list@example.test', $walletResponse->json('data.items.0.user_email'));
    }

    public function test_plus_entitlements_and_append_only_event_history_are_separately_readable(): void
    {
        $user = $this->user('plus-history@example.test');
        $now = now('UTC');
        DB::table('user_entitlements')->insert([
            'user_id' => $user->id,
            'code' => 'ad_free',
            'starts_at' => $now->copy()->subDay(),
            'expires_at' => $now->copy()->addDays(14),
            'revoked_at' => null,
            'revision' => 4,
            'source' => 'coupon',
            'source_reference' => 'coupon-redemption-fixture',
            'last_event_occurred_at' => $now->copy()->subDay(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        app(SubscriptionEventLedger::class)->record(
            $user,
            'granted',
            'ad_free',
            'coupon',
            'finance-event-0002',
            $now->copy()->subDay(),
            $now->copy()->subDay(),
            $now->copy()->addDays(14),
            'synthetic-coupon-reference',
        );

        $token = $this->adminToken(['billing.read']);
        $entitlements = $this->withToken($token)
            ->getJson('/api/v1/admin/billing/entitlements?status=active')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.status', 'active')
            ->assertJsonPath('data.items.0.revision', 5);

        $events = $this->withToken($token)
            ->getJson('/api/v1/admin/billing/subscription-events')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.event_type', 'granted')
            ->assertJsonPath('data.items.0.projection_status', 'applied');

        $this->assertArrayNotHasKey('event_hash', $events->json('data.items.0'));
        $this->assertSame('plus-history@example.test', $entitlements->json('data.items.0.user_email'));
    }
}
