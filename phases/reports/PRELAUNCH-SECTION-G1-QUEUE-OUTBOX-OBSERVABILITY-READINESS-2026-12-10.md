# Section G1 — Queue and notification outbox operational observability readiness

**Date:** 10 December 2026  
**Repository:** `m5ham3ds/RAVEN23-BACKEND`  
**Branch:** `main` only  
**Audited baseline:** `4023b67149172d6f974dcbea37a4bdd97afc5fad`  
**Status:** STATIC READINESS AUDIT COMPLETE — operational thresholds, alert delivery and live monitoring remain WAITING_OWNER / WAITING_EXTERNAL under D-050/D-051.

## 1. Scope and non-goals

Reviewed the live Backend source on the audited main baseline:

- `app/Console/Commands/NotificationOutboxStatus.php`
- `app/Console/Commands/DispatchPendingNotificationOutbox.php`
- `docker/queue-worker.sh`
- `routes/console.php`
- `config/queue.php`
- `phases/PHASE-13-OPS-RUNBOOKS.md`
- Phase08M notification outbox audit and Phase13A design baseline.

This is a static operational-readiness audit. No runtime code, database schema, migration, route, provider, secret, monitoring account, alert destination, production resource or user data was changed or used. No worker or live service was started.

## 2. Runtime controls confirmed in source

### Queue worker guardrails

The worker launcher `docker/queue-worker.sh` currently defaults to:

- queue connection: `database`;
- queues: `mail,push,default`;
- sleep: 3 seconds;
- attempts: 5;
- timeout: 45 seconds;
- maximum worker lifetime: 3,600 seconds;
- memory limit: 128 MB;
- database queue `retry_after`: 90 seconds.

It validates positive integer values, rejects `sync` and `null` queue connections for a long-lived worker, requires `QUEUE_TIMEOUT < DB_QUEUE_RETRY_AFTER` for the database driver, and requires the `push` queue to be included when the push feature flag is enabled. These are launch-time configuration checks; they do not prove a worker process remains alive after startup.

### Outbox relay

- The scheduler runs `notifications:outbox-dispatch` once per minute with `withoutOverlapping(5)`.
- The default dispatch batch is 100 and the command rejects values above 500.
- Re-dispatch age defaults to 300 seconds with a minimum of 60 seconds.
- The relay selects due pending records or expired processing claims, rechecks each record under a database lock, and requeues only records still eligible.
- Dispatch exceptions are logged using exception class only; raw message payloads and user details are not added to the relay warning.

### Existing aggregate outbox status

`notifications:outbox-status --json` reports:

- counts grouped by notification type and lifecycle status;
- pending-due and pending-scheduled counts;
- processing, expired-claim, failed and sent counts;
- age in seconds of the oldest due pending outbox record;
- observation timestamp in UTC.

The status output is aggregated and does not return user IDs, email addresses, tokens or encrypted message payloads. The expired-claim figure is derived from the existing 60-second lease.

### Health endpoint boundary

The current `/up`, `/ready` and `/api/v1/health` contracts cover process liveness and PostgreSQL/schema readiness. `/ready` performs database/schema checks; it does not establish that the queue worker is running, that jobs are being consumed, or that notification delivery is available. This is consistent with the existing runbook and must not be described as queue readiness.

## 3. G1 finding — outbox status is not complete queue/worker observability

The existing status command exposes useful outbox-level indicators, but the reviewed Backend does not currently establish the following operational signals:

1. **Queue depth:** no aggregate count of queued rows in the underlying `jobs` table or equivalent size for the configured queue connection is included in the status report.
2. **Oldest queued-job age:** the command measures oldest due outbox age, not the age of the oldest job already published to a worker queue.
3. **Worker heartbeat:** no durable or expiring last-seen marker proves that a worker is alive, subscribed to the expected queues, and periodically consuming work.
4. **Queue consumption latency:** there is no measured enqueue-to-start or start-to-completion distribution for the worker.
5. **Failed queue-job aggregate:** the outbox's `failed_count` is not the same as the Laravel `failed_jobs` count; the latter is not included in this command.
6. **Alert delivery:** no tested alert rule, threshold, monitoring destination, escalation role or notification channel is present in this repository.

The one-minute relay schedule and a manually run status command are not equivalent to an operational monitoring or alerting system. The audit did not find evidence that a live worker is deployed or running, and does not claim that queued notifications are being delivered externally.

## 4. Relationship to the Phase08M findings

G1 complements, rather than replaces, the Phase08M audit:

- E08M-01 — encrypted outbox payload retention/redaction policy remains WAITING_POLICY.
- E08M-02 — active subscription cap, stale-device expiry and bounded push fan-out remain WAITING_POLICY.
- E08M-03 — pause-versus-cancel semantics for already queued Push jobs remain WAITING_POLICY.
- E08M-04/E05/E06 — real Push/Mail sender adapters and provider-native idempotency remain WAITING_EXTERNAL / DEFERRED_BY_OWNER.
- E08M-07 — outbox aggregates exist, but queue health alerting is not evidenced.

No retention duration, active-subscription cap, kill-switch meaning, alert threshold or destination is selected here. Mail and Push remain disabled by default.

## 5. Provider-neutral requirements for a later implementation slice

After the owner approves the operational measurement contract, a future Backend-only implementation may add:

- queue-depth and oldest-job-age measurements using the configured queue abstraction rather than a hard-coded provider API;
- a privacy-safe worker heartbeat scoped to the configured worker/queue set;
- queue failed-job aggregates distinct from outbox terminal-failure counts;
- enqueue/start/complete timing metrics with bounded cardinality and no personal payload fields;
- a stable, aggregate-only JSON status contract suitable for polling by an approved monitoring adapter;
- deterministic SQLite/PostgreSQL tests for empty queues, multiple queues, expired worker markers, unsupported queue drivers, and redaction.

These capabilities should not be coupled to a specific monitoring vendor, SMTP provider, Push provider or cloud resource. No API endpoint is required merely to expose an operator-only command. Do not add alert thresholds or send alerts to unapproved channels.

## 6. Acceptance matrix for a future G1 implementation

| Case | Required evidence |
|---|---|
| Database queue has pending work | Queue depth and oldest-job age are reported separately from outbox pending count. |
| Worker is active | A fresh heartbeat is reported for the correct queue set. |
| Worker stops unexpectedly | Heartbeat ages out and the state is reported as unknown/stale, not as healthy. |
| Queue driver is not database-backed | Status uses the configured driver's supported size interface or reports the metric as unavailable; it does not query a vendor-specific table. |
| Failed jobs exist | Queue `failed_jobs` count is distinct from outbox status `failed_count`. |
| No queue or outbox work exists | Counts are zero and age fields are null, not fabricated timestamps. |
| Queue status is exported | Output contains no user IDs, email addresses, tokens, payloads, signed URLs or subscription tokens. |
| SQLite/PostgreSQL parity | Equivalent aggregate status behavior passes on both supported database test paths. |
| Alerting is enabled later | Thresholds, destination, escalation owner and test evidence are explicitly approved before enabling delivery. |

## 7. Disposition and next permitted work

- **G1 static readiness audit: COMPLETE.**
- **Phase13A:** existing provider-neutral design baseline remains accepted; this report refines the queue/outbox observability gap discovered by E1.
- **Phase13B:** remains WAITING_DEPENDENCY until Phase12 is complete and the owner/provider operational decisions are approved.
- No worker heartbeat, queue metrics, alert rule, schema change, endpoint, provider adapter or secret was added.
- No production monitoring or alert destination was accessed.
- The next Backend-neutral engineering slice is to define and test the provider-neutral queue/worker aggregate status contract without setting operational thresholds or configuring alert delivery. If it requires worker lifecycle persistence, first choose an implementation compatible with the project's queue/cache portability constraints; do not assume a monitoring/cache provider.
