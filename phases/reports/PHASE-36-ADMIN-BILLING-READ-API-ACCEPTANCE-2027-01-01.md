# Phase36 Backend API acceptance report — 1 January 2027

**Status: COMPLETE / CI-ACCEPTED**

- Backend main: `1a34742360bb04821ff103e2a3a027a8553867a8`.
- ADMIN UI code SHA: `a8e7e04975e4e11eb8328f5f4e4ab963114020c4`.
- Scope: protected read-only finance data for wallets, ledger transactions, Plus entitlements/events.

## Changes

- Added `AdminBillingController` with overview, wallet listing, transaction listing, entitlement listing and subscription-event history.
- Added five `GET /api/v1/admin/billing/*` routes, all protected by `admin.permission:billing.read`.
- Added the separate `billing.read` administrator capability.
- Added `AdminBillingOperationsTest` for strict permission isolation, per-currency overview aggregation, commerce-disabled reporting, pagination/filtering, internal-field redaction and Plus event history.
- ADMIN UI presents Overview, Wallets, Transactions and Plus tabs. No write controls or direct balance mutation were added.

## CI evidence

| Gate | Result | Evidence |
|---|---|---|
| Docker Validation | SUCCESS | [#1114](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/53169182009) |
| Authentication Regression | SUCCESS | [#736](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/53169182016) |
| Pint | SUCCESS | [#858](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/53169182057) |
| Security Scans | SUCCESS | [#860](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/53169182048) |

Docker evidence:
- SQLite suite: 188 passed / 2,070 assertions.
- PostgreSQL integration: 45 passed / 773 assertions; two optional tests skipped.
- All four new finance feature tests passed.
- PostgreSQL 18 Neon-shaped migration rehearsal applied 33 pending migrations while preserving the historical migration ledger and synthetic data.
- Encrypted backup/restore and full schema/data fingerprints matched the synthetic source; production DB use was explicitly false.
- Restricted migration/application roles, non-root runtime/readiness and rejection of an actual temporary public PHP file passed.
- Isolated rollback rehearsal verified candidate and rollback liveness and switched loopback proxy traffic to the known-good rollback target.
- Tested and rollback image archives/SBOMs were generated. Trusted-main job signed SLSA provenance and SBOM attestations, signed the immutable release manifest, verified it and uploaded immutable release evidence.

## Failure diagnosis and repair

Intermediate Docker runs surfaced two overview HTTP 500s and a wrong entitlement revision expectation. Raw SQL used `transaction` unquoted as an alias; it is reserved by SQLite. Quoting it in aggregate and raw-reference search expressions fixed the failures. The subscription-event ledger increments the projected entitlement revision when the event is applied, so the correct post-event revision is 5, not 4. Docker #1114 passed the corrected tests and full workflow.

Earlier intermediate Pint/Security failures were dependent on the failed Docker build; the final Pint and Security runs passed on the exact accepted SHA.

## Boundaries

No production deployment or migration, Render settings, production Neon records, payment provider, payment/top-up/settlement/coupon/refund/auto-renewal activation, balance mutation or credentials were changed. Automated source/CI acceptance only.

Companion ADMIN UI: [Android CI #188](https://github.com/m5ham3ds/RAVEN23-ADMIN/actions/runs/53169625725) — SUCCESS.
