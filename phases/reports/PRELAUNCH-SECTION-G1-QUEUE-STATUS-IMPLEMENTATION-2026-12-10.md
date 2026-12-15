# Section G1 — Queue and notification outbox status aggregation implementation

**Date:** 10 December 2026  
**Repository:** `m5ham3ds/RAVEN23-BACKEND`  
**Branch:** `main` only  
**Code baseline:** `92aeb491b47e0b7dcd53f30b0e38691e7523374e`  
**Status:** BACKEND-NEUTRAL STATUS METRIC IMPLEMENTED AND ACCEPTED BY CI. Worker heartbeat, oldest queued-job age, alert thresholds/destinations and live monitoring remain OPEN / WAITING_OWNER / WAITING_EXTERNAL.

## 1. Scope delivered

Following the G1 readiness audit, the operator-only command `notifications:outbox-status --json` now reports driver-reported queue size per configured worker queue through Laravel's queue abstraction.

Changed files:

- `config/notifications.php`: parses `QUEUE_WORKER_QUEUES` into a trimmed, empty-free, deduplicated `worker_queues` list. Default: `mail,push,default`.
- `app/Console/Commands/NotificationOutboxStatus.php`: adds `queue_connection` and `queue_depth_by_queue` to the existing aggregate JSON, using `Queue::connection($queueConnectionName)->size($queueName)`. Queue counts are intentionally separate from the outbox lifecycle counts.
- `tests/Feature/QueuedNotificationsTest.php`: extends the existing aggregate-status test to verify distinct mail/push/default queue counts and preserve the existing redaction assertions.

No route, API response, database migration, schema, provider-specific SDK, alert rule, secret, external service or production configuration was added or changed.

## 2. Exact behavior covered

The feature test queues six synthetic mail jobs through the existing password-reset outbox path, one synthetic job on `push`, and leaves `default` empty. It verifies this status shape:

| Queue | Expected driver-reported size |
|---|---:|
| mail | 6 |
| push | 1 |
| default | 0 |

The same JSON report continues to distinguish:

- queue depth per configured worker queue;
- outbox pending-due and pending-scheduled records;
- outbox processing and expired-claim counts;
- outbox sent and terminal failed counts;
- oldest due outbox record age.

The status output continues to exclude user IDs, email addresses, tokens, encrypted payloads and error internals. The test inserts its synthetic Push queue job before taking the status snapshot, so the reported depth is deterministic.

## 3. Exact-SHA CI acceptance

All four required gates passed on the same code SHA `92aeb491b47e0b7dcd53f30b0e38691e7523374e`:

| Gate | Run | Result |
|---|---:|---|
| Docker validation | [#785](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48643636566) | SUCCESS |
| Security scans | [#531](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48643636885) | SUCCESS |
| Authentication regression | [#407](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48643636543) | SUCCESS |
| Pint | [#529](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48643636866) | SUCCESS |

Docker evidence:

- SQLite Feature suite: **188 passed / 2,072 assertions**. `QueuedNotificationsTest` passed, including the new queue-depth assertions.
- PostgreSQL Integration: **34 passed / 605 assertions**, with two optional S3-only tests skipped because that suite uses the restricted PostgreSQL app role.
- S3Mock: **2 passed / 13 assertions**.
- Runtime guards, least-privilege PostgreSQL roles, Neon-shaped PostgreSQL 18 migration rehearsal, encrypted backup/restore, full-schema restore, non-root runtime and readiness checks passed.
- The updated rollback build and isolated traffic-switch rehearsal passed; trusted-main SLSA provenance and SBOM were generated for both current and rollback image archives, and the immutable release manifest was signed and verified.

Security completed Gitleaks, source filesystem scan, production image scan and the fixable HIGH/CRITICAL gate successfully.

Release bundle artifact:

- Name: `raven23-release-bundle-92aeb491b47e0b7dcd53f30b0e38691e7523374e`
- Artifact ID: `16456565912`
- Size: 564,663,306 bytes.
- No registry publication or deployment occurred.

## 4. G1 boundary after implementation

**Now available:** an instantaneous queue-size value reported by each configured Laravel queue driver, alongside the existing outbox counts. This value is deliberately named `reported_size`, not `pending_count`: for the database driver Laravel 13.46 counts every row for that queue, including reserved jobs. Other drivers may expose a different approximation/visibility semantic. This is not a normalized ready-to-run backlog or a monitoring service.

**Still not implemented or proven:**

1. A durable/expiring worker heartbeat or proof that a worker is consuming jobs.
2. Oldest queued-job age and enqueue-to-start/completion latency.
3. A separate aggregate for Laravel `failed_jobs` across every supported queue backend.
4. Live monitoring, alert thresholds, destinations, escalation roles or delivery tests.

The `/ready` endpoint remains a database/schema readiness check, not a worker-readiness signal. No operational threshold, retention duration or alert destination has been invented. Mail and Push remain disabled by default.

## 5. Disposition

- G1 provider-neutral queue-depth status metric: **IMPLEMENTED / CI ACCEPTED**.
- G1 static observability readiness audit: **COMPLETE**.
- Phase13A remains design/measurement preparation; Phase13 overall remains **IN_PROGRESS**.
- Phase13B remains **WAITING_DEPENDENCY** until Phase12 and the required owner/provider approvals are complete.
- The next safe Backend-neutral slice is to specify worker-heartbeat and queue-latency semantics before choosing a portable persistence mechanism. Do not couple this to a particular cache, database queue vendor or monitoring destination.


## 6. G2/G3/G5 follow-up — 15 December 2026

The original “still not implemented” list above is historical and has since been closed by the following Backend-only slices:

- G2 heartbeat/lifecycle telemetry and G3 per-attempt metrics were accepted on their exact-SHA CI runs; see the G2 and G3 reports.
- G5 now extends the same aggregate status with driver-reported pending/delayed/reserved counts and per-queue failed-job counts where Laravel's provider is countable.
- The oldest pending reference is deliberately driver-defined: DatabaseQueue uses `available_at`; RedisQueue uses payload `createdAt` (which can include scheduled delay); Beanstalkd/SQS do not supply an oldest timestamp in Laravel 13.46. A missing value is null/status, never estimated.
- Null failed-job provider is reported as disabled. DynamoDB does not implement Laravel's countable provider contract and is reported unsupported without initializing a client.
- Exact-SHA acceptance for G5: Docker #849, Security #595, Authentication #471 and Pint #593 all SUCCESS on `324972cbac9856120d3768d3f1751a252a8bb681`. SQLite 214/2,371; PostgreSQL 44/732 with two optional S3 skips; S3Mock 2/13.
- Remaining: live monitoring/alert destinations and universal normalized queue-age semantics remain intentionally gated; no production provider or threshold has been selected.
