<?php

namespace App\Http\Controllers\Api;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminBillingController
{
    private const MAX_PER_PAGE = 100;

    public function overview(): JsonResponse
    {
        $now = now('UTC');

        $wallets = DB::table('user_wallets')
            ->selectRaw('currency, COUNT(*) AS wallet_count, COALESCE(SUM(balance_cents), 0) AS balance_cents, COALESCE(SUM(spendable_cents), 0) AS spendable_cents')
            ->groupBy('currency')
            ->orderBy('currency')
            ->get()
            ->map(static fn (object $row): array => [
                'currency' => (string) $row->currency,
                'wallet_count' => (int) $row->wallet_count,
                'balance_cents' => (int) $row->balance_cents,
                'spendable_cents' => (int) $row->spendable_cents,
            ])
            ->values();

        $walletSummary = DB::table('user_wallets')
            ->selectRaw('COUNT(*) AS total, SUM(CASE WHEN frozen = true THEN 1 ELSE 0 END) AS frozen, SUM(CASE WHEN status <> ? THEN 1 ELSE 0 END) AS inactive', ['active'])
            ->first();

        $transactions = DB::table('wallet_transactions as transaction')
            ->join('user_wallets as wallet', 'wallet.id', '=', 'transaction.wallet_id')
            ->selectRaw('wallet.currency, COUNT(*) AS transaction_count, COALESCE(SUM(CASE WHEN "transaction".amount_cents > 0 THEN "transaction".amount_cents ELSE 0 END), 0) AS credited_cents, COALESCE(SUM(CASE WHEN "transaction".amount_cents < 0 THEN -"transaction".amount_cents ELSE 0 END), 0) AS debited_cents')
            ->groupBy('wallet.currency')
            ->orderBy('wallet.currency')
            ->get()
            ->map(static fn (object $row): array => [
                'currency' => (string) $row->currency,
                'transaction_count' => (int) $row->transaction_count,
                'credited_cents' => (int) $row->credited_cents,
                'debited_cents' => (int) $row->debited_cents,
            ])
            ->values();

        $entitlements = DB::table('user_entitlements')
            ->where('code', 'ad_free')
            ->selectRaw(
                'COUNT(*) AS total, '
                .'SUM(CASE WHEN revoked_at IS NOT NULL THEN 1 ELSE 0 END) AS revoked, '
                .'SUM(CASE WHEN revoked_at IS NULL AND starts_at > ? THEN 1 ELSE 0 END) AS scheduled, '
                .'SUM(CASE WHEN revoked_at IS NULL AND starts_at <= ? AND expires_at IS NOT NULL AND expires_at <= ? THEN 1 ELSE 0 END) AS expired, '
                .'SUM(CASE WHEN revoked_at IS NULL AND starts_at <= ? AND (expires_at IS NULL OR expires_at > ?) THEN 1 ELSE 0 END) AS active',
                [$now, $now, $now, $now, $now],
            )
            ->first();

        return response()->json([
            'success' => true,
            'data' => [
                'generated_at' => $now->toIso8601String(),
                'currency_totals' => $wallets,
                'transaction_totals' => $transactions,
                'summary' => [
                    'wallet_count' => (int) ($walletSummary->total ?? 0),
                    'frozen_wallets' => (int) ($walletSummary->frozen ?? 0),
                    'inactive_wallets' => (int) ($walletSummary->inactive ?? 0),
                    'transaction_count' => (int) DB::table('wallet_transactions')->count(),
                    'active_plus_entitlements' => (int) ($entitlements->active ?? 0),
                    'scheduled_plus_entitlements' => (int) ($entitlements->scheduled ?? 0),
                    'expired_plus_entitlements' => (int) ($entitlements->expired ?? 0),
                    'revoked_plus_entitlements' => (int) ($entitlements->revoked ?? 0),
                    'plus_entitlements_total' => (int) ($entitlements->total ?? 0),
                    'subscription_event_count' => (int) DB::table('subscription_events')->count(),
                ],
                'commerce' => [
                    'purchases_enabled' => (bool) config('billing.purchases_enabled', false),
                    'topups_available' => false,
                    'payment_settlement_available' => false,
                    'coupon_redemption_available' => false,
                    'automatic_wallet_renewal_available' => false,
                    'note' => 'Top-up, payment settlement, coupon redemption and automatic renewal are not implemented in the current backend contract.',
                ],
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function wallets(Request $request): JsonResponse
    {
        [$page, $perPage, $term] = $this->pagination($request);
        $status = (string) $request->query('status', 'all');

        $query = DB::table('user_wallets as wallet')
            ->join('users', 'users.id', '=', 'wallet.user_id');

        if ($term !== '') {
            $pattern = '%'.mb_strtolower($term).'%';
            $query->where(function ($where) use ($pattern): void {
                $where->whereRaw('LOWER(users.name) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(users.email) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(CAST(wallet.id AS TEXT)) LIKE ?', [$pattern]);
            });
        }

        if ($status === 'frozen') {
            $query->where('wallet.frozen', true);
        } elseif ($status === 'inactive') {
            $query->where('wallet.status', '<>', 'active');
        } elseif ($status === 'active') {
            $query->where('wallet.status', 'active')->where('wallet.frozen', false);
        }

        $total = (clone $query)->count('wallet.id');
        $items = $query
            ->select([
                'wallet.id',
                'wallet.user_id',
                'users.name as user_name',
                'users.email as user_email',
                'wallet.currency',
                'wallet.balance_cents',
                'wallet.spendable_cents',
                'wallet.status',
                'wallet.frozen',
                'wallet.revision',
                'wallet.created_at',
                'wallet.updated_at',
            ])
            ->orderByDesc('wallet.updated_at')
            ->orderByDesc('wallet.id')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get()
            ->map(static fn (object $row): array => [
                'id' => (string) $row->id,
                'user_id' => (string) $row->user_id,
                'user_name' => (string) $row->user_name,
                'user_email' => (string) $row->user_email,
                'currency' => (string) $row->currency,
                'balance_cents' => (int) $row->balance_cents,
                'spendable_cents' => (int) $row->spendable_cents,
                'status' => (string) $row->status,
                'frozen' => (bool) $row->frozen,
                'revision' => (int) $row->revision,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ])
            ->values();

        return $this->pageResponse($items, $total, $page, $perPage, ['q' => $term, 'status' => $status]);
    }

    public function transactions(Request $request): JsonResponse
    {
        [$page, $perPage, $term] = $this->pagination($request);
        $type = trim((string) $request->query('type', ''));
        $source = trim((string) $request->query('source', ''));

        $query = DB::table('wallet_transactions as transaction')
            ->join('user_wallets as wallet', 'wallet.id', '=', 'transaction.wallet_id')
            ->join('users', 'users.id', '=', 'wallet.user_id');

        if ($term !== '') {
            $pattern = '%'.mb_strtolower($term).'%';
            $query->where(function ($where) use ($pattern): void {
                $where->whereRaw('LOWER(users.name) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(users.email) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER("transaction".reference) LIKE ?', [$pattern]);
            });
        }

        if ($type !== '') {
            $query->where('transaction.type', $type);
        }

        if ($source !== '') {
            $query->where('transaction.source', $source);
        }

        $total = (clone $query)->count('transaction.id');
        $items = $query
            ->select([
                'transaction.id',
                'transaction.wallet_id',
                'wallet.user_id',
                'users.name as user_name',
                'users.email as user_email',
                'wallet.currency',
                'transaction.type',
                'transaction.source',
                'transaction.amount_cents',
                'transaction.balance_after_cents',
                'transaction.reference',
                'transaction.period_starts_at',
                'transaction.period_ends_at',
                'transaction.recorded_at',
            ])
            ->orderByDesc('transaction.recorded_at')
            ->orderByDesc('transaction.id')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get()
            ->map(static fn (object $row): array => [
                'id' => (string) $row->id,
                'wallet_id' => (string) $row->wallet_id,
                'user_id' => (string) $row->user_id,
                'user_name' => (string) $row->user_name,
                'user_email' => (string) $row->user_email,
                'currency' => (string) $row->currency,
                'type' => (string) $row->type,
                'source' => (string) $row->source,
                'amount_cents' => (int) $row->amount_cents,
                'balance_after_cents' => (int) $row->balance_after_cents,
                'reference' => $row->reference,
                'period_starts_at' => $row->period_starts_at,
                'period_ends_at' => $row->period_ends_at,
                'recorded_at' => $row->recorded_at,
            ])
            ->values();

        return $this->pageResponse($items, $total, $page, $perPage, ['q' => $term, 'type' => $type, 'source' => $source]);
    }

    public function entitlements(Request $request): JsonResponse
    {
        [$page, $perPage, $term] = $this->pagination($request);
        $status = (string) $request->query('status', 'all');
        $now = now('UTC')->toDateTimeString();

        $query = DB::table('user_entitlements as entitlement')
            ->join('users', 'users.id', '=', 'entitlement.user_id');

        if ($term !== '') {
            $pattern = '%'.mb_strtolower($term).'%';
            $query->where(function ($where) use ($pattern): void {
                $where->whereRaw('LOWER(users.name) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(users.email) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(entitlement.code) LIKE ?', [$pattern]);
            });
        }

        match ($status) {
            'active' => $query->whereNull('entitlement.revoked_at')
                ->where('entitlement.starts_at', '<=', $now)
                ->where(fn ($where) => $where->whereNull('entitlement.expires_at')->orWhere('entitlement.expires_at', '>', $now)),
            'scheduled' => $query->whereNull('entitlement.revoked_at')->where('entitlement.starts_at', '>', $now),
            'expired' => $query->whereNull('entitlement.revoked_at')
                ->where('entitlement.starts_at', '<=', $now)
                ->whereNotNull('entitlement.expires_at')
                ->where('entitlement.expires_at', '<=', $now),
            'revoked' => $query->whereNotNull('entitlement.revoked_at'),
            default => null,
        };

        $total = (clone $query)->count('entitlement.id');
        $items = $query
            ->select([
                'entitlement.id',
                'entitlement.user_id',
                'users.name as user_name',
                'users.email as user_email',
                'entitlement.code',
                'entitlement.starts_at',
                'entitlement.expires_at',
                'entitlement.revoked_at',
                'entitlement.revision',
                'entitlement.source',
                'entitlement.source_reference',
                'entitlement.last_event_occurred_at',
                'entitlement.created_at',
                'entitlement.updated_at',
            ])
            ->orderByDesc('entitlement.updated_at')
            ->orderByDesc('entitlement.id')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get()
            ->map(static function (object $row) use ($now): array {
                $current = CarbonImmutable::parse($now);
                $starts = CarbonImmutable::parse($row->starts_at);
                $expires = $row->expires_at === null ? null : CarbonImmutable::parse($row->expires_at);
                $status = $row->revoked_at !== null
                    ? 'revoked'
                    : ($starts->greaterThan($current)
                        ? 'scheduled'
                        : ($expires !== null && ! $expires->greaterThan($current) ? 'expired' : 'active'));

                return [
                    'id' => (string) $row->id,
                    'user_id' => (string) $row->user_id,
                    'user_name' => (string) $row->user_name,
                    'user_email' => (string) $row->user_email,
                    'code' => (string) $row->code,
                    'status' => $status,
                    'starts_at' => $row->starts_at,
                    'expires_at' => $row->expires_at,
                    'revoked_at' => $row->revoked_at,
                    'revision' => (int) $row->revision,
                    'source' => (string) $row->source,
                    'source_reference' => $row->source_reference,
                    'last_event_occurred_at' => $row->last_event_occurred_at,
                    'created_at' => $row->created_at,
                    'updated_at' => $row->updated_at,
                ];
            })
            ->values();

        return $this->pageResponse($items, $total, $page, $perPage, ['q' => $term, 'status' => $status]);
    }

    public function subscriptionEvents(Request $request): JsonResponse
    {
        [$page, $perPage, $term] = $this->pagination($request);
        $eventType = trim((string) $request->query('event_type', ''));
        $source = trim((string) $request->query('source', ''));

        $query = DB::table('subscription_events as event')
            ->join('users', 'users.id', '=', 'event.user_id');

        if ($term !== '') {
            $pattern = '%'.mb_strtolower($term).'%';
            $query->where(function ($where) use ($pattern): void {
                $where->whereRaw('LOWER(users.name) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(users.email) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(event.entitlement_code) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(event.source_reference) LIKE ?', [$pattern]);
            });
        }

        if ($eventType !== '') {
            $query->where('event.event_type', $eventType);
        }

        if ($source !== '') {
            $query->where('event.source', $source);
        }

        $total = (clone $query)->count('event.id');
        $items = $query
            ->select([
                'event.id',
                'event.user_id',
                'users.name as user_name',
                'users.email as user_email',
                'event.event_type',
                'event.entitlement_code',
                'event.source',
                'event.source_reference',
                'event.reason_code',
                'event.occurred_at',
                'event.starts_at',
                'event.expires_at',
                'event.aggregate_revision',
                'event.projection_status',
                'event.recorded_at',
            ])
            ->orderByDesc('event.recorded_at')
            ->orderByDesc('event.id')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get()
            ->map(static fn (object $row): array => [
                'id' => (string) $row->id,
                'user_id' => (string) $row->user_id,
                'user_name' => (string) $row->user_name,
                'user_email' => (string) $row->user_email,
                'event_type' => (string) $row->event_type,
                'entitlement_code' => (string) $row->entitlement_code,
                'source' => (string) $row->source,
                'source_reference' => $row->source_reference,
                'reason_code' => $row->reason_code,
                'occurred_at' => $row->occurred_at,
                'starts_at' => $row->starts_at,
                'expires_at' => $row->expires_at,
                'aggregate_revision' => $row->aggregate_revision === null ? null : (int) $row->aggregate_revision,
                'projection_status' => (string) $row->projection_status,
                'recorded_at' => $row->recorded_at,
            ])
            ->values();

        return $this->pageResponse($items, $total, $page, $perPage, ['q' => $term, 'event_type' => $eventType, 'source' => $source]);
    }

    /** @return array{int, int, string} */
    private function pagination(Request $request): array
    {
        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) $request->query('per_page', 25)));
        $term = mb_substr(trim((string) $request->query('q', '')), 0, 120);

        return [$page, $perPage, $term];
    }

    private function pageResponse(object $items, int $total, int $page, int $perPage, array $filters): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'items' => $items,
                'pagination' => [
                    'page' => $page,
                    'per_page' => $perPage,
                    'total' => $total,
                    'last_page' => max(1, (int) ceil($total / $perPage)),
                ],
                'filters' => $filters,
            ],
        ])->header('Cache-Control', 'no-store');
    }
}
