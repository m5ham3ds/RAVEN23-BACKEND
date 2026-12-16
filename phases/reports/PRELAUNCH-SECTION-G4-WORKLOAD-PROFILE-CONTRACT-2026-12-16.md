# G4 — Workload-profile contract and owner-input template

**Date:** 16 December 2026  
**State:** PROFILE TEMPLATE + VALIDATOR ACCEPTED / CAPACITY EXECUTION DEFERRED UNTIL DISPOSABLE STAGING BASELINE  
**Base repository HEAD:** `82fbdc710aee313cbeb9cd1130aa62a15d166794`  
**Scope:** Backend phases/documentation only. No benchmark or load test was run.

## Purpose

G4's static readiness audit identified missing owner-approved arrival rates, queue mix, worker concurrency/ramp, synthetic job shape, run duration, acceptance bounds, resource ceilings and cost cap. The G3 P99 extension is now accepted on code SHA `1767f10625b90af26048863eb82fe8b62b1ed34d`, so the missing G4 workload contract can be represented without selecting values.

## Deliverables

- `phases/workload-profiles/QUEUE-CAPACITY-PROFILE-SCHEMA-2026-12-16.json`: machine-readable profile structure. Drafts may contain nulls; profiles marked approved require owner approval, a disposable target, complete workload values, acceptance limits and resource ceilings.
- `phases/workload-profiles/QUEUE-CAPACITY-PROFILE-TEMPLATE-2026-12-16.json`: blank draft with every numeric value null and queue/worker arrays empty.
- `phases/workload-profiles/README.md`: field definitions and safety requirements.

## Workload fields captured

- Target type, database identity/disposability, PostgreSQL major version, region and run-cost cap.
- Average/peak arrival rate and mix by queue.
- Shared/dedicated worker pools, baseline/steady/peak counts and ramp steps.
- Synthetic payload distribution, work type, execution duration distribution, scheduled-delay/retry/failure fractions.
- Warm-up, steady-state, burst, drain, repetitions and wall-clock maximum.
- Throughput, per-queue P50/P95/P99, oldest due-pending age, error/retry, backlog and drain acceptance bounds.
- Worker and PostgreSQL CPU/memory/connection ceilings and pre-defined abort conditions.
- Owner identity, UTC approval time and approval reference.

## Safety

The template fixes these controls: synthetic jobs only, no real user data, no external Mail/Push delivery and no production database. A `mail` or `push` queue label may only carry a dedicated synthetic benchmark job; it must not dispatch real delivery jobs.

## Verification and disposition

- The profile template and schema JSON were parsed successfully before commit.
- No numeric workload target, SLO, concurrency value, resource cap or budget was invented.
- No runner, database resource, provider, secret, production database, external delivery or deployment was created.
- **G4 preparation:** COMPLETE.
- **G4 capacity execution:** `DEFERRED_UNTIL_DISPOSABLE_STAGING_BASELINE`. Do not ask the owner to invent workload values before Backend has been started as a service. First create an independently approved disposable non-production environment, start the service and collect a measured baseline; derive/approve the profile only afterwards.


## 4. G4 profile validator and correct sequencing — 16 December 2026

- **Accepted code SHA:** `8173147ef5994ed6b2424f8bf48afc838d840bae`; Docker #861, Security #607, Authentication #483 and Pint #605 all SUCCESS.
- Added `app/Services/QueueCapacityProfileValidator.php`, `app/Console/Commands/ValidateQueueCapacityProfile.php`, and `tests/Feature/QueueCapacityProfileValidationTest.php` with a packaged draft fixture in `tests/Fixtures/queue-capacity-profile-draft.json`.
- Command: `php artisan queue:capacity-profile:validate phases/workload-profiles/QUEUE-CAPACITY-PROFILE-TEMPLATE-2026-12-16.json --json`.
- Validation tests prove: blank draft is valid; incomplete approved profile is rejected; production DB/real data/real Mail/Push/non-synthetic safety flags cannot be enabled; approved queue mix must total 100% (0.01 tolerance); paths outside the repository are rejected.
- The command is a JSON validator only. It never opens a database, pushes a job, starts a worker, or executes a benchmark; output includes `benchmark_started=false` and `execution_authorized=false`.
- CI totals on the accepted SHA: SQLite Feature 220/2,437 assertions; PostgreSQL 44/732 (two optional S3 skips); S3Mock 2/13; Authentication SQLite 27/231 and PostgreSQL 4/99. Security scan Clean; signed current/rollback SLSA and SBOM plus immutable release manifest; bundle artifact `16955195575`.
- An initial CI failure was corrected: test fixtures now live under `tests/Fixtures` because Docker test images do not include documentation under `phases`; Laravel draft arrays use `present|array`, while approved-profile rules still require non-empty arrays. All four gates passed after correction.
- **Important sequencing correction:** owner workload approval is not a prerequisite to continue current code development and should not be requested before the first staging baseline. Capacity execution is deferred until Backend has been started in a disposable non-production environment and the first measured service/resource baseline exists.
