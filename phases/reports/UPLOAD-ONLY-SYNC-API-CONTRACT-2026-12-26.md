# Upload-only synchronization API contract — 2026-12-26

**Status:** Backend GitHub Actions CI passed on main commit 48593422f7db8442c6fe00195787dc5165638265; app integration and ARM64 build passed on app commit a8c812207cd2666bc2b410016c8fd5b458080eca. Physical-device acceptance remains pending.

## Contract

The authenticated RAVEN23 client can explicitly request an upload-only operation. In this mode the API accepts owner-scoped local deltas, commits them using the existing domain validation/idempotency rules, and returns an acknowledgement without returning account snapshots or change-stream pages.

## Endpoint behavior

- `POST /api/v1/sync/bookmarks`: `upload_only=true` applies legacy bookmark additions/deletions and returns only a success acknowledgement. It does not return the complete movie/TV union.
- `POST /api/v1/sync/recently-watched`: `sync_contract_version=2` and `upload_only=true` require a registered device-bound session, accept progress rows, and return upload acknowledgements only. The request is rejected if it also supplies a pull cursor/revision or page limit. No device snapshot checkpoint is issued.
- `POST /api/v1/sync/wellness`: upload-only upload batches carry `upload_only=true` and omit `since_revision` / `cursor`. The endpoint returns the upload revision and no session/daily page.
- `POST /api/v1/sync/playlists`: upload-only operation batches return operation receipts and revision only. Pull pagination and cursors are prohibited in the same request.
- `POST /api/v1/sync/account-state`: upload-only writes require `payload`, `base_payload`, `base_revision`, and `operation_id`. The endpoint returns `payload: null`; it never sends the merged account document back to the client.

## Conflict handling

Account-state writes retain the existing optimistic revision and idempotency receipt model. When an upload-only request is based on a stale revision, Laravel merges local additions into the current account document without returning that document. Existing server preferences are preserved when a concurrent change cannot be resolved safely; missing remote fields can still be filled by the local snapshot. Search history is merged as a deduplicated union, and manga entries are reconciled by identity/update timestamp.

## Security and data integrity

- Every write remains scoped to the authenticated account.
- Existing request validation, document-size limits, credential/device-local-field exclusions, and per-domain constraints remain active.
- Operation IDs and existing upload receipts preserve retry safety.
- The client receives no remote content in an upload-only acknowledgement.
- Acknowledging a request must not advance a pull cursor or device snapshot checkpoint.

## Verification — 26 December 2026

The feature coverage for bookmark, recently-watched, wellness, playlist, and account-state upload-only contracts passed in the backend CI pipeline.

- Portable Docker runtime and feature suite: workflow run 51989603129 — **success**. This includes SQLite tests, restricted-role PostgreSQL auth/media-sync suites, PostgreSQL 18 migration/ledger rehearsal, encrypted backup and restore, database-role restrictions, non-root runtime/liveness/readiness, S3Mock compatibility, and isolated rollback rehearsal.
- Security scans: workflow run 51989603127 — **success**, including production-image OS/Composer scans and the HIGH/CRITICAL policy.
- Authentication regression: workflow run 51989603130 — **success**.
- Laravel Pint: workflow run 51989603068 — **success**.
- Release and rollback image archives received signed SLSA build-provenance and SBOM attestations. The final release bundle is tied to commit 48593422f7db8442c6fe00195787dc5165638265.

## Security dependency and rollback compatibility

The backend Composer lock was moved from nesbot/carbon 3.15.2 to the security-fixed 3.17.0 release, with composer.json constrained to ^3.17 and the exact upstream source reference recorded in composer.lock. The rollback rehearsal was updated to normalize only this reviewed Carbon constraint when comparing historical and current Composer manifests; any other manifest difference still fails closed. The isolated rollback rehearsal passed.

## Client integration and remaining acceptance

The app's scheduled path sends upload-only requests and does not consume account snapshots/change streams. The Android Release APK and Media3/offline-download CI gates passed on app main commit a8c812207cd2666bc2b410016c8fd5b458080eca.

Physical-device acceptance remains required: verify once-only upload on initial eligibility, no upload on repeated reopen before 12 hours, no remote download or account-data hydration during this scheduled pass, and correct upload timing after the 12-hour window. No physical-device pass is claimed by CI alone.
