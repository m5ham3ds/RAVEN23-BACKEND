# Section D4 — RecentlyWatched bounded-pull readiness audit

**Date:** 10 December 2026  
**Repository:** `m5ham3ds/RAVEN23-BACKEND`  
**Branch:** `main` only  
**Audited main baseline:** `60879d85a01fef4def14e4ec8080205f1f27346a`  
**Status:** STATIC READINESS AUDIT COMPLETE — D4 runtime/API/schema implementation remains WAITING_DECISION under the unapproved D1 contract.

## 1. Scope and non-goals

Reviewed the current RecentlyWatched backend path:

- `app/Http/Controllers/Api/RecentlyWatchedSyncController.php`
- `tests/Feature/RecentlyWatchedSyncTest.php`
- `tests/Integration/PostgresRecentlyWatchedSyncTest.php`
- `database/migrations/2026_11_23_000009_create_user_recent_media_tables.php`
- Section D overview and the D1, D2 and D3 readiness reports.

This is a static code and test-coverage review. No controller, route, API response, database schema, migration, test, application repository, credential, production data or provider was changed for D4. D-054 remains in force.

## 2. Existing behavior confirmed in source

The current endpoint is `POST /api/v1/sync/recently-watched`.

- Request uploads are bounded by `MAX_BATCH = 450` independently for movies and episodes.
- `since_revision = 0` selects full mode; a positive value selects incremental mode. A future revision is rejected.
- The authenticated owner and media type are included in all `user_recent_media` pull predicates.
- Upload merge and pull happen inside one database transaction for one HTTP request.
- After merging uploads and updating the owner's `recent` domain revision, the transaction prunes tombstones older than the fixed 90-day interval, then pulls movies and episodes.
- Incremental pull selects rows whose current `revision > since_revision`, or rows included in the conflict list. Both full and incremental pulls sort by `revision`, then `media_id`.
- `pullRows()` ends with an unbounded `get()`; the response has no pull `limit`, `cursor`, `has_more` or `next_cursor`. The normal response includes `server_revision`, `full` and `requires_full_sync = false`.

The migration defines current-state storage with a unique key on `(user_id, media_type, media_id)` and an index on `(user_id, media_type, revision)`. It does not define an immutable RecentlyWatched change-history table. A later upload updates the existing media row in place and replaces its current revision and payload.

## 3. D4 finding — pull payload is unbounded

The 450-item limit protects the upload side only. It does not cap the number of rows returned by either the full or incremental pull. There is no server-enforced maximum response row count or pagination continuation contract in the current endpoint.

The Feature tests exercise small full and incremental responses, stale progress, tombstone behavior, account isolation, revision-ahead and validation. The PostgreSQL integration test covers owner isolation and tombstone handling with the restricted app role. The inspected tests do not establish:

1. A fixed upper bound on rows or serialized response bytes returned by full or incremental pull.
2. Continuation behavior over multiple pages, including the final empty/complete page.
3. Replay/idempotence of the same page cursor.
4. Behavior when a row is changed while a client is consuming a multi-page response.
5. Parity for high-volume paging and concurrent writes on both SQLite and PostgreSQL.

**Impact classification:** an account with a large watch history can produce a correspondingly large response and application-memory allocation. The owner predicates remain present; this finding does not establish cross-owner disclosure or actual user data loss. Runtime/performance impact has not been load-tested in this audit.

## 4. Snapshot consistency finding — a revision ceiling alone is insufficient

The current table stores one mutable row per owner/media item. When an upload changes that item, the existing row is updated in place and its `revision` is replaced. There is no prior row version or immutable change event for a paged reader to retrieve.

Consequently, adding only a `snapshot_revision` ceiling to a future paged query would not preserve a stable snapshot across separate HTTP requests:

1. Page 1 is read while a media row has revision `r`, where `r <= snapshot_revision`.
2. Before page 2, another request updates that same media row. The single stored row is overwritten with revision `r2`, where `r2 > snapshot_revision`.
3. Page 2 constrained to the original snapshot can no longer read the previous version at revision `r`; that version no longer exists. Without a durable historical source, it may be omitted from the original snapshot.
4. If the new revision is instead allowed into later pages, one logical snapshot can contain data from different points in time. Keyset paging by the mutable `(revision, media_id)` pair can also move a changed row across the cursor boundary, leading to omission or duplication.

The per-request database transaction does not itself preserve one database snapshot across multiple HTTP requests. This is a data-completeness issue, not an owner-isolation failure.

## 5. Design choices to resolve before bounded pull implementation

D4 cannot safely choose a paging mechanism independently of D1. The design review should explicitly compare these approaches before any migration or response change:

| Approach | Snapshot property | Main trade-off |
|---|---|---|
| Immutable per-change journal | Each change has a stable sequence and retained payload/tombstone; pages can use a fixed high-water mark and event cursor. | Adds write-path work, storage/retention policy, indexes and backfill/compatibility considerations. |
| Materialized server snapshot/session | The server freezes the selected row versions for a paging session and pages over that frozen set. | Requires snapshot lifecycle, expiry/cleanup, storage limits and retry semantics. |
| Mutable current-state rows plus revision ceiling only | Does not retain overwritten row versions. | Cannot guarantee a complete stable multi-request snapshot under concurrent updates; not sufficient as a correctness design. |

No approach is selected by this audit. The D1 proposal's suggested signed cursor claims (owner, domain, snapshot revision and last marker) remain conceptual until the storage source behind that marker can actually reproduce the frozen row versions.

A bounded-pull proposal must also define a hard server-side page limit, response fields, maximum response size, cursor expiry, page retry behavior, full-sync interaction and the retention period for historical page data. A numeric offset alone is not a safe snapshot boundary.

## 6. Acceptance matrix after D1 approval

| Case | Required result |
|---|---|
| Initial full pull | Returns no more than the configured page/response bound and gives a continuation marker when more frozen snapshot data remains. |
| Incremental pull | Returns only changes after the accepted checkpoint and within one fixed high-water boundary. |
| Concurrent update to an item already selected by the snapshot | The old snapshot version remains retrievable, or the documented recovery result forces a complete restart; no silent omission. |
| New item/change after the high-water boundary | It is excluded from the current snapshot and appears in a later sync window. |
| Duplicate page request | Replaying the same valid cursor is deterministic and does not advance or delete source state. |
| Tampered, expired, foreign-owner or wrong-domain cursor | Explicit invalid-cursor/full-resync outcome; no silent successful empty page and no cross-owner rows. |
| Page boundary and ordering | No duplicates or gaps across first, middle and final pages, including rows with equal revisions. |
| Large full/incremental datasets | Hard row and response-byte bounds hold; no unbounded result collection is constructed. |
| Database parity | Equivalent behavior passes on SQLite and PostgreSQL under the restricted application role. |
| Legacy clients | Existing v1 response and request semantics remain unchanged during an approved additive transition. |

## 7. Contract gate and disposition

D1 remains **DRAFT — NOT APPROVED FOR IMPLEMENTATION**. Before D4 changes routes, response fields or storage, the owner must approve:

1. Whether bounded paging is an additive opt-in v2 contract and how long v1 remains supported.
2. The device identity, active/expired-device and checkpoint/ACK rules used by cursor and retention semantics.
3. The explicit invalid/expired cursor and full-resync response, including whether uploads are rejected before writes when recovery is required.
4. The source of stable page versions: immutable change journal, materialized snapshot/session, or another design that demonstrably preserves overwritten versions.
5. Page bounds, expiry and retry semantics, and preservation/replay of pending local operations.

D2 cursor safety and D3 tombstone retention remain subject to the same approval gate. D5 device-wide write barrier and local manifest remain app-owned and blocked by D-054.

**Disposition:**
- D4 static readiness audit: **COMPLETE**.
- D4 bounded-pull runtime/API/schema implementation: **WAITING_DECISION**.
- No code change or behavior change is authorized by this report.
- Do not treat current green tests as proof of bounded response size or stable multi-page snapshots; those cases have not yet been implemented or tested.
