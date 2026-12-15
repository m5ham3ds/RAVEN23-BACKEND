# G3 — Queue latency measurement and capacity-baseline readiness

**Date:** 15 December 2026  
**Implementation status:** ACCEPTED on main; exact-SHA CI passed on 15 December 2026.  
**Scope:** Backend-only, provider-neutral measurement. No live queue, production database, monitoring vendor, alert destination or external load target is used.

## 1. Purpose

G3 adds bounded attempt-level telemetry so operators can compare enqueue-to-attempt age and job execution duration by configured queue. It is measurement instrumentation, not a capacity certification or an SLO.

## 2. Metric definitions

- **Reported first-attempt enqueue age:** difference between Laravel's queue payload `createdAt` and `JobProcessing`, computed only when Laravel reports attempt number 1. It includes intentionally scheduled delay before the first execution; retries store null enqueue-age so previous backoff does not contaminate this percentile. It is not pure ready-queue wait when scheduled delays are used.
- **Retry behavior:** attempts numbered 2 or higher still record queue, duration and outcome, but never record enqueue-age.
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

## 5. CI acceptance evidence

- Accepted SHA: `6a28ccb928abe08fe68d9ec459c4ec533be77baf`.
- Docker #844: SUCCESS (32/32 steps); Security #590: SUCCESS (12/12); Authentication #466: SUCCESS (12/12); Pint #588: SUCCESS (7/7).
- SQLite Feature suite: 212 passed / 2,333 assertions.
- PostgreSQL Integration: 44 passed / 732 assertions; two optional S3-only tests skipped.
- S3Mock: 2 passed / 13 assertions.
- PostgreSQL 18 legacy rehearsal: 22 pending migrations applied, one historical ledger row preserved, idempotent second pass returned “Nothing to migrate.”
- Docker release bundle artifact: `16835605014`; release inputs: `16834653726`; synthetic Phase12 backup/restore evidence: `16834123212`.

## 6. Disposition

G3 telemetry is ACCEPTED as provider-neutral Backend code/CI. The tests use synthetic jobs and isolated disposable databases only. They do not establish a concurrent-user target, sustainable throughput, pure ready-queue latency, provider performance, RPO/RTO or a production SLO. A future capacity profile must first state workload shape, concurrency, payload size, queue mix, duration and acceptable error/latency bounds before any staging load test; never run load tests against production as part of this phase.
