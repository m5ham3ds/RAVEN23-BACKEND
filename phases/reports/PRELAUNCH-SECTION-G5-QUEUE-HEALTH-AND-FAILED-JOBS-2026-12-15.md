# G5 — Driver-aware queue health and failed-job aggregates

**Date:** 15 December 2026  
**Disposition:** ACCEPTED as provider-neutral operator status code/CI.  
**Implementation SHA:** `324972cbac9856120d3768d3f1751a252a8bb681`

## 1. Scope

G5 closes the static-readiness gaps from G1 by extending `notifications:outbox-status --json`. It does not add a route, schema, migration, provider SDK, alert, credential, external service or production resource.

## 2. Queue status fields

The existing `reported_size` remains unchanged. The command now adds:

- `driver_reported_pending_size`, `driver_reported_delayed_size`, and `driver_reported_reserved_size`, each with an explicit capability/read status.
- `oldest_pending_reference_age_seconds` plus status, only when the driver provides a usable reference timestamp and pending work exists.
- `failed_jobs_by_queue` with count and status, filtered by the configured queue connection and queue name.

The term “driver-reported” is deliberate. These counts are not converted into a vendor-independent capacity or SLO.

## 3. Timestamp semantics by Laravel 13.46 driver

| Driver | Pending / delayed / reserved | Oldest pending reference |
|---|---|---|
| database | Unreserved/available, unreserved/future available, reserved rows | `available_at` timestamp |
| redis | Ready list, delayed sorted set, reserved sorted set | Payload `createdAt`; may include scheduled delay |
| beanstalkd | Ready, delayed and reserved tube statistics | Not provided by Laravel driver |
| sqs | Approximate visible, delayed and not-visible counts | Not provided by Laravel driver |

Thus the exposed age is a *driver-defined reference age*, not normalized ready-queue wait. When pending count is zero, status is `empty`. When pending work exists but the driver returns no timestamp, age is null and status is `not_reported_by_driver`. Unsupported or failed optional metrics remain null with a status.

## 4. Failed-job counts

The command uses Laravel's `CountableFailedJobProvider` contract and filters by queue connection and queue:

- Database/database-uuid and file providers expose a count.
- A null provider is reported as `disabled` with a null count, not a false zero.
- DynamoDB does not implement Laravel's countable provider contract and is reported as `unsupported`; the command does not instantiate a DynamoDB client or attempt an external connection.
- Provider query failure is returned only as `read_failed`; exception text and provider payload are never emitted.

No job IDs, serialized commands, message payloads, user IDs, email addresses, tokens or exception text are returned.

## 5. CI acceptance

All four gates passed on the exact implementation SHA:

| Gate | Run | Result |
|---|---:|---|
| Docker | #849 | SUCCESS 32/32 |
| Security | #595 | SUCCESS 12/12 |
| Authentication | #471 | SUCCESS 12/12 |
| Pint | #593 | SUCCESS 7/7 |

Docker evidence:

- SQLite Feature: 214 passed / 2,371 assertions.
- PostgreSQL Integration: 44 passed / 732 assertions; two optional S3-only tests skipped.
- S3Mock: 2 passed / 13 assertions.
- PostgreSQL 18 Neon-shaped rehearsal: 22 pending migrations applied; one historical ledger row retained; second migration pass was idempotent.
- Isolated rollback rehearsal, SHA-bound provenance/SBOM packaging and release-input upload succeeded.

Artifacts: release bundle `16843575155`; unsigned release inputs `16843000898`; synthetic Phase12 restore evidence `16841294170`.

## 6. Boundaries

- No API route, migration, schema change, provider adapter, credentials or real Mail/Push delivery.
- No live monitoring vendor, alert threshold or alert destination.
- No production database, registry push, deployment or cutover.
- G4 capacity/load execution remains WAITING_WORKLOAD_PROFILE_AND_OWNER_APPROVAL. G5 queue counts and driver-defined age references are observability data, not a capacity benchmark or SLO.
