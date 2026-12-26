# Upload-only synchronization API contract — 2026-12-26

**Status:** Implementation prepared; backend CI is pending.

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

## Verification

Feature coverage is added for bookmark, recently-watched, wellness, playlist, and account-state upload-only contracts, including assertions that remote union/snapshot/change-stream payloads are absent. The backend CI result must be recorded here after the main-branch workflow completes.
