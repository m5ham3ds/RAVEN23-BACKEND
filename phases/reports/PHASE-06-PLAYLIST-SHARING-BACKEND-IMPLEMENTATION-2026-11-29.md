# Phase06 follow-up — Backend playlist sharing implementation

**Date:** 29 November 2026
**Repository:** `m5ham3ds/RAVEN23-BACKEND`
**Sole branch:** `main`
**Implementation/contract SHA:** `00f809bbad92c6a0709e159802cd8db0bd0c05b5`
**Status:** Backend public/private playlist sharing implemented and CI-verified; playlist import remains open.

## 1. Why this follow-up was needed

The Flutter repository had a concrete playlist-sharing contract (`PUT playlists/{id}/sharing`, `GET shared-lists/{code}`), but the Backend previously implemented only `POST /sync/playlists`. The Phase12A/Phase06 inventories therefore recorded a sharing gap. This follow-up closes the Backend share/read portion without changing the original Phase06 completion report or the Flutter repository.

## 2. Implemented API

| Method | Route | Authentication | Behavior |
|---|---|---|---|
| PUT | `/api/v1/playlists/{playlist}/sharing` | Sanctum bearer; owner only | Switch one owned playlist between private and public. |
| GET | `/api/v1/shared-lists/{code}` | Public; rate-limited | Read a list only while `is_public=true`. |

- A share code follows `fq-[A-Z0-9]{10}`, is unique, and remains stored when the owner makes a list private. Re-enabling the list restores the same share link.
- Unknown codes and private codes are indistinguishable to readers and return the same `404 list_not_found` response.
- The public response returns list display information and ordered media items, not account IDs or the private playlist UUID. The response uses `Cache-Control: no-store` so revocation is not masked by intermediary caching.
- The URL base is controlled by `RAVEN23_PUBLIC_PLAYLIST_URL_BASE`, defaulting to the client's current `https://flix.quest/list` share path. It is configured separately from the API/server hostname to preserve host portability.
- Repeating a request with the current visibility is idempotent. A real visibility transition increments playlist version/revision and appends an event to `user_playlist_changes`, making it available through the existing playlist sync stream.

## 3. Schema and API contract

- Migration `2026_11_29_000021_add_public_sharing_to_user_playlists.php` adds `user_playlists.is_public` with default `false` and nullable unique `share_code`. The migration is additive and its down path does not discard share-link identity.
- `PlaylistSyncController::playlistPayload()` now includes `share_code`, `visibility`, and `share_url`, so full/delta sync preserves public/private state.
- `routes/api.php`, `contracts/api-v1.json`, `contracts/API-V1.md`, and `tests/Feature/ApiV1ContractTest.php` are synchronized. The manifest now contains 41 route/method/auth records (up from 39).

## 4. Tests and repair made during validation

- `tests/Feature/PlaylistSharingTest.php` covers owner authorization, public read, privacy-safe 404 behavior, stable code after revoke/re-enable, item payload, and synchronization revisions.
- `tests/Integration/PostgresPlaylistSyncTest.php` covers PostgreSQL owner scoping, public read, and revocation.
- The first CI attempt exposed a test-helper issue: a valid Authorization header from a prior request persisted into the next unauthenticated request. The application correctly returned owner-scoped 404; the test was corrected to send an explicitly invalid bearer token. No authorization bypass or security scanner finding was present.

## 5. CI evidence on the exact implementation/contract SHA

| Gate | Run | Result |
|---|---:|---|
| Docker Validation | [#716](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/46286274306) | SUCCESS — validation 31/31, trusted-main signing 17/17, SQLite 181 passed/2,017 assertions; PostgreSQL 34 passed/605 assertions with two S3-specific skips in the PostgreSQL-only invocation; separate S3Mock 2 passed/15 assertions. |
| Security Scans | [#462](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/46286274307) | SUCCESS — Gitleaks, source and dependency scan, production-image scan and blocking fixable HIGH/CRITICAL policy; Trivy image summary Clean. |
| Authentication Regression | [#338](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/46286274364) | SUCCESS — SQLite 22 passed/187 assertions; PostgreSQL 4 passed/99 assertions. |
| Pint Format Report | [#460](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/46286274355) | SUCCESS — changed PHP formatting completed. |

Other Docker evidence on the same SHA: the encrypted synthetic PostgreSQL backup/restore and full-schema restore passed; the application DB role was verified non-admin; the runtime HTTP smoke passed as non-root; isolated rollback proved current candidate HTTP 200 → stopped candidate HTTP 502 → previous known-good HTTP 200. The trusted-main job signed the current and rollback image provenance/SBOM plus the immutable release manifest.

Artifacts:
- Release and rollback evidence bundle: [15319713925](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/46286274306/artifacts/15319713925)
- Synthetic restore evidence: [15320292399](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/46286274306/artifacts/15320292399)
- Release inputs: [15320198596](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/46286274306/artifacts/15320198596)
- Security reports: [15320755272](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/46286274307/artifacts/15320755272)

## 6. What remains open

- Playlist import remains unimplemented: no start/preview, status, cancel, or commit API; no TMDB/IMDb source resolver, provider key, or external integration was added.
- Flutter local merge must still preserve confirmed playlists/items and share/source metadata when moving guest ownership. Bookmark known/deletion journals, pending operations, tombstones, consistent snapshot/delta, and cross-store owner re-key remain open in Phase12A.
- Firebase legacy exchange remains design-only pending project/tenant and UID-to-account policy decisions. Never auto-link accounts by email alone.
- Phase12A overall remains IN_PROGRESS. Phase12B/12C and Phase13B remain gated by D-050/D-051 and the required source/target/owner approvals.

## 7. Safety and provider-neutral boundary

No Flutter source was modified. No production database, Firebase/Firestore, secret values, real media objects, real bucket, provider account, paid resource, registry push, deployment, DNS change, cutover, or source cleanup was accessed or performed. The feature does not depend on AWS-specific APIs; the public-link base is a configuration value separate from the API hostname. The successful CI backup/restore and rollback tests are synthetic, not proof of a production provider switch or zero-loss migration.
