# D3 — Retention Boundary and PostgreSQL Compaction Regression Verification

**Date:** 13 December 2026  
**Repository:** `m5ham3ds/RAVEN23-BACKEND`  
**Branch:** `main` only  
**Previous fully CI-verified SHA:** `7eacf567fd736046e2d8c60c3443e504dd928c0c`  
**Status:** TARGETED REGRESSION COVERAGE ADDED — CI ACCEPTED on main SHA `690057a6b79c85bf89c450e8958e13c136d96ada`.

## 1. Verified baseline

The exact parent SHA `7eacf567fd736046e2d8c60c3443e504dd928c0c` was rechecked as `main` before this change. All four workflows completed successfully on that same SHA:

| Gate | Run | Result |
|---|---:|---|
| Pint | [#543](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49047292978) | SUCCESS |
| Security | [#545](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49047292965) | SUCCESS |
| Authentication | [#421](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49047292972) | SUCCESS |
| Docker | [#799](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49047292975) | SUCCESS |

Docker completed the portable FrankenPHP build, SQLite suite, restricted-role PostgreSQL integration suites, S3Mock, PostgreSQL 18 synthetic migration rehearsal, encrypted and full-schema backup/restore, isolated rollback rehearsal, and trusted-main signing of SLSA provenance, SBOMs and the immutable release manifest. No production database, production secret, registry publication or deployment was used.

## 2. Changes in this verification slice

- `RecentlyWatchedSyncController::nowUtcMilliseconds()` now obtains Unix epoch milliseconds from Laravel/Carbon's `now()->valueOf()` clock rather than calling `microtime()` directly.
- Feature and PostgreSQL integration test clock helpers use the same millisecond clock. This lets Laravel's `travelTo()` freeze time deterministically.
- The retention constant remains 90 days (`7,776,000,000` milliseconds), and the prune predicate remains strictly `deleted_at_utc < cutoff`. No request/response contract, route, migration or table definition changed.

## 3. New regression evidence

### D3-01 — exact retention boundary (SQLite Feature)

A device-bound session is seeded with a full-snapshot ACK at revision 7 and one tombstone whose deletion timestamp is exactly 90 days before the frozen server clock.

- At the exact 90-day boundary, the tombstone remains present and `minimum_retained_revision` stays at 0.
- After advancing the frozen clock by exactly 1 millisecond, the same sync request can compact the tombstone because the active device has ACKed revision 7.
- The row is removed and `minimum_retained_revision` advances to 7.

### D3-08 — PostgreSQL compaction parity

A PostgreSQL integration test runs under the existing restricted application role:

1. Seed an aged tombstone at revision 7 and a registered device-bound Sanctum session.
2. Request a v2 full snapshot and prove the tombstone is returned.
3. ACK the returned snapshot revision and prove the acknowledged revision is 7.
4. Request the next delta at revision 7.
5. Prove the tombstone is deleted and the retained floor advances to 7.

This complements the existing SQLite cases for ACK-gated retention, active unbound legacy-token protection, and v2 full-snapshot/ACK-before-upload behavior.

## 4. Compatibility and safety boundary

- No new endpoint, request field, response field, database column, migration, or provider configuration was introduced.
- The clock change preserves the millisecond epoch unit while exposing Laravel's test clock for deterministic boundary assertions.
- No Flutter/app repository was read or changed. D-054 remains in force.
- No production database, user data, secrets, external provider or deployment was accessed.

## 5. What remains open

This report does **not** approve the D1 proposal and does **not** declare all of D3 complete. The D1 draft still requires owner decisions for device lifecycle/expiry, full-resync and pending-operation reconciliation semantics. Additional acceptance evidence is still needed for delayed-device recovery and preservation/replay of pending local operations under the approved contract.

D2 cursor guards and D4 bounded-pull/snapshot implementation remain contract-gated by D1. D4's static audit is already complete; it is not being restarted here.

## 6. CI disposition

The parent baseline was fully green, but the four CI gates for this new test/clock commit have not completed at report creation time. Record their exact run IDs and final conclusions in the next status update; do not treat the parent baseline as proof that the new tests passed.


## Final exact-head CI acceptance — 14 December 2026

All four gates passed on `690057a6b79c85bf89c450e8958e13c136d96ada`:
- Docker #805 / run `49060630836`: SUCCESS. SQLite Feature 194 passed / 2,162 assertions; PostgreSQL Integration 38 passed / 668 assertions (two optional tests skipped); S3Mock 2 passed / 13 assertions.
- Pint run `49060630720`: SUCCESS.
- Security run `49060630827`: SUCCESS.
- Authentication run `49060630718`: SUCCESS.
The RecentlyWatched Feature suite passed the exact 90-day boundary test. PostgreSQL integration reached 38 passing tests. Trusted-main signing completed for SLSA provenance, SBOMs and the immutable release manifest.
