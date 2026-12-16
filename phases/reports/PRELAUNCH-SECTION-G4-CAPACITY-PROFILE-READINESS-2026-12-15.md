# G4 — Capacity-profile readiness audit

**Date:** 15 December 2026  
**Disposition:** Static readiness audit COMPLETE; actual capacity/load execution WAITING_WORKLOAD_PROFILE_AND_OWNER_APPROVAL.  
**Scope:** Backend-only review. No load test, provider resource, production database or external delivery was started.

## 1. Runtime facts verified

Source files reviewed: `docker/queue-worker.sh`, `config/queue.php`, `.env.example`, Laravel worker telemetry and the G3 measurement report.

| Setting | Current example/default | Capacity-test implication |
|---|---:|---|
| Queue connection | `database` | PostgreSQL queue performance must be measured separately from Redis/SQS/etc.; no other driver is selected for production. |
| Queues | `mail,push,default` | Per-queue load and queue-order/fairness must be reported separately. |
| Worker sleep | 3 seconds | Idle polling contributes to first-attempt enqueue age when the database queue is not blocking. |
| Worker tries | 5 | Retry volume must be included in total attempts, but first-attempt age must remain separate. |
| Worker timeout | 45 seconds | Must remain below database `retry_after`. |
| Database retry_after | 90 seconds | Keep timeout < retry_after to reduce duplicate concurrent execution. |
| Worker max-time | 3,600 seconds | Workers recycle after one hour; tests must include lifecycle/restart observations if the run spans that limit. |
| Worker memory | 128 MB | Measure real process memory before changing this value. |
| Outbox dispatch batch | 100 default; 500 hard maximum | Relay throughput is a separate stage from queue consumption and must be measured separately. |

The launcher starts one worker process per invocation. No replica count or worker concurrency target is defined in the repository.

## 2. Why no load target was chosen

The current repository does not define a confirmed product workload: there is no approved jobs-per-second or jobs-per-day rate by queue, queue mix, payload size, job execution distribution, concurrent worker count, peak/burst shape, soak duration, latency SLO, oldest-pending bound, acceptable retry/error rate, database connection ceiling, resource ceiling or staging budget.

The runtime example is not a traffic forecast. Reusing one of its values as a target would turn an implementation default into an unsupported capacity claim.

Mail and Push remain disabled. A valid synthetic load exercise must use synthetic jobs only and must not invoke an external sender. No live provider or production database may be included.

## 3. Required workload profile before G4 execution

The workload owner must approve these inputs before any benchmark is run:

1. **Queue arrival rates:** average and peak jobs/sec (or jobs/day) for each queue, plus expected mix across `mail`, `push` and `default`.
2. **Worker scale:** baseline/steady/peak worker processes, ramp steps and maximum allowed concurrent processes; state whether multiple queues share workers or have dedicated pools.
3. **Job shape:** payload-size distribution, CPU vs I/O profile, median/P95 execution time, scheduled-delay share, retries/backoff and failure classes. Synthetic jobs must not contain user data.
4. **Run shape:** warm-up, steady-state duration, burst duration, drain/recovery window, number of repetitions and stopping conditions.
5. **Acceptance bounds:** target throughput, first-attempt enqueue-age P50/P95/P99, execution-duration P50/P95/P99, oldest due-pending age, acceptable failed/retried fraction and recovery objective. First-attempt age includes scheduled delay before the first execution; retries carry no enqueue-age metric.
6. **Resource/financial limits:** app CPU/memory, PostgreSQL max connections/pool, database CPU/IO ceiling, permitted staging environment/region and test cost cap.

Until these values are approved, they remain TBD and no numeric capacity target or SLO is published.

## 4. Proposed safe test sequence

After approval, use an isolated disposable PostgreSQL database or separately approved staging target and a synthetic queue only:

- Single-worker baseline to validate dispatch, execution and metrics.
- Approved steady-state queue arrival rate with dedicated or shared worker pools as declared.
- Bounded ramp and burst within the approved worker/resource ceiling.
- Drain the queue and measure time to return to baseline.
- Repeat the run to detect variance and verify that sample truncation/retention do not invalidate percentiles.

Capture the exact source SHA and tested image digest, workload-profile version/hash, worker and DB settings, duration, per-queue throughput, G3 first-attempt enqueue-age and execution-duration percentiles, failure/retry rate, heartbeat state, database connection/lock/CPU indicators, container memory and backlog growth/drain. Keep retry attempts in the attempt count/duration distribution, but exclude them from first-attempt enqueue-age percentiles.

Define abort thresholds before running. Do not run this test against production, do not send real Mail/Push, and do not change provider/region/budget as part of the rehearsal.

## 5. G4 disposition

- **Static readiness audit:** COMPLETE.
- **Capacity/load execution:** WAITING_WORKLOAD_PROFILE_AND_OWNER_APPROVAL.
- **Phase13:** remains IN_PROGRESS. Alert destinations, real monitoring, backup schedules, production restore and measured RPO/RTO remain separate gates.


## 6. G4 preparation update — owner workload-profile contract — 16 December 2026

- G3 P99 instrumentation is now accepted on `1767f10625b90af26048863eb82fe8b62b1ed34d`; all four code CI gates passed (Docker #851, Security #597, Authentication #473, Pint #595).
- Added a machine-readable draft at `workload-profiles/QUEUE-CAPACITY-PROFILE-TEMPLATE-2026-12-16.json` and guidance at `workload-profiles/README.md`.
- The template makes the previously identified missing inputs explicit and grouped: target and owner approval, per-queue arrival rates/mix, worker pools/ramp, job shape/delay/retry/failure distribution, run shape, P50/P95/P99 and backlog acceptance bounds, database/worker resource ceilings, cost cap and abort conditions.
- All numeric workload/acceptance/resource values remain null. No default has been converted into a traffic estimate; no owner approval is implied.
- **Disposition:** static readiness and profile-contract preparation COMPLETE. Actual capacity/load execution remains WAITING_WORKLOAD_PROFILE_AND_OWNER_APPROVAL. No benchmark, provider resource, production database or external delivery was started. The benchmark runner/execution still requires its own isolated implementation and validation after profile approval.
- Detailed report: `reports/PRELAUNCH-SECTION-G4-WORKLOAD-PROFILE-CONTRACT-2026-12-16.md`.
