# G3 — Queue latency measurement and capacity-baseline readiness

**Date:** 15 December 2026  
**Implementation status:** Submitted on main; exact-SHA CI acceptance pending.  
**Scope:** Backend-only, provider-neutral measurement. No live queue, production database, monitoring vendor, alert destination or external load target is used.

## 1. Purpose

G3 adds bounded attempt-level telemetry so operators can compare enqueue-to-attempt age and job execution duration by configured queue. It is measurement instrumentation, not a capacity certification or an SLO.

## 2. Metric definitions

- **Enqueue-to-attempt age:** difference between Laravel's queue payload `createdAt` and `JobProcessing`. It includes intentionally scheduled delay and may include time accumulated before a retry. It is not pure ready-queue wait.
- **First-attempt enqueue age:** the same age, sampled only when Laravel reports attempt number 1. Scheduled delay remains included.
- **Execution duration:** Laravel's `JobAttempted.duration` in milliseconds; includes both first attempts and retries.
- **Percentiles:** nearest-rank P50/P95 over the most recent bounded sample window, grouped by queue. The status command reports the window, available count, sampled count, sample limit and truncation flag.

## 3. Privacy and boundedness

Attempt samples store only worker UUID, queue and connection labels, numeric attempt number, first-attempt flag, enqueue/start timestamps, age/duration milliseconds, outcome and record timestamps. They do not store job ID, job class/name, serialized command, payload, exception message/type, user ID, email or token.

The default summary window is 7 days and the query is capped at 1,000 most-recent samples (configurable, maximum 5,000). Metrics are deleted after the approved 30-day telemetry retention in bounded batches. All writes fail open and never interrupt queue execution.

## 4. Validation plan

- SQLite Feature tests verify first-attempt filtering, retry classification, nearest-rank P50/P95, queue grouping, bounded retention and privacy of status output.
- PostgreSQL Integration tests verify persisted schema, first-attempt age and duration under the restricted application role.
- PostgreSQL 18 legacy rehearsal verifies the additional migration and preserves the synthetic historical ledger row.
- Existing Docker, Security, Authentication and Pint workflows remain the acceptance gates on one exact SHA.

## 5. Disposition

G3 remains IN_PROGRESS until the four CI workflows pass on the exact implementation SHA. The current tests use synthetic jobs only. They do not establish a concurrent-user target, sustainable throughput, real ready-queue latency, provider performance, RPO/RTO or a production SLO. A future capacity profile must state workload shape, concurrency, payload size, queue mix, duration and acceptable error/latency bounds before any staging load test; never run load tests against production as part of this phase.
