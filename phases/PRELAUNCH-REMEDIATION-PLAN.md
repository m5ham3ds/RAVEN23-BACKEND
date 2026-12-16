
## 25. G3 — P99 queue-attempt percentiles accepted — 16 December 2026

- **Accepted code SHA:** `1767f10625b90af26048863eb82fe8b62b1ed34d`; **fully CI-verified documentation SHA:** `82fbdc710aee313cbeb9cd1130aa62a15d166794`.
- `queue-workers:status --json` adds `first_attempt_enqueue_age_p99_ms` and `execution_duration_p99_ms` using the existing nearest-rank helper and bounded sample set. Existing P50/P95 keys, first-attempt/retry semantics and output redaction remain unchanged.
- No migration, database schema, API route, provider, secret, worker setting, external send, monitoring destination or production resource changed.
- **Code SHA gates:** Docker #851 SUCCESS; Security #597 SUCCESS; Authentication #473 SUCCESS (SQLite 27/231 and PostgreSQL 4/99); Pint #595 SUCCESS.
- **Docker #851 evidence:** SQLite Feature 214/2,373 assertions; PostgreSQL Integration 44/732 assertions with two optional S3-only skips; S3Mock 2/13; PostgreSQL 18 synthetic legacy rehearsal, encrypted/full-schema backup/restore, isolated traffic rollback and tested-image release inputs all passed. Security reported zero findings; Pint passed the changed PHP files.
- Documentation SHA `82fbdc710aee313cbeb9cd1130aa62a15d166794` also passed Docker #852, Security #598, Authentication #474 and Pint #596.
- **Disposition:** G3 P99 measurement extension ACCEPTED. It is telemetry readiness, not a capacity certification, throughput result or SLO.

## 26. G4 — machine-readable workload profile contract prepared — 16 December 2026

- Added `phases/workload-profiles/QUEUE-CAPACITY-PROFILE-TEMPLATE-2026-12-16.json` and its usage guide. The template contains explicit nulls and empty arrays; it deliberately invents no rate, concurrency, job duration, SLO or budget.
- The profile separates target/environment approval, per-queue average/peak arrival rates and mix, worker pools/ramp, synthetic job shape, test/run shape, acceptance bounds, resource ceilings and abort conditions.
- Safety requirements are fixed in the template: synthetic jobs only; no real user data, real Mail/Push delivery or production database.
- This deliverable defines the owner-input contract only. It does not execute a benchmark and is not an approved workload profile.
- **Disposition:** G4 static readiness COMPLETE; actual capacity execution remains WAITING_WORKLOAD_PROFILE_AND_OWNER_APPROVAL. A controlled benchmark runner and execution must be validated against a completed, approved profile before capacity results can be claimed.
- Files: `workload-profiles/README.md`, `workload-profiles/QUEUE-CAPACITY-PROFILE-TEMPLATE-2026-12-16.json`, `workload-profiles/QUEUE-CAPACITY-PROFILE-SCHEMA-2026-12-16.json`, `reports/PRELAUNCH-SECTION-G4-WORKLOAD-PROFILE-CONTRACT-2026-12-16.md`.
