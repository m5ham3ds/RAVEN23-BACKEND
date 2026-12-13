# Section D2 — Bookmark and Playlist Cursor Safety Readiness Audit

**Date:** 10 December 2026  
**Status:** STATIC AUDIT COMPLETE; OWNER APPROVAL RECORDED 13 DECEMBER 2026; v1 cursor guard implementation and cross-database tests added (CI pending).  
**Repository:** `m5ham3ds/RAVEN23-BACKEND`  
**Branch:** `main` only  
**Baseline:** `cf7fdaf6f2ad2cfc7f00d8e17bdac5f0611166cc`  
**Baseline CI:** Docker #762, Security #508, Authentication #384 and Pint #506 all SUCCESS on the same SHA.

## 1. Scope and non-goals

This review is limited to the Backend Bookmark and Playlist sync controllers, their migrations, and current Feature/PostgreSQL regression tests. It does not inspect or modify the Flutter application repository.

No controller, route, response contract, migration, table, runtime configuration, credential, or production data was changed. This is a code-path audit, not an executed adversarial reproduction and not D2 acceptance.

## 2. Current v1 cursor behavior

### Bookmarks

- The request validates `cursor` as an integer greater than or equal to zero. It does not authenticate the cursor itself or bind it to an owner, domain, `since_revision`, or `until_revision`.
- `next_cursor` is the integer primary key of the last returned `user_bookmark_changes` row.
- The incremental query filters by the authenticated `user_id`, the requested revision window, and `id > cursor`, then orders by the global row ID.
- The owner predicate prevents another account's change rows from being returned. However, the numeric cursor remains an unbound watermark.

### Playlists

- The request also validates a non-negative integer cursor without verifying its origin.
- `next_cursor` is the integer primary key of the last returned item-change row in `user_playlist_changes`.
- The item-page query filters by authenticated `user_id`, `entity_type = item`, the revision window, and `id > cursor`.
- Playlist entity records are returned on the initial response; subsequent cursor pages contain item changes. The cursor therefore controls whether the remaining item-change rows are visible.

Both change tables use an auto-incrementing primary key. The owner filter protects confidentiality, but it does not prove that a supplied cursor belongs to that owner's stream.

## 3. Finding and impact

**Finding:** A numeric cursor generated for account A can be accepted when account B requests its own next page. If A's cursor value is greater than B's eligible change-row IDs, B's query can skip B's own rows because it applies `id > cursor`. An arbitrary sufficiently high integer has the same effect.

**Impact classification:**
- **Confidentiality:** no cross-owner row disclosure was found in the inspected queries; the authenticated-owner predicates remain present.
- **Integrity/completeness:** potential silent omission of the current owner's Bookmark changes or Playlist item changes. The response can look like an empty/completed page rather than an explicit cursor-recovery result.
- **Scope:** this finding concerns cursor misuse/replay. It does not establish that real user data has already been lost.

This conclusion follows from the current validation, global row IDs, and query predicates. A dedicated adversarial Feature/PostgreSQL test has not yet been added or run, so executable reproduction remains NOT TESTED.

## 4. Existing coverage and missing cases

Existing Feature tests cover:
- Bookmark owner-scoped reads/deletes and idempotent operations.
- Bookmark incremental pagination pinned to a requested `until_revision`.
- Playlist owner/operation isolation.
- Playlist item pagination pinned to `until_revision` while new changes arrive.

Existing PostgreSQL integration tests cover owner-scoped Bookmark and Playlist behavior and conflict handling.

The inspected tests do not include:
1. Passing account A's returned cursor to account B.
2. Passing an arbitrary high or non-existent cursor to another account.
3. Reusing a Bookmark cursor in the Playlist stream or a cursor from the wrong entity type.
4. A cursor whose row is outside the active `since_revision..until_revision` window.
5. An assertion that invalid/mismatched cursors produce an explicit recovery response rather than a successful empty page.

The current CI green result proves the existing suites pass; it does not prove these missing adversarial cases.

## 5. Proposed corrective shape — not approved or implemented

After D1 response semantics are approved, the smallest v1-compatible server guard to evaluate is:

- Preserve `cursor = 0` as the initial-page sentinel.
- For a non-zero Bookmark cursor, require the referenced change row to belong to the authenticated owner and to the active Bookmark revision window.
- For a non-zero Playlist cursor, require the referenced row to belong to the authenticated owner, be an item-change row, and fall within the active Playlist revision window.
- Reject unknown, foreign-owner, wrong-domain/entity, or out-of-window cursors through the agreed explicit invalid-cursor/full-resync response. Do not silently convert them to an empty page.
- Preserve valid v1 pagination and existing `until_revision` high-water behavior.

This guard would be a compatibility-preserving hardening candidate, not a substitute for the D1 v2 signed opaque cursor. It must not be implemented until the invalid-cursor and recovery response is approved. No assumption is made about how long old clients retain a cursor.

## 6. D2 acceptance matrix after approval

| Case | Required result |
|---|---|
| Same-owner valid Bookmark cursor | Returns the next Bookmark rows within the pinned revision window. |
| Same-owner valid Playlist item cursor | Returns the next item rows within the pinned revision window. |
| Foreign-owner cursor | Explicit invalid-cursor/full-resync result; no foreign rows and no silent omission. |
| Arbitrary high or unknown cursor | Explicit recovery result; must not masquerade as a completed empty page. |
| Wrong domain/entity cursor | Explicit recovery result. |
| Cursor outside the supplied revision window | Explicit recovery result. |
| Concurrent writes after first page | Existing high-water snapshot behavior remains unchanged. |
| Database coverage | Equivalent adversarial cases pass on SQLite and PostgreSQL. |

The implementation should add negative assertions for both no data disclosure and no silent data omission.

## 7. Approval dependencies and next permitted work

D1 remains **DRAFT — NOT APPROVED FOR IMPLEMENTATION**. Before D2 changes the response behavior, the owner must approve the relevant v1 recovery response and the D1 compatibility/device/retention semantics. The D1 proposal records the remaining decisions.

D-054 continues to prohibit opening or modifying `m5ham3ds/RAVEN23`. Device-wide write barrier, local manifest, and client-side cursor invalidation therefore remain outside this repository's scope.

**Next permitted Backend action:** once the D1 response semantics are approved, add the focused adversarial tests first, apply the minimal owner/domain/window guard, then run SQLite/PostgreSQL tests and all four CI gates on one exact `main` SHA. Until then, keep runtime behavior unchanged and continue only with non-invasive contract/readiness analysis.


## 8. Owner approval and D2 implementation slice — 13 December 2026

The owner approved the D1 proposal as the implementation baseline (decision D-058). The selected invalid-cursor recovery response is HTTP 409 with success=false, code=cursor_invalid and requires_full_sync=true.

### Runtime guards

- Bookmark: a non-zero cursor must reference a user_bookmark_changes row belonging to the authenticated owner and satisfying since_revision < revision <= until_revision.
- Playlist: a non-zero page cursor must identify the authenticated owner's latest item-change row in the requested revision window. Playlist-entity rows are not valid item-page cursors.
- Zero remains the initial-page sentinel. Existing valid v1 request and response fields are unchanged.

### Regression coverage

Feature (SQLite) and PostgreSQL integration tests exercise foreign-owner cursors whose numeric values exceed the current owner's available rows, unknown/high values, wrong Playlist entity cursors, out-of-window cursors, and the valid zero-cursor initial page. Existing same-owner 200-row pagination and pinned until_revision tests remain in place.

### Compatibility and known limitation

Invalid non-zero cursors now receive explicit full-resync recovery instead of a successful incomplete page. v1 numeric cursors are not cryptographically signed. If a foreign cursor number coincidentally identifies a valid row in the target owner's same stream and revision window, the server cannot infer its origin from an integer alone. The approved signed opaque v2 cursor is needed to bind owner/domain/device/snapshot claims and remove this ambiguity.

D4 bounded-pull runtime and its stable snapshot mechanism are not implemented in this slice. CI for this D2 commit is pending until all four exact-SHA gates complete.
