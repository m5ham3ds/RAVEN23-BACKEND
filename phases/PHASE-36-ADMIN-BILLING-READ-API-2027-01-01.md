# Phase36 — ADMIN Billing & Finance read API

- **Status:** COMPLETE — Backend source and four CI gates accepted.
- **Date:** 1 January 2027.
- **Repository:** `m5ham3ds/RAVEN23-BACKEND`.
- **Accepted SHA:** `1a34742360bb04821ff103e2a3a027a8553867a8`.
- **Companion ADMIN UI SHA:** `a8e7e04975e4e11eb8328f5f4e4ab963114020c4`.

## Contract

Five protected, read-only endpoints:

- `GET /api/v1/admin/billing/overview`
- `GET /api/v1/admin/billing/wallets`
- `GET /api/v1/admin/billing/transactions`
- `GET /api/v1/admin/billing/entitlements`
- `GET /api/v1/admin/billing/subscription-events`

Each requires dedicated `billing.read`. That capability is separate from `dashboard.read`; an ordinary Sanctum user token cannot access ADMIN routes. Lists are bounded and paginated; amounts remain integer cents; totals are grouped per currency; responses use `Cache-Control: no-store`.

The controller reads existing wallet, transaction, entitlement and subscription-event tables. Idempotency/payload/event hashes are not projected to the ADMIN client.

## Product/security boundary

Purchases remain disabled under Phase09 and D-050/D-051. This phase does not select a payment provider or add top-up/payment webhooks, settlement, coupons, refunds, auto-renewal or balance-write endpoints. The API explicitly reports those features unavailable. No schema migration or production data change was needed.

## CI acceptance — same Backend SHA

- [x] [Docker Validation #1114](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/53169182009) — SUCCESS. SQLite: 188 passed / 2,070 assertions. PostgreSQL: 45 passed / 773 assertions (2 optional skips). Four finance feature tests passed. PostgreSQL 18 legacy migration rehearsal, encrypted backup/restore, full schema/data restore, non-root readiness/PHP asset blocking, isolated rollback traffic switch, tested/rollback image provenance/SBOM, trusted-main SLSA attestations and immutable signed release manifest all passed.
- [x] [Authentication Regression #736](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/53169182016) — SUCCESS.
- [x] [Pint #858](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/53169182057) — SUCCESS.
- [x] [Security Scan #860](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/53169182048) — SUCCESS.

## Repairs

- Quoted reserved SQL alias `transaction` in raw aggregate/reference expressions, fixing both overview HTTP 500 responses.
- Corrected the post-projection entitlement revision expectation to 5; applying a ledger event increments the materialized revision.
- All four finance feature tests passed on final Docker #1114.

## Operational boundary

CI used disposable containers and synthetic PostgreSQL/backup data. No Render deployment, production Neon migration, payment-provider credentials, live payment, wallet mutation or production account action was performed.

Companion ADMIN UI [Android CI #188](https://github.com/m5ham3ds/RAVEN23-ADMIN/actions/runs/53169625725) passed, including ARM64 APK, package/ABI and signer verification and artifact upload. The main RAVEN23 app Phase80 implementation independently passed Android #694 and Laravel HTTP #290.