# Section G2 — Queue worker heartbeat and job-latency readiness audit

**Date:** 10 December 2026  
**Repository:** m5ham3ds/RAVEN23-BACKEND  
**Branch:** main only  
**Audited Backend baseline:** 92aeb491b47e0b7dcd53f30b0e38691e7523374e  
**Pinned Laravel framework:** v13.46.0  
**Status:** STATIC READINESS AUDIT COMPLETE — worker-runtime persistence, heartbeat cadence/retention and any stale-worker alert classification remain WAITING_OWNER. No runtime change is made in this audit.

## 1. Scope

Reviewed the Backend worker launcher, Laravel queue/cache configuration and migrations, queue/outbox status command, and notification worker tests. To verify event semantics, the audit checked the Laravel framework source at the exact Composer-locked tag v13.46.0 for:

- Illuminate\Queue\Worker and WorkerOptions;
- Looping, WorkerStarting, WorkerStopping;
- JobProcessing, JobProcessed, JobAttempted, and JobExceptionOccurred;
- queue payload creation and the Database/Redis/SQS job wrappers.

No provider was contacted. No worker process was started. No database schema, runtime, route, alert, threshold, secret, deployment or user data was changed.

## 2. Current Backend facts

### Worker launch

docker/queue-worker.sh launches php artisan queue:work with an asynchronous connection and validated sleep/tries/timeout/max-time/memory values. It rejects sync and null, checks that database queue timeout is below retry_after, and ensures the push queue is included when Push is enabled.

The launcher does not pass --name. Laravel 13.46's queue:work option defaults the worker name to default; therefore, multiple worker processes can share the same display name. A name is not a unique process identity.

### Persistence already available

- The jobs migration creates id, queue, payload, attempts, reserved_at, available_at and created_at. These fields are specific to Laravel's database queue table and are not a portable introspection contract for Redis/SQS/Beanstalkd.
- The failed_jobs table stores connection, queue, raw payload, exception and failure time. It must not be exposed in the operator status report beyond approved aggregate counts; raw payloads/exceptions may include sensitive job data.
- Laravel's cache migration exists, but CACHE_STORE can be database, file, array, redis, failover or another supported store. The production default is database, while tests use array. Therefore, the default cache store is not a guaranteed shared cross-process heartbeat registry under every supported configuration.

### Existing G1 status output

The status command provides driver-reported reported_size per configured queue and separate outbox lifecycle counts. The exact Queue::size() meaning belongs to the configured driver: Laravel 13.46's DatabaseQueue counts all rows for the queue, including reserved rows. It does not establish worker liveness or a normalized ready-job count.

## 3. Laravel 13.46 lifecycle events available

| Event | Available fields/use | Limitation |
|---|---|---|
| WorkerStarting | Connection, queue expression and WorkerOptions; initialize one process instance record. | No unique process UUID is supplied by Laravel. |
| Looping | Connection, queue expression and worker options; invoked on each daemon loop before the next queue poll. | The worker calls the event dispatcher through until(); a listener returning false prevents the worker loop from continuing. A telemetry listener must return null and must not control worker execution. |
| JobProcessing | Connection and job instance; record that a job attempt has started. | Do not store or log getRawBody() or the decoded data payload. |
| JobProcessed | Connection, job and duration in milliseconds. | Measures processing duration, not time waiting in a ready queue. |
| JobAttempted | Connection, job, exception, duration and memory usage; successful() distinguishes successful from failed attempts. | An attempt is not necessarily a distinct logical job; retries must be counted as attempts, not unique jobs. |
| JobExceptionOccurred | Connection, job and exception object. | Exception messages/stacks are not safe aggregate telemetry. |
| WorkerStopping | Exit status, stop reason, jobs processed, last-job timestamp, memory, connection and queue. | Emitted on a controlled worker stop; a hard kill/OOM/host failure may not execute this event. |

These hooks allow lifecycle instrumentation without hard-coding Redis, SQS, Beanstalkd or a monitoring vendor.

## 4. Findings

### G2-01 — No persisted per-process worker heartbeat exists

The current worker process has no unique instance identifier or durable last-seen timestamp. The outbox status command cannot establish:

- how many worker instances were started;
- which configured queue set each worker is servicing;
- the most recent heartbeat age;
- whether an instance exited gracefully or stopped reporting without a stop event;
- whether an instance was processing a job when its last heartbeat was written.

The WorkerOptions display name alone is insufficient because it defaults to default and can be shared by multiple instances.

### G2-02 — Graceful stop and abnormal disappearance must be distinguished

WorkerStopping can mark a graceful stop, but it is not a guarantee after a forced kill, OOM termination, process crash or host loss. A persisted record with no stop timestamp may represent either a live worker or an instance that disappeared before it could mark itself stopped.

The status contract must therefore report raw last_seen_age_seconds and an unclosed_instance_count; it must not label every unclosed row as healthy or online. A stale/healthy classification needs an owner-approved threshold.

### G2-03 — Loop heartbeat updates must not affect job processing

Laravel dispatches Looping via an until() check in the worker run loop. A listener that returns false can stop the worker. Heartbeat code must:

- always return null;
- be throttled in process memory rather than writing on every queue poll;
- fail open if telemetry persistence is unavailable, so the queue worker can continue processing work;
- log only an allowlisted event and exception type, never payloads or exception messages.

### G2-04 — Queue wait and job execution duration are different measures

- JobProcessed/JobAttempted expose execution duration in milliseconds.
- Laravel creates a createdAt timestamp in its standard job payload, and a JobProcessing event can expose the job object. Reading this one scalar can give an enqueue-to-attempt age.
- That age is not necessarily ready-queue wait: scheduled delays and retry/backoff time may be included, and createdAt remains the original payload creation time. A retried job's next attempt is therefore older than its current ready interval.
- The raw body and payload can contain serialized jobs, tokens or other private data. No payload, job ID, exception text or command serialization should be persisted as a metric.

The first safe metrics are processing duration and attempt outcome. A metric labelled pure queue-wait latency requires a contract for delayed/retried jobs and driver-specific availability timestamps; the current generic Queue contract does not supply one normalized timestamp.

### G2-05 — Heartbeat persistence and retention are not yet selected

A dedicated relational table is the most provider-neutral candidate because PostgreSQL and SQLite are already supported application stores. It would avoid relying on a cache store that may be process-local or host-local. However, one row per process start creates historical rows when workers restart or die abruptly.

Before implementation, the owner must approve a heartbeat cadence and worker-record retention/cleanup policy. The status command can expose raw ages without classifying a worker as stale, but any operational alert needs an approved stale threshold, escalation owner and destination.

## 5. Recommended provider-neutral implementation shape

After the owner decisions are recorded, a narrow implementation can use Laravel's pinned lifecycle events:

1. **Worker identity:** generate a random UUID per worker process at WorkerStarting; retain the configured WorkerOptions.name only as a non-unique operator label. Do not use hostnames, user identifiers, process command lines or environment secrets as worker IDs.
2. **Heartbeat record:** store only worker UUID, display label, connection name, configured queue names, started/last-seen/stopped timestamps, current-job-start timestamp, last attempt duration and aggregate success/failure attempt counts.
3. **Heartbeat update:** use Looping with a configurable persistence interval. The listener must return null; database/telemetry errors must not terminate the worker.
4. **Job metrics:** use JobProcessing to set a current-job marker and JobAttempted/JobProcessed for execution duration and attempt outcome. No job ID, name, raw payload, token, exception text or customer identifier is required.
5. **Graceful shutdown:** use WorkerStopping to set stopped timestamp, exit status and an allowlisted stop-reason code. If the process dies abruptly, leave the last heartbeat and report its age; do not pretend it stopped cleanly.
6. **Aggregate status:** add an operator-only summary with unclosed instance count, current-job marker count, oldest/newest last-seen ages, and aggregate attempt/duration measures. Do not call it /ready, and do not publish a public API route just for operator metrics.
7. **Retention:** add cleanup only after the owner approves the record retention horizon. Until then, preserve rows; no implicit delete/truncate or arbitrary TTL.

## 6. Acceptance matrix after implementation approval

| Case | Required evidence |
|---|---|
| Two concurrent workers with the same --name=default | Distinct process UUIDs and independent heartbeat rows. |
| Worker idle across loop iterations | Last-seen timestamp advances at the configured interval; loop listener returns null and worker keeps polling. |
| Worker processes a long-running job | Current-job marker is set and is not misreported as an idle/dead worker. |
| Successful and failed attempts | Duration and outcome counters update without storing job payloads or exception text. |
| Graceful stop | Stopped timestamp, exit status and safe reason code are recorded. |
| Forced termination | No fabricated graceful-stop marker; raw heartbeat age remains visible. |
| Telemetry database write fails | Worker continues processing; telemetry failure is redacted and observable. |
| Job has delay or retries | createdAt is not labelled pure ready-queue wait; retries are counted as attempts. |
| Privacy | No job IDs, names, raw payload, token, user ID, email, command serialization, hostname or exception message in status/log output. |
| Database parity | Equivalent worker lifecycle writes/reads pass on SQLite and PostgreSQL under the restricted application role. |
| Retention | Cleanup is tested only against the explicitly approved policy; no source history is removed implicitly. |

## 7. Decisions needed before the runtime slice

1. Heartbeat persistence cadence (how often a loop event writes an update).
2. Worker history retention/cleanup horizon for graceful and unclosed instances.
3. Stale-worker classification threshold, separately from heartbeat cadence.
4. Whether G2 should include only lifecycle/attempt telemetry first, or also a separate first-attempt enqueue-age metric that explicitly includes scheduled delay semantics.

No monitoring provider, alert destination, threshold, retention period or production worker is selected by this audit.

## 8. Disposition

- **G2 static worker lifecycle and latency readiness audit: COMPLETE.**
- **G2 runtime heartbeat/metrics implementation: WAITING_OWNER** for the cadence and history-retention semantics above.
- G1 queue-size status metric remains accepted, with the corrected reported_size field semantics.
- Phase13A remains provider-neutral design/measurement work; Phase13 overall remains IN_PROGRESS.
- Phase13B remains WAITING_DEPENDENCY until Phase12 and the required provider/operational approvals are complete.
- No runtime code, schema, route, provider, secret, alert destination or production resource was changed in G2.


## 9. G2 runtime implementation acceptance — 15 December 2026

The earlier “WAITING_OWNER” disposition is superseded by the owner's acceptance of the concrete policy values and the CI-accepted runtime implementation:

- Heartbeat cadence: 60 seconds.
- Worker history retention: 30 days.
- Stale-unclosed classification: 180 seconds (classification only, not proof of process death).
- Accepted code SHA: `d6b8a466803631e84e024062326fdf3214188448`; Docker #841, Security #587, Authentication #463 and Pint #585 all SUCCESS.
- Runtime uses Laravel 13.46 lifecycle events, per-process UUID, fail-open writes, safe aggregate status and bounded retention cleanup. SQLite/PostgreSQL coverage verifies process UUID separation, attempt outcome/duration, graceful stop, stale reporting and failure isolation.
- No monitoring vendor, alert destination, production worker, credentials or external resource was configured.
- G3 follows as an isolated synthetic measurement slice. `createdAt` reports enqueue-to-attempt age and includes scheduled delays/retry age; do not call it pure ready-queue wait.
