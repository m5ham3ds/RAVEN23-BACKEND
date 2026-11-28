# Phase12A — Private Media Backend Synthetic Acceptance Report

**Date:** 2026-11-29  
**Workstream status:** COMPLETE — provider-neutral Backend synthetic acceptance only  
**Overall Phase12A status:** IN_PROGRESS  
**Accepted code SHA:** `e17d2d0ee1735eed3ec86f8f3e465c1b534383d9`  
**Branch:** `main`  
**Repository:** `m5ham3ds/RAVEN23-BACKEND`

## 1. Scope accepted

This report closes the Backend-only synthetic private-media inventory/copy/integrity workstream. It does not close Phase12A overall and does not approve a real source/target transfer.

The accepted implementation provides:

- A complete metadata manifest builder and bounded batch output with deterministic owner mapping and validation of keys, identifiers, MIME/purpose/extension, timestamps, expected size and SHA-256.
- Manifest validation that rejects unknown/private fields and aggregate-only evidence reports.
- A migration verifier that reconciles complete metadata/object-key inventories and copies bounded batches using explicitly injected source and destination adapters.
- Preflight of source bytes, destination collision/idempotency checks, destination write/read-back, byte-length and SHA-256 verification. Source objects are never deleted by the verifier.
- A durable PostgreSQL migration journal and ordered upsert/delete events, captured with metadata writes/deletes. Snapshot and delta capture checks the delete queue, cursor/revision continuity, and ordered event replay.
- S3-compatible storage contract and migration-copy verification against disposable S3Mock.

## 2. Commits

The PostgreSQL journal coverage was added and stabilized incrementally:

- `79b69f9cd0a7e87ee89f30fe695f78ce740da963` — initial PostgreSQL snapshot/delta and rollback integration tests.
- `a2afa21c6d96160d1927ff290cb1f1675007fb55` — made revision assertions relative to the actual journal high-water mark and aligned test locking with owner → journal → media order.
- `e17d2d0ee1735eed3ec86f8f3e465c1b534383d9` — corrected the test to assert the actual `to_revision` delta report field. This is the accepted test SHA.

The new integration test file is `tests/Integration/PostgresPrivateMediaMigrationJournalTest.php`. It verifies ordered upload/delete events, pending deletion queue status, private fake-destination replay with byte-length/SHA-256 validation, and rollback of journal revision/events with the surrounding metadata transaction.

## 3. CI acceptance on the exact code SHA

All four required workflows completed successfully on `e17d2d0ee1735eed3ec86f8f3e465c1b534383d9`:

| Gate | Run | Result |
|---|---:|---|
| Docker validation | [#705](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/46202801788) | SUCCESS |
| Pint changed-PHP formatting | [#449](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/46202801735) | SUCCESS |
| Authentication regression | [#327](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/46202801789) | SUCCESS |
| Security scans | [#451](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/46202801743) | SUCCESS |

Docker #705 step evidence:

- Production image build and SQLite Feature suite: 178 passed, 1,945 assertions.
- PostgreSQL Integration suite: 33 passed, 587 assertions. The two S3-specific cases are skipped in this PostgreSQL-only invocation and run separately against S3Mock.
- `PostgresPrivateMediaMigrationJournalTest`: both tests passed:
  - `postgresql snapshot and delta preserve ordered upload and delete events`
  - `postgresql journal revision and event roll back with the metadata transaction`
- S3Mock object-storage contract and migration copy/read-back: 2 passed, 15 assertions.
- Restricted PostgreSQL application/migration roles, migration execution, and application-role privilege restrictions: passed.
- Encrypted synthetic PostgreSQL backup/restore: passed.
- Full-schema PostgreSQL backup/restore: passed.
- One-off migration role, non-root HTTP runtime, liveness/readiness and PHP asset rejection: passed.
- Isolated rollback rehearsal: passed.
- SHA-bound current/rollback image provenance and SBOM packaging: passed.

Pint #449 passed changed-PHP formatting and uploaded its result. Authentication #327 passed SQLite and restricted-PostgreSQL lifecycle checks. Security #451 passed Gitleaks, source filesystem checks, production-image scan, and the fixable HIGH/CRITICAL policy gate.

## 4. Backup/restore evidence

Docker #705 uploaded aggregate-only CI evidence in artifact #15286198407, retained until 2026-12-28:

- Synthetic backup/restore: 3 account rows, 4 media rows and 2 event rows; AES-256-CBC with PBKDF2-HMAC-SHA256 (200,000 iterations); encrypted archive/decrypted-payload checksum round-trip matched; separate disposable target matched source content and schema.
- Full-schema restore: 24 migration files and ledger rows, 36 public tables and 22 PostgreSQL sequences; constraints/indexes/schema manifests, per-table row counts/content fingerprints, and sequence `last_value/is_called` matched.
- Evidence confirms production database/secrets/data were not used, cutover was not performed, temporary databases were dropped, and row values were not included in the artifact.

## 5. Release and rollback evidence

The Docker workflow's trusted-main signing job also completed successfully:

- Tested image SLSA build provenance and SBOM attestations signed.
- Previous known-good rollback image SLSA provenance and SBOM attestations signed.
- Immutable release manifest generated and signed.
- Bundle checksums finalized and verified.
- Release/rollback evidence artifact #15285884595 uploaded successfully (564,187,867 bytes; retained until 2026-12-28).

The isolated traffic rehearsal recorded current HTTP 200 → simulated candidate failure HTTP 502 → rollback HTTP 200. Containers ran non-root; readiness without a database returned 503 as expected. No registry push, deployment, production database, or production secrets were used.

## 6. Safety boundary — not performed

This workstream did **not**:

- list, measure, read, copy, restore or delete any live production media object;
- identify the active production disk or provider;
- select an S3 provider, bucket, region, retention, lifecycle or at-rest encryption policy;
- access production DBs, credentials, secrets or user data;
- switch the active disk, perform cutover, deploy, push an image to a registry, or clean source objects.

S3Mock used a disposable local CI endpoint and synthetic bucket `raven23-ci`. PostgreSQL rehearsals used disposable GitHub Actions service databases, synthetic data, and temporary source/target databases that were dropped after the rehearsal.

## 7. Next permitted work

The Backend private-media synthetic workstream is complete. **Overall Phase12A remains IN_PROGRESS** because the following provider-neutral device/client acceptance work is still open:

- confirmed and pending guest playlist merge/import, including source/share metadata;
- bookmark known/deletion journals and cursor/checkpoint transfer;
- cross-store owner re-key across the six SQLite stores and SharedPreferences journals;
- legacy Firebase UID → Laravel user ID re-key, durable retry state, and exchange contract acceptance.

Those client-side items belong to the Flutter repository `m5ham3ds/RAVEN23`, while the Backend Firebase exchange route/UID mapping remains a separate design/dependency item. This report does not claim those requirements are implemented or tested.

Phase12B real source/target DB+object backup/restore and Phase12C production delta/cutover/hypercare remain WAITING_EXTERNAL/OWNER_APPROVAL under D-050/D-051. Phase13B remains blocked until Phase12 is COMPLETE and its separate approvals are granted.
