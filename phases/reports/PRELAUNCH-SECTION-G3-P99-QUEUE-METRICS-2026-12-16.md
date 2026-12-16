# G3 — P99 queue-attempt percentile output

**Date:** 16 December 2026  
**State:** ACCEPTED — code and CI  
**Accepted code SHA:** `1767f10625b90af26048863eb82fe8b62b1ed34d`  
**Fully CI-verified documentation SHA:** `82fbdc710aee313cbeb9cd1130aa62a15d166794`  
**Base SHA:** `0905be3e256e439e96cb31e2f44cc2ab030714a5`

## Scope

G4 readiness requires per-queue P50/P95/P99 for first-attempt enqueue age and execution duration. The previously accepted G3 summary exposed P50/P95 only. This Backend-only extension completes the requested percentile fields.

## Changes

- `app/Console/Commands/QueueWorkerStatus.php`: adds `first_attempt_enqueue_age_p99_ms` and `execution_duration_p99_ms` per queue.
- Both values use the existing nearest-rank helper and the same bounded sample window/cap as P50/P95.
- `tests/Feature/QueuedNotificationsTest.php`: asserts both new JSON fields. Existing privacy assertions continue to exclude job names, exception text, job/user identifiers and payload.
- No migration, database schema, API endpoint, provider, worker configuration, external delivery, monitoring target, deployment or production data changed.

## CI evidence

| Workflow | Run | Result |
|---|---:|---|
| Docker | #851 | SUCCESS |
| Security | #597 | SUCCESS — zero findings in image report |
| Authentication | #473 | SUCCESS — SQLite 27/231; PostgreSQL 4/99 |
| Pint | #595 | SUCCESS |

Docker #851 detailed evidence:

- SQLite Feature: 214 passed / 2,373 assertions.
- PostgreSQL Integration: 44 passed / 732 assertions; two optional S3-only tests skipped.
- S3Mock: 2 passed / 13 assertions.
- PostgreSQL 18 synthetic legacy rehearsal and encrypted/full-schema backup/restore passed.
- Isolated rollback switched traffic successfully to the known-good rollback target.
- Release-input artifact: `16944475758`; synthetic restore artifact: `16942398444`.

The following documentation-only SHA also passed all four gates: Docker #852, Security #598, Authentication #474 and Pint #596 on `82fbdc710aee313cbeb9cd1130aa62a15d166794`.

## Disposition

**G3 P99 is ACCEPTED.** The metrics remain bounded, first-attempt enqueue age includes intentional scheduled delay, retries carry no enqueue-age, and duration/outcome still include retries. P99 availability does not establish throughput, concurrent-user capacity or an SLO. G4 remains a separate gated exercise.
