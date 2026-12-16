# G2/G3 real worker lifecycle and G4 profile validator acceptance

**Date:** 16 December 2026  
**Accepted Backend SHA:** `8173147ef5994ed6b2424f8bf48afc838d840bae`  
**Repository:** `m5ham3ds/RAVEN23-BACKEND` — `main` only  
**Disposition:** REAL WORKER TELEMETRY TESTS + G4 PROFILE VALIDATOR ACCEPTED / CAPACITY EXECUTION DEFERRED UNTIL DISPOSABLE STAGING BASELINE

## 1. Scope

This slice strengthens the evidence for provider-neutral queue telemetry and prepares a safe G4 workload-profile validation surface. It does not start the Backend as a deployed service, create a staging resource, or perform a capacity/load benchmark.

## 2. Real worker lifecycle acceptance

- Added a no-op synthetic queue job in `tests/Fixtures/SyntheticTelemetryQueueJob.php`.
- `QueuedNotificationsTest` runs a real database queue worker with `queue:work --stop-when-empty`, allowing Laravel daemon lifecycle hooks to run. The earlier `--once` test approach was rejected because it does not exercise the daemon lifecycle events used by the heartbeat.
- Success-path assertions verify queue row removal, worker heartbeat, configured queue, success/failure counters, first-attempt enqueue age, execution duration, outcome and aggregate status percentiles.
- Failure-path assertions verify terminal failed-job behavior, heartbeat failure counter, failed attempt metric and aggregate failed counts.
- Status output is checked not to include the synthetic job class, job IDs, user IDs or payload content.
- All jobs are synthetic no-op fixtures. No real notification transport, Mail, Push, user record or production queue is used.

## 3. G4 profile validator

- Added `QueueCapacityProfileValidator`, the Artisan command `queue:capacity-profile:validate {path} {--json}`, a feature test suite and a packaged draft fixture.
- Example:
  ```sh
  php artisan queue:capacity-profile:validate phases/workload-profiles/QUEUE-CAPACITY-PROFILE-TEMPLATE-2026-12-16.json --json
  ```
- `draft` accepts the intentionally blank numeric values and empty queue/worker/job/per-queue arrays. It remains a draft and does not authorize execution.
- `approved` requires complete owner identity/timestamp/reference, disposable PostgreSQL target, arrival rates and 100% queue mix (0.01 percentage-point tolerance), worker pools, job shapes, run shape, acceptance bounds, resource ceilings, budget and abort conditions.
- The fixed safety boundary is enforced: synthetic jobs only; real user data false; external Mail false; external Push false; production database false.
- Repository-relative path traversal is rejected. Output explicitly states `benchmark_started=false` and `execution_authorized=false`; the command never connects to a DB, dispatches a queue job, starts a worker or runs a benchmark.
- Tests cover blank draft, incomplete approved profile, safety-boundary tampering, queue-mix mismatch and path traversal.

## 4. CI acceptance

All gates passed on the exact accepted SHA:

| Gate | Run | Result |
|---|---:|---|
| Docker Validation | #861 | SUCCESS |
| Security Scans | #607 | SUCCESS |
| Authentication Regression | #483 | SUCCESS |
| Pint Format | #605 | SUCCESS |

Detailed test evidence:

- SQLite Feature: 220 passed / 2,437 assertions.
- PostgreSQL Integration: 44 passed / 732 assertions; two optional S3-only tests skipped.
- S3Mock: 2 passed / 13 assertions.
- Authentication: SQLite 27 passed / 231 assertions; PostgreSQL 4 passed / 99 assertions.
- Security: Gitleaks and Trivy passed; production image reported Clean (no security findings).
- Docker additionally passed PostgreSQL 18 synthetic legacy migration rehearsal (22 pending migrations applied, one historical ledger row preserved), encrypted backup/restore, full-schema backup/restore, non-root runtime readiness and isolated loopback rollback.

Release evidence:

- Release bundle artifact: `16955195575`.
- Unsigned release inputs: `16955302119`.
- Synthetic restore report: `16953368931`.
- Current image SLSA provenance: <https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/81989642>.
- Current image SBOM: <https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/81989655>.
- Rollback image SLSA provenance: <https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/81989672>.
- Rollback image SBOM: <https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/81989694>.
- Signed immutable release manifest: <https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/81989713>.

## 5. CI failure diagnosis and correction

Earlier CI runs were not accepted:

1. Test image omitted the docs-only `phases/` directory, while feature tests initially attempted to read the draft from that directory. The JSON was moved to a test fixture under `tests/Fixtures`, which is included by the test image.
2. Tests were changed to call Artisan directly so they can assert both exit code and machine-readable output.
3. Laravel's `required|array` treats an empty array as empty/missing. Draft arrays are now validated as `present|array`; approved-profile rules continue to require non-empty queue/workload arrays via `min:1`.

The corrected commit passed all four CI gates on one SHA. No code shortcut or broad test suppression was used.

## 6. G4 execution sequence and boundaries

The owner does **not** need to populate the profile before Backend has run as a service. A queue rate, worker count, resource ceiling or spend cap guessed before a real service baseline would be an unsupported assumption.

The next G4 execution sequence is:

1. Obtain separate approval for a disposable, non-production staging environment.
2. Start Backend there; verify health/readiness, DB connectivity and queue-worker startup.
3. Collect a small, controlled startup/resource/service baseline.
4. Derive candidate workload values from that baseline and real product requirements.
5. Review and approve the completed profile.
6. Implement and validate an isolated synthetic benchmark runner.
7. Only after those steps, consider a bounded controlled capacity test.

**Deferred state:** `DEFERRED_UNTIL_DISPOSABLE_STAGING_BASELINE`.

No load test was run. No actual deployment or staging resource was created. No production DB/data, provider, secret, external Mail/Push delivery, registry push, deployment, cutover or access to `m5ham3ds/RAVEN23` occurred.
