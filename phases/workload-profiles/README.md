# G4 queue-capacity workload profile

This directory contains the machine-readable owner-input contract and a safe validation command for the Phase13 G4 capacity exercise.

## Files

- `QUEUE-CAPACITY-PROFILE-TEMPLATE-2026-12-16.json`: blank draft. Workload, acceptance and resource numbers remain null; queue and worker arrays remain empty by design.
- `QUEUE-CAPACITY-PROFILE-SCHEMA-2026-12-16.json`: structural schema. Drafts allow placeholders; approved profiles require full owner approval, a disposable target, workload/run/acceptance data and resource/abort ceilings.
- CLI validation is implemented by `php artisan queue:capacity-profile:validate {path} --json`. Example:
  `php artisan queue:capacity-profile:validate phases/workload-profiles/QUEUE-CAPACITY-PROFILE-TEMPLATE-2026-12-16.json --json`.

## When to fill the profile

**Do not fill the template yet just to continue Backend development.** The Backend has only been verified through isolated CI containers; it has not yet been started as a real service in a disposable staging environment. Without a running service there is no measured startup/resource baseline from which to responsibly set worker counts, queue throughput, connection limits or budget.

The sequence is:

1. Independently approve and create a disposable, non-production Backend environment.
2. Start the Backend service there and verify health/readiness, queue worker startup and PostgreSQL connectivity.
3. Collect the first measured resource and service baseline using small, controlled smoke activity.
4. Derive candidate arrival rates, queue mix, job shapes, worker ramp, run duration and acceptance limits from those measurements plus actual product requirements.
5. Have the workload owner review and approve the completed profile.
6. Only then implement/validate the isolated synthetic capacity runner and consider a controlled load test.

Do not translate repository defaults (for example, worker memory, queue names, sleep or retry settings) into traffic forecasts or SLOs. Do not invent user counts, jobs/second, concurrency, database capacity, budget or performance targets.

## Required owner inputs — only after a measured staging baseline exists

1. **Target:** disposable PostgreSQL database or separately approved staging target, database identity, PostgreSQL major version and explicit run-cost cap.
2. **Queue arrival profile:** measured/approved average and peak jobs/second plus mix percentage for every queue. Mix percentages must total 100% (allowing only documented rounding).
3. **Worker pools:** shared/dedicated queue assignment, baseline/steady/peak process counts and ramp steps.
4. **Synthetic job shape:** payload-size P50/P95/max, execution-duration P50/P95/P99, CPU/I/O/database shape, scheduled-delay share, retry share and failure share.
5. **Run shape:** warm-up, steady-state, burst, drain timeout, repetitions and maximum wall-clock duration.
6. **Acceptance bounds:** minimum throughput, per-queue enqueue-age and execution-duration P50/P95/P99 maxima, oldest due-pending age, failure/retry fractions, backlog growth and drain-recovery time.
7. **Resource ceilings and abort conditions:** worker process/CPU/memory limits, PostgreSQL connections/CPU/memory, cost cap, failure/backlog thresholds and wall-clock cutoff.
8. **Approval:** owner identity, UTC approval timestamp and a stable approval reference.

## Validator behaviour

- A complete-structure `draft` with null values and empty arrays is valid; this does not authorize a benchmark.
- A profile marked `approved` is rejected until all required values, owner approval and a disposable database target are present.
- Queue mix must sum to 100% within the documented 0.01 percentage-point tolerance.
- Production database, real user data, external Mail/Push delivery and non-synthetic job use are fixed safety violations.
- Paths resolving outside the repository are rejected.
- The command reads JSON only and always returns `benchmark_started=false` and `execution_authorized=false`; it never connects to PostgreSQL, dispatches a queue job or starts a worker/benchmark.

## Non-negotiable safety boundary

- Keep `profile_status` at `draft` until required fields are complete and the owner explicitly approves it.
- The target database must be disposable; production database permission is fixed to false.
- Use synthetic jobs and synthetic payloads only. No real notification outbox rows, user data, real Mail/Push transport or external sender.
- A queue named `mail` or `push` in a workload profile is only a queue-label for a synthetic benchmark job; it must never instantiate a real delivery job.
- Define abort ceilings before the run. Stop as soon as any approved ceiling is crossed.
- A valid profile is not proof of capacity. A separate harness review, controlled execution, results report and CI acceptance are required.

## Current disposition

- **Profile template/schema:** prepared and retained as a draft; no workload number has been invented.
- **Profile validator:** implemented and CI-accepted on `8173147ef5994ed6b2424f8bf48afc838d840bae`; draft acceptance, incomplete approved profile rejection, safety-boundary rejection, mix validation and path traversal tests pass.
- **Capacity execution:** `DEFERRED_UNTIL_DISPOSABLE_STAGING_BASELINE`. The owner does not need to populate this file until Backend is running in disposable non-production staging and a measured baseline exists.
- No benchmark, production database, provider resource, credential, external delivery or deployment has been created.
