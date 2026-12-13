# D2 — Bookmark and Playlist Cursor Guard Implementation

**Date:** 13 December 2026  
**Repository:** m5ham3ds/RAVEN23-BACKEND  
**Branch:** main only  
**Previous fully verified baseline:** 7c1f1b868a5122215e2ee9d9347d4b56a763a56b  
**Status:** IMPLEMENTED IN BACKEND; CI ACCEPTED on main SHA `690057a6b79c85bf89c450e8958e13c136d96ada`.

## 1. Approval and selected recovery response

The owner approved the D1 proposal as the implementation baseline on 13 December 2026. Decision D-058 records v1/v2 compatibility, Sanctum device identity, the 90-day inactivity rule for ACK-retention, tombstone ACK requirements, and full-resync-before-upload semantics.

The D2 cursor recovery response is HTTP 409 with success=false, code=cursor_invalid and requires_full_sync=true.

## 2. Runtime guards

### Bookmarks

A non-zero cursor supplied with until_revision must reference a user_bookmark_changes row that:
- belongs to the authenticated user_id;
- has revision greater than since_revision;
- has revision less than or equal to until_revision.

Zero remains the initial-page sentinel. All existing valid request and response fields remain unchanged.

### Playlists

A non-zero page cursor must identify a row in user_playlist_changes that:
- belongs to the authenticated user_id;
- has entity_type=item;
- falls within the requested revision window; and
- is the latest item-change row for that entity inside the pinned snapshot window.

Playlist-entity rows, foreign rows, unknown IDs and out-of-window rows are rejected before building a page.

## 3. Regression coverage

Feature (SQLite) and PostgreSQL integration tests exercise:
- a cursor from another account whose numeric value is higher than the current owner's eligible row, reproducing the silent-empty-page condition;
- unknown/high cursor values;
- a Playlist cursor pointing to a playlist-entity row rather than an item row;
- a cursor outside the since_revision..until_revision window;
- the valid zero-cursor initial page.

Existing same-owner 200-row pagination tests continue to assert a valid continuation cursor and pinned until_revision behavior.

## 4. Compatibility and known limitation

- Valid v1 pagination requests are unchanged.
- Invalid cursor pages no longer return HTTP 200 with an apparently complete empty page; they return an explicit full-resync response.
- v1 numeric cursors are not cryptographically signed. If a foreign cursor number coincidentally identifies a valid row in the target owner's same stream and revision window, the server cannot infer its origin from an integer alone. The v2 signed opaque cursor in D1 is required to bind owner/domain/device/snapshot claims and remove this ambiguity.
- This change does not implement D4 bounded pull or change RecentlyWatched pagination. D4 static audit remains COMPLETE; its runtime requires a stable snapshot strategy.
- D-054 remains active: no Flutter/RAVEN23 repository access or modification.

## 5. CI disposition

The parent baseline passed all four CI gates:
- Pint: https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49057497221
- Security: https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49057497222
- Authentication: https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49057497249
- Docker: https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49057497207

Docker logs confirmed 192 SQLite Feature tests / 2,120 assertions and 36 PostgreSQL integration tests / 628 assertions (two optional tests skipped), including the D3 retention-boundary and PostgreSQL ACK/compaction tests.

All four gates for the new D2 implementation commit are pending at report creation time. D2 is not CI-accepted until those exact-SHA results are green.


## Test-fixture correction — 13 December 2026

The first D2 CI attempt exposed a fixture issue in the new Playlist foreign-owner tests: the foreign account reused the current account's globally unique playlist UUID, so the foreign playlist/items were not created and the expected first-page size was zero. The runtime guards were not implicated. The fixture now uses a distinct playlist UUID and a distinct operation-ID prefix for the playlist-create operation, preserving 201 unique item operations so the real continuation cursor is exercised. The corrected commit is the new CI acceptance candidate.


## Pint formatting correction — 13 December 2026

The corrected foreign Playlist fixture passed the full SQLite Feature suite (194 tests, 2,162 assertions). Pint then exposed one pre-existing extra blank line between methods in `PostgresPlaylistSyncTest.php`, because the file became part of the changed-PHP set. The extra blank line was removed; no test behavior or application logic changed. CI for this final formatting correction is pending.


## Additional Pint correction — 13 December 2026

After removing the extra blank line, Pint exposed the file's existing fully-qualified Throwable catches. Added the global Throwable import and changed both catches to use the imported symbol. This is an import/style-only change. CI for the new commit is pending.


## Final exact-head CI acceptance — 14 December 2026

All four gates succeeded on `690057a6b79c85bf89c450e8958e13c136d96ada`:
- Docker #805 / run `49060630836`: SUCCESS; SQLite 194/2,162, PostgreSQL 38/668 (two optional skips), S3Mock 2/13; PostgreSQL 18 rehearsal, backup/restore, full-schema restore, isolated rollback and trusted signing all passed.
- Pint run `49060630720`: SUCCESS.
- Security run `49060630827`: SUCCESS.
- Authentication run `49060630718`: SUCCESS.
Docker logs explicitly show the foreign/unknown/out-of-window Bookmark and Playlist cursor regression tests passing.
