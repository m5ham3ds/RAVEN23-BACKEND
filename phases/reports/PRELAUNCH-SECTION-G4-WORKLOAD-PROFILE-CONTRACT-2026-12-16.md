# G4 — Workload-profile contract and owner-input template

**Date:** 16 December 2026  
**State:** PREPARATION ACCEPTED / CAPACITY EXECUTION WAITING OWNER PROFILE  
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
- **G4 capacity execution:** `WAITING_WORKLOAD_PROFILE_AND_OWNER_APPROVAL`. The next technical slice after owner profile approval is the isolated synthetic benchmark runner and its safety/measurement tests; only after those pass may the actual controlled run be considered.
