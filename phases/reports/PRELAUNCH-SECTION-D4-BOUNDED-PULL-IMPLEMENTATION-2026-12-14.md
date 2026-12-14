# Section D4 — RecentlyWatched bounded-pull implementation

**Date:** 14 December 2026  
**Repository:** `m5ham3ds/RAVEN23-BACKEND`  
**Branch:** `main` only  
**Pre-implementation fully CI-verified SHA:** `690057a6b79c85bf89c450e8958e13c136d96ada`  
**Status:** IMPLEMENTED — CI-ACCEPTED on exact main SHA `63de2a07e94c907905bb7e341884f6bca6170876` (14 December 2026).

## Entry evidence and selected design

The D4 audit found that `user_recent_media` stores mutable current-state rows. A revision ceiling cannot reproduce an overwritten row in a later HTTP page. D1 was subsequently approved under D-058, allowing additive v2 paging while preserving valid v1 requests.

The implementation materializes a per-device snapshot rather than paging the mutable source table.

## Contract

- v2 opt-in with `limit=1..200`; v1 and v2 without `limit` retain their previous behavior.
- Snapshot pins `since_revision`, `snapshot_revision`, `server_time_utc`, full-sync state and retained floor.
- The response includes a maximum of `limit` total media rows, `has_more`, `next_cursor`, `page_limit` and `snapshot_id`.
- Continuation uses a signed cursor and is read-only; uploads are not accepted on continuation requests.
- HMAC cursor claims bind version, domain, authenticated owner, registered device, session, revisions, last keyset marker, page size and issue time.
- Keyset order is `revision, media_type, media_id`; only `limit+1` rows are read per page.
- Replaying a cursor returns the same rows and original server time. Invalid, foreign, tampered, replaced or expired cursors fail closed with HTTP 409 and full-sync required.

## ACK and lifecycle

- ACK is rejected until the final page has been issued.
- After a valid ACK, the snapshot session and row copies are deleted.
- Unacknowledged snapshots expire after 30 minutes; a bounded cleanup command runs every five minutes.
- Cleanup deletes only materialized snapshot data, never source watch history.

## Tests

SQLite Feature tests cover paging, stable snapshot under later writes, cursor replay/tamper, ACK gating and expiry cleanup. PostgreSQL Integration tests cover multi-page materialized reads, stable revision and final-page ACK under the restricted application role.

## Safety and status

No app repo was read or changed; no production database, secrets, provider settings, registry publication, deployment or cutover was touched. D-054 remains in force. The four CI gates for the implementation SHA must pass before D4 is marked accepted or complete.


## Pint formatting correction

The first exact-SHA Pint attempt (`49179864765`) found formatting-only findings in class-attribute separation, compact control structures and extra blank lines. PHP syntax checks passed for all six changed PHP files. These findings are being corrected in a follow-up main commit; the implementation is not marked CI-accepted until all four gates pass on one exact final SHA.


## Second Pint attempt and final formatting scope

Pint run `49180456855` on `31b30ef7a44cb206c6838928df960b42493f4238` still reported `unary_operator_spaces` in the command and controller files. The SQLite Feature file was not included in that formatting-only commit, so this follow-up explicitly touches and normalizes its class ending to include it in the next exact-SHA Pint validation. D4 remains pending exact-SHA four-gate acceptance.


## CI failure analysis and corrective update — 14 December 2026

The exact-head workflows on `b983ba5be96d74501d898bb81dd183c45b270df5` completed as follows:

- Authentication #49181161980: SUCCESS.
- Security #49181161961: SUCCESS.
- Docker #49181162008: FAILURE only at its changed-file Pint validation step. The Docker image and all 196 SQLite Feature tests (2,199 assertions) completed successfully; S3Mock passed. PostgreSQL integration and subsequent rehearsals were skipped because the Pint step is a hard gate.
- Pint #49181161989: FAILURE with two formatting findings: `not_operator_with_successor_space` in the snapshot cleanup command and `whitespace_after_comma_in_array` in the snapshot column list inside the controller.

Both formatting findings have been corrected. In addition, continuation cursors now preserve the original signed `issued_at` claim so replay produces a deterministic successor cursor even when replay occurs in a later second. The snapshot's absolute database expiry remains 30 minutes from creation.

D4 remains pending until Docker, Security, Authentication and Pint all pass on one exact final main SHA, including PostgreSQL integration.


## Second CI failure analysis and corrective update — 14 December 2026

On `cda08f9106c05d82b103d611696353501e82c760`, Security and Authentication passed, while Pint and Docker failed at the changed-file Pint step. SQLite Feature and S3Mock had passed before that gate; PostgreSQL integration was skipped.

The first whitespace correction exposed the configured Laravel Pint rule collision: `not_operator_with_successor_space` and `unary_operator_spaces` are both enabled in the Laravel preset, so forcing a space after `!` merely caused the other fixer to fail. The cleanup command and sync controller now express those same boolean checks positively with `=== false` / a positive predicate, avoiding the contradictory formatting path without changing branch semantics.

The new commit is pending all four exact-SHA CI gates. PostgreSQL integration remains a required acceptance signal and must be observed after the Pint gate passes.


## Source review correction — 14 December 2026

A final source review of the positive-predicate formatting change found that the automated text replacement had prematurely closed the multi-argument `isset()` call after its first three arguments. The resulting source was syntactically invalid, so the in-progress CI run on `609a5c83b36ce7fd8160997f5332e173dc11f07f` is superseded and is not an acceptance candidate. The expression now keeps all seven required cursor claims inside one `isset()` call and checks the result against `false`. Acceptance requires the four CI workflows on the corrected commit.


## Third CI failure analysis and corrective update — 14 December 2026

On `b575afa543d83522af6e759f1e2dbe63314a40ca`, Authentication and Security passed; Docker and Pint failed at the same changed-file Pint step. The only remaining style finding was `blank_line_before_statement` in `RecentlyWatchedSyncController.php`. Runtime image build, SQLite tests and S3Mock completed successfully; Docker skipped PostgreSQL integration and later rehearsal steps because Pint is a hard gate. Added the missing blank line between cursor decoding and claim validation. Re-run all four workflows on the new exact main SHA; D4 stays pending until PostgreSQL integration and all CI gates pass.


## Pint diagnostic instrumentation — 14 December 2026

The last run still reported the truncated `blank_line_before_statement` finding after the preceding spacing attempt. A temporary failure-only diagnostic step now runs the Pint formatter against the ephemeral CI workspace and prints the resulting diff. This is intentionally not a passing validation: the failed `--test` step remains failed. The following source-changing commit triggers the diagnostic so the exact formatter patch can be applied; the temporary workflow step will be removed immediately afterward.


## Exact Pint normalization and diagnostic cleanup — 14 December 2026

The temporary failure-only Pint diagnostic on `b02f1555f445955e9a995009b13dcfe5b8187067` ran the formatter and emitted its actual patch. The remaining `blank_line_before_statement` finding required one blank line before four return statements in these helpers: `snapshotRowsPage`, `serializeSnapshotRow`, `encodeSyncCursor`, and `decodeSyncCursor`. Applied those exact four formatting changes without modifying logic. Removed the temporary diagnostic workflow step in the same commit and restored the ordinary Pint validation workflow. Re-run all four acceptance workflows, including PostgreSQL integration and rehearsal steps after Docker's Pint gate.


## PostgreSQL 18 rehearsal baseline correction — 14 December 2026

Docker #813 on `aea32573cac8648cfeb5bcbe2d7da43b47c84253` passed the FrankenPHP build, 196 SQLite Feature tests / 2,199 assertions, Pint, S3Mock, restricted-role checks, and PostgreSQL integration (39 passed / 683 assertions; two optional S3-only skips), then failed only at the Neon-shaped PostgreSQL 18 rehearsal's stale expected migration file count.

The repository inventory confirms 27 current migration files, including D4 migration `2026_12_14_000023_create_recent_media_sync_snapshots.php`. The synthetic legacy ledger remains unchanged at 9 rows: 8 current migration matches plus one historical orphan. The correct expected result is therefore 19 pending current migrations, 27 current migration ledger rows, and 28 total rows after preserving the one historical row.

Updated the script's migration-count guard, post-migration distinct-current count, final/idempotent total-ledger counts, and terminal summary to 27 / 27 / 28 / 28 / 19 respectively. The legacy fixture and all data-preservation assertions remain unchanged. Acceptance is pending rerun of all four workflows on the corrected exact main SHA.

## Final exact-SHA CI acceptance — 14 December 2026

D4 is accepted on Backend `main` at `63de2a07e94c907905bb7e341884f6bca6170876`. The four required workflows all passed on this exact SHA:

| Gate | Run | Result |
|---|---:|---|
| Docker validation | [#816](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49188199555) | SUCCESS — validation job 32/32; trusted-main signing 17/17 |
| Security scans | [#562](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49188199558) | SUCCESS — 12/12 |
| Pint format validation | [#560](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49188199563) | SUCCESS — 7/7; no PHP files were changed by the final shell/docs correction; Docker strict Pint step passed |
| Authentication regression tests | [#438](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49188199668) | SUCCESS — 12/12 |

### Test and rehearsal evidence

- SQLite Feature suite: **196 passed / 2,199 assertions**.
- PostgreSQL Integration suite: **39 passed / 683 assertions**, with two optional S3-only tests skipped. The separate disposable S3Mock suite passed **2 / 13 assertions**.
- Authentication suite: SQLite **27 passed / 231 assertions**; PostgreSQL **4 passed / 99 assertions**.
- PostgreSQL 18 legacy migration rehearsal: 27 current migration files; the synthetic legacy ledger begins with 9 rows (8 matching current migrations plus one historical orphan). The rehearsal applied **19 pending migrations**, preserved the historical row, and verified the final **28-row ledger**. The second migration invocation reported `Nothing to migrate`.
- Encrypted PostgreSQL backup/restore passed in separate disposable databases: 3 synthetic accounts, 4 media rows and 2 event rows; all 10 constraints (including behavioral CHECK probes) and indexes matched.
- Full-schema restore matched the migration ledger, public table inventory, schema definitions, sequence state, row counts and per-table content fingerprints.
- Restricted application/migration role checks passed; the runtime application role could not create roles/databases or administer schema objects. Non-root HTTP startup/liveness and database-readiness contracts passed.
- Isolated rollback rehearsal passed: current candidate routed HTTP 200, the stopped candidate produced the expected 502, and traffic switched to the prior rollback target which served successfully (post-rollback HTTP 200). This used disposable local containers/proxy only.
- Trusted-main signing completed: SLSA provenance and CycloneDX SBOM attestations for the current image and rollback image; immutable release manifest also signed and verified. Attestation IDs: current provenance `80721913`, current SBOM `80721924`, rollback provenance `80721933`, rollback SBOM `80721944`, signed release manifest `80721957`. Manifest SHA-256: `111c7a8158540cb440cb6b816f0ead3c64a70a71c600b6485357bf9772d5e34c`.
- Release bundle artifact: [`16706779608`](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49188199555/artifacts/16706779608). Synthetic restore evidence artifact: [`16706503736`](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49188199555/artifacts/16706503736).

### Failure resolved during acceptance

Docker #813 on SHA `aea32573cac8648cfeb5bcbe2d7da43b47c84253` failed only because `scripts/postgres-neon-legacy-migration-rehearsal.sh` still expected 26 migration files. The repository contained 27 after D4 migration `2026_12_14_000023_create_recent_media_sync_snapshots.php`. The synthetic fixture was unchanged: 9 starting ledger rows (8 current matches plus one historical orphan). The correct expected result was 19 pending migrations, 27 current migration rows and 28 total rows. After updating the migration-count guard, final/idempotent count assertions and terminal summary, Docker #816 passed the full PostgreSQL 18 rehearsal and subsequent backup/restore, smoke, rollback and signing steps.

### Phase disposition and next gate

D4 is accepted as a Backend-owned implementation slice; it does **not** complete Phase12A overall. The next planned D5 work — a device-wide cross-store write barrier, aggregate-only manifest and durable high-water delta/replay — is owned by the Flutter application repository and remains blocked by D-054. The Firebase exchange/legacy owner mapping still requires explicit project, UID, revocation and account-link decisions. Phase12B/12C and Phase13B remain gated by approved source/target, real backup/restore, cutover and operations approvals.

No Flutter repository was opened or changed. No production database/data/secrets, external provider, registry push, deployment or cutover was accessed or executed.
