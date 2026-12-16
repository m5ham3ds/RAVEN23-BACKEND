# G4 queue-capacity workload profile

This directory contains the machine-readable owner-input contract for the Phase13 G4 capacity exercise.

## Files

- `QUEUE-CAPACITY-PROFILE-TEMPLATE-2026-12-16.json`: blank draft. Every numeric workload, acceptance and resource value is intentionally `null`; queue and worker arrays are intentionally empty.
- `QUEUE-CAPACITY-PROFILE-SCHEMA-2026-12-16.json`: structural schema. A `draft` profile may contain null/empty placeholders. A profile marked `approved` must satisfy the schema's approval, target, workload, run-shape, acceptance and resource requirements.

## Required owner inputs

1. **Target:** disposable PostgreSQL database or separately approved staging target, database identity, PostgreSQL major version, region if applicable, and explicit run-cost cap.
2. **Queue arrival profile:** average and peak jobs/second plus mix percentage for every queue. Mix percentages must total 100% (allowing only documented rounding).
3. **Worker pools:** shared/dedicated queue assignment, baseline/steady/peak process counts and every ramp step.
4. **Synthetic job shape:** payload-size P50/P95/max, execution-duration P50/P95/P99, CPU/I/O/database shape, scheduled-delay share, retry share and failure share.
5. **Run shape:** warm-up, steady-state, burst, drain timeout, repetitions and maximum wall-clock duration.
6. **Acceptance bounds:** minimum throughput, per-queue enqueue-age and execution-duration P50/P95/P99 maxima, oldest due-pending age, failure/retry fractions, backlog growth and drain-recovery time.
7. **Resource ceilings and abort conditions:** worker process/CPU/memory limits, PostgreSQL connections/CPU/memory, cost cap, failure/backlog thresholds and wall-clock cutoff.
8. **Approval:** owner identity, UTC approval timestamp and a stable approval reference.

## Non-negotiable safety boundary

- Keep `profile_status` at `draft` until every required field is completed and the owner explicitly approves it.
- The target database must be disposable; production database permission is fixed to false.
- Use synthetic jobs and synthetic payloads only. No real notification outbox rows, user data, real Mail/Push transport or external sender.
- A queue named `mail` or `push` in a workload profile is only a queue-label for a synthetic benchmark job; it must never instantiate a real mail or push delivery job.
- Define abort ceilings before the run. Stop as soon as any approved ceiling is crossed.
- Do not treat a completed profile as proof of capacity. A separate harness review, controlled execution, results report and CI acceptance are required.

## Current disposition

The template/schema are preparation artifacts, not an approved profile and not a benchmark runner. No profile values have been chosen on the owner's behalf. G4 actual capacity execution remains `WAITING_WORKLOAD_PROFILE_AND_OWNER_APPROVAL`.
