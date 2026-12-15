# G3 — P99 queue-attempt percentile output

**Date:** 16 December 2026  
**State:** IMPLEMENTED / WAITING_CI  
**Candidate code SHA:** `1767f10625b90af26048863eb82fe8b62b1ed34d`  
**Base SHA:** `0905be3e256e439e96cb31e2f44cc2ab030714a5`

## Scope

The G4 readiness report requires per-queue P50/P95/P99 for first-attempt enqueue age and execution duration. The accepted G3 operator summary exposed P50/P95 only. This bounded Backend-only change fills that reporting gap.

## Changes

- `app/Console/Commands/QueueWorkerStatus.php`: adds `first_attempt_enqueue_age_p99_ms` and `execution_duration_p99_ms` to each queue's attempt summary.
- Both values use the existing nearest-rank percentile helper and the same bounded sample set as P50/P95.
- `tests/Feature/QueuedNotificationsTest.php`: asserts the two JSON fields. Existing redaction assertions continue to ensure that job name, exception text, job/user identifiers and payload are not emitted.
- No migration, database schema, API endpoint, provider, worker configuration, external send, monitoring target, deployment or production data was changed.

## CI at report time

| Workflow | Run | State |
|---|---:|---|
| Authentication | #473 | SUCCESS — 27 SQLite tests / 231 assertions; 4 PostgreSQL tests / 99 assertions |
| Docker | #851 | IN_PROGRESS |
| Security | #597 | IN_PROGRESS |
| Pint | #595 | IN_PROGRESS |

**Disposition:** the implementation is not accepted until all four workflows pass on the same SHA. The previous fully CI-verified code remains `324972cbac9856120d3768d3f1751a252a8bb681` until then.

## G4 boundary

P99 reporting makes the requested percentile available, but does not define or approve a workload. G4 still requires owner-approved per-queue arrival rates and mix, worker count/ramp, synthetic job shape, test duration, acceptance bounds, resource ceilings, staging/disposable PostgreSQL target and budget. No capacity test is run against production.
