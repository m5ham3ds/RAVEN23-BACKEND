# Section D4 — CI acceptance and PostgreSQL 18 rehearsal close-out

**Date:** 14 December 2026  
**Repository:** `m5ham3ds/RAVEN23-BACKEND`  
**Branch:** `main` only  
**Accepted implementation SHA:** `63de2a07e94c907905bb7e341884f6bca6170876`  
**Disposition:** D4 Backend implementation and exact-SHA CI acceptance COMPLETE; Phase12A overall remains IN_PROGRESS.

## 1. Exact-SHA CI matrix

All four required workflows passed on the accepted SHA:

| Gate | Run | Result |
|---|---:|---|
| Docker validation | [#816](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49188199555) | SUCCESS — validation job 32/32, trusted-main signing job 17/17 |
| Security scans | [#562](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49188199558) | SUCCESS — 12/12 |
| Pint format validation | [#560](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49188199563) | SUCCESS — 7/7 |
| Authentication regression | [#438](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49188199668) | SUCCESS — 12/12 |

Docker also completed the trusted-main release evidence job. No workflow failure remained on the accepted SHA.

## 2. Test evidence

- SQLite Feature: **196 passed / 2,199 assertions**.
- PostgreSQL Integration: **39 passed / 683 assertions**, with two optional S3-only tests skipped because S3 compatibility is validated separately.
- Disposable S3Mock: **2 passed / 13 assertions**.
- Authentication: SQLite **27 passed / 231 assertions**; PostgreSQL **4 passed / 99 assertions**.
- D4 RecentlyWatched paging tests passed in both SQLite Feature and PostgreSQL Integration suites, including bounded pages, stable materialized snapshot under later writes, cursor replay/tamper rejection, final-page ACK gate and expired-session cleanup.

## 3. PostgreSQL 18 synthetic legacy rehearsal correction

The first complete D4 Docker attempt on `aea32573cac8648cfeb5bcbe2d7da43b47c84253` failed only because `scripts/postgres-neon-legacy-migration-rehearsal.sh` still expected 26 migration files. The repository actually contained 27 after D4 migration `2026_12_14_000023_create_recent_media_sync_snapshots.php`.

The synthetic legacy fixture was correct and unchanged: 9 starting migration ledger rows, consisting of 8 matches to current files plus one historical orphan. Therefore the correct expected result for 27 current migrations is 19 pending migrations, 27 current migration rows, and 28 total ledger rows. The guard, final/idempotent counts and terminal summary were updated accordingly.

Docker #816 passed the corrected rehearsal:
- 19 pending migrations were applied.
- The one historical ledger row remained preserved.
- Existing synthetic account, device, Sanctum token/session, cache and queued-job records were retained.
- A second migrate pass returned `Nothing to migrate`.
- Final ledger expectations (27 current + 1 historical = 28 total) passed.

## 4. Restore and rollback evidence

- Encrypted backup/restore used separate disposable PostgreSQL databases and synthetic data only: 3 account rows, 4 media rows, 2 event rows; 10 constraints including behavioral CHECK probes and all expected indexes matched.
- Full-schema restore matched migration ledger, public table inventory, schema definitions, sequence state, row counts and per-table content fingerprints.
- Restricted PostgreSQL role checks passed; the runtime application role could not create roles/databases or administer schema objects.
- Non-root HTTP startup, liveness independent of DB availability and readiness behavior passed.
- Isolated rollback rehearsal proved candidate HTTP 200, stopped-candidate HTTP 502, and successful traffic switch to rollback target with HTTP 200 after the switch.

## 5. Trusted-main release evidence

Docker's trusted-main job completed 17/17 steps. It validated exact source SHA, current and rollback archives, hashes, CycloneDX SBOMs and rollback evidence, then signed:

| Attestation | ID |
|---|---:|
| Current image SLSA provenance | [80721913](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/80721913) |
| Current image SBOM | [80721924](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/80721924) |
| Rollback image SLSA provenance | [80721933](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/80721933) |
| Rollback image SBOM | [80721944](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/80721944) |
| Signed immutable release manifest | [80721957](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/80721957) |

The manifest SHA-256 is `111c7a8158540cb440cb6b816f0ead3c64a70a71c600b6485357bf9772d5e34c`.

Artifacts:
- [Signed release and rollback bundle — 16706779608](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49188199555/artifacts/16706779608)
- [Synthetic restore report — 16706503736](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49188199555/artifacts/16706503736)

No registry publication, deployment or cutover took place.

## 6. Phase disposition and next gate

D4 is accepted as a Backend-owned implementation slice. The wider Phase12A remains IN_PROGRESS because device-wide cross-store barrier/manifest/delta and legacy owner re-key acceptance remain outstanding.

The next planned D5 slice concerns Flutter local SQLite/SharedPreferences stores and remains blocked by D-054. No access or change to `m5ham3ds/RAVEN23` is authorized by the current Backend-only scope. Firebase identity exchange still requires explicit project, UID, revocation and account-link decisions. Phase12B/12C and Phase13B remain externally/owner gated until a real source/target, approved backup/restore, cutover and operations plan exist.

No production data/database, secrets, external providers, deployment or live migration were accessed or modified.
## Documentation-only Gitleaks finding and correction — 14 December 2026

The Security #563 run on documentation SHA `15b0c98bd3ecfc6c41c96a77c0cb6681c0c10cb6` stopped at Gitleaks. Its uploaded report contained one `generic-api-key` finding in `phases/README.md` line 6: the label text `API code-contract SHA` followed by the public Git commit SHA. This is a repository revision identifier, not an API credential or service secret.

Corrected the prose label to `D4 implementation/contract revision`. No Gitleaks suppression, allowlist, or secret-scanner rule change was introduced. Security must be rerun on the corrected main SHA; D4's implementation acceptance remains supported by the already-green four gates on the D4 code SHA `63de2a07e94c907905bb7e341884f6bca6170876`.