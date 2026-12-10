# Section D3 — RecentlyWatched tombstone retention and stale-device recovery audit

**Date:** 10 December 2026  
**Repository:** `m5ham3ds/RAVEN23-BACKEND`  
**Branch:** `main` only  
**Audited baseline:** `3e9da07427ba5309fc4834988c9c3c3bf9dd509a`  
**Status:** STATIC AUDIT COMPLETE — the retention/resurrection path is established from source; runtime/API/schema implementation remains WAITING_DECISION under the non-approved D1 contract.

## 1. Exact-SHA CI baseline

All four CI gates completed successfully on the same audited SHA:

| Gate | Run | Result |
|---|---:|---|
| Docker validation | [#766](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48467020404) | SUCCESS |
| Security scans | [#512](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48467020396) | SUCCESS |
| Authentication regression | [#388](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48467020276) | SUCCESS |
| Pint | [#510](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48467020291) | SUCCESS |

Docker #766 completed its runtime, SQLite, PostgreSQL, S3Mock, PostgreSQL 18 rehearsal, synthetic backup/restore, non-root/readiness, and isolated rollback steps. Its trusted-main job also completed both current-image and rollback-image provenance/SBOM attestations and the signed immutable release manifest. This is CI evidence only; no registry publication, deployment, production database or production media was used.

## 2. Reviewed source surface

- `app/Http/Controllers/Api/RecentlyWatchedSyncController.php`
- `tests/Feature/RecentlyWatchedSyncTest.php`
- `tests/Integration/PostgresRecentlyWatchedSyncTest.php`
- `database/migrations/2026_11_23_000009_create_user_recent_media_tables.php`
- Existing D1 proposal and Section D audit.

No Flutter repository was accessed. D-054 remains in force.

## 3. Current v1 behavior

The controller defines:

- `TOMBSTONE_RETENTION_MS = 7,776,000,000` (90 days).
- `since_revision` validation as a non-negative integer.
- A revision-ahead guard only; no minimum-retained-revision or per-device checkpoint check.
- A normal successful response that always sets `requires_full_sync: false`.

Within the transaction, the current sequence is:

1. Merge submitted movie and episode uploads against rows currently present.
2. Persist the owner/domain revision.
3. Delete rows whose non-null `deleted_at_utc` is strictly earlier than server time minus 90 days.
4. Pull the rows remaining in the table.

The purge is based on timestamp age alone. The server does not consult durable per-device download ACKs, active-device state, or a retention floor before deleting the tombstone. The comment cites a client full-pull cadence of seven days, but the Backend does not enforce that cadence.

## 4. Data-integrity failure path identified

The following is a source-level execution trace, not a claim that a real user has experienced data loss:

1. Account A has a movie row with a tombstone whose `deleted_at_utc` is older than 90 days.
2. A stale device submits an older active copy while that tombstone still exists. The timestamp comparison sees the tombstone as newer, so the stale upload is not applied.
3. The same transaction then removes the expired tombstone because it is beyond the fixed retention interval. The ordinary response still reports `requires_full_sync: false`.
4. The stale device retries or later submits the same old active copy after the tombstone has been removed.
5. `mergeUpload()` now finds no existing row. The absent-row path inserts the stale active copy and increments the revision; there is no retained deletion marker or checkpoint floor to reject it.

**Impact:** a sufficiently old device can potentially resurrect a record after the server has pruned the only deletion marker that protected it. Owner scoping remains in place; this finding is about integrity/completeness, not cross-account disclosure.

## 5. Existing test coverage and missing acceptance cases

Existing Feature tests cover a newer tombstone defeating an older update while the tombstone is still present, newer progress superseding an older tombstone, owner isolation, clock skew and revision-ahead behavior. The PostgreSQL test covers owner isolation and a tombstone on the restricted app role.

The reviewed tests do not establish:

- the exact 90-day retention boundary (at the threshold and one millisecond beyond);
- delayed-device recovery after the tombstone has actually been purged;
- rejection of stale uploads after the retained floor has advanced;
- explicit `requires_full_sync` behavior for an expired checkpoint;
- preservation and safe replay of queued local operations across full reconciliation;
- identical outcomes on SQLite and PostgreSQL for the post-retention case.

Therefore, current CI success does not close D3. It proves only the current covered behavior.

## 6. D3 acceptance matrix

| Case | Required evidence |
|---|---|
| D3-01 — retention boundary | Prove the exact boundary: a tombstone at the configured limit is not pruned earlier than policy; a tombstone beyond it follows the approved policy. |
| D3-02 — expired checkpoint | A client checkpoint below the server's retained floor receives an explicit recovery result, not an ordinary empty delta. |
| D3-03 — upload ordering | When the checkpoint has expired, stale uploads are not committed before full reconciliation is accepted. |
| D3-04 — no resurrection | After deletion-marker compaction, an old active copy cannot recreate the deleted record without passing the approved reconciliation rules. |
| D3-05 — pending operations | Unacknowledged client operations retain their original operation IDs and are not discarded or replayed twice during full recovery. |
| D3-06 — device lifecycle | Active, long-offline, expired, revoked and newly registered device behavior follows one approved retention policy. |
| D3-07 — idempotency | Repeated recovery requests and repeated ACKs do not advance state twice or remove source state prematurely. |
| D3-08 — database parity | SQLite and PostgreSQL tests pass with the restricted application role. |

## 7. Contract decisions required before implementation

D1 remains `DRAFT — NOT APPROVED FOR IMPLEMENTATION`. D3 depends on these choices; no safe implementation can invent them:

1. **Retention model:** ACK-based deletion, explicit device-expiry plus full resync, or a documented hybrid.
2. **Active-device definition:** how long a device may remain offline before it is considered expired, and how revocation affects checkpoints.
3. **Expired-checkpoint response:** exact HTTP status and stable response fields/error code, with v1 compatibility and opt-in v2 behavior.
4. **Upload rule:** whether all incoming operations are rejected before writes when a checkpoint is expired, and how pending offline operations are preserved through reconciliation.
5. **Full-resync semantics:** whether the client atomically replaces the server-owned snapshot, merges selected domains, or reconciles local pending operations separately.

The conservative safety principle is: never prune a deletion marker while a device that may still rely on it has no accepted checkpoint or explicit expiry path; never accept an expired incremental upload as if it were current. The exact policy and wire behavior still require approval.

## 8. Disposition and next permitted work

- D3 static audit: **COMPLETE**.
- D3 runtime/schema/API implementation: **WAITING_DECISION** until D1 recovery and device-retention semantics are approved.
- No controller, route, migration, table, API manifest, app code, secret, provider, or production data was changed.
- D4 bounded RecentlyWatched pull remains contract-gated.
- D5 device-wide write barrier and aggregate-only manifest remain app-owned and blocked by D-054.
- Phase12A remains `IN_PROGRESS`; 12B/12C and 13B remain gated.

The next code change should be a narrow, backward-compatible server retention-floor/full-resync implementation with regression tests, but only after the above response and lifecycle rules are recorded as an approved D1 decision.
