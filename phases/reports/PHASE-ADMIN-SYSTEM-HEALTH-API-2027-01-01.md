# Backend admin System Health API — Phase35 acceptance — 1 January 2027

## Scope

This report documents the Backend half of the RAVEN23-ADMIN System Health phase. It adds a protected, read-only health endpoint and a dedicated capability. The ADMIN mobile UI is documented separately in the ADMIN repository's Phase35 report.

## Implementation

- Added `GET /api/v1/admin/system-health` to the existing authenticated ADMIN route group.
- The route requires `system.health.read`; it does not rely on the dashboard permission.
- Added `system.health.read` to the backend administrator delegation allow-list and raised the maximum selectable permission count from 30 to 31.
- The endpoint returns a non-cached structured response with `overall_status`, `generated_at` and typed check records (`key`, `status`, `summary`, `metrics`).

### Checks and status semantics

| Check | Evidence | State semantics |
|---|---|---|
| Application | Current protected API request is being served | Healthy when this route executes |
| Database | Existing readiness query against configured DB | Healthy or critical |
| Schema | Existing required table/column readiness check | Healthy or degraded |
| Cache | Temporary random-key write/read/cleanup probe | Healthy or degraded |
| Queue | Driver and supported queue counts | Sync is healthy; database queue reflects failed jobs and pending work older than 15 minutes; unsupported drivers are unmeasured |
| Queue worker | No heartbeat is currently available | Not applicable for sync; otherwise unmeasured |
| Scheduler | No durable heartbeat/last-run record is configured | Unmeasured |
| Notification outbox | Pending/processing/sent/failed records | Degraded when failed deliveries exist |
| Push | Admin push readiness contract | Disabled, healthy, or degraded; no secrets exposed |
| External services | No approved server-side probe adapter exists for Scraper/TMDB/subtitle providers | Unmeasured |

The overall status uses the precedence `critical > degraded > unmeasured > healthy`. Intentionally disabled Push is not falsely marked healthy, and unmeasured external services prevent a blanket healthy status.

## Tests

Added feature tests in `tests/Feature/AdminOperationsTest.php` that verify:

1. The endpoint returns measured readiness, queue, notification and FCM status while honestly reporting worker/scheduler/external-service measurements.
2. The response does not include service-account JSON or private-key values.
3. A principal with only `dashboard.read` receives 403.
4. A principal with `system.health.read` succeeds.

Docker #1108 output explicitly shows both new test cases passed in `Tests\\Feature\\AdminOperationsTest`.

## CI evidence on exact main SHA

Backend main: `496a00f62105bfe18784602584495f402b7b3ea7`

- [Docker Validation #1108](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/53164362353) — SUCCESS. Production image build, SQLite tests, PostgreSQL tests, S3Mock storage integration, queue-worker safety, Neon PostgreSQL 18 synthetic migration rehearsal, encrypted backup/restore, non-root/readiness smoke checks, isolated rollback, image provenance/SBOM and trusted main-release signing completed.
- [Authentication Regression #730](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/53164362369) — SUCCESS.
- [Pint #852](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/53164362370) — SUCCESS.
- [Security Scan #854](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/53164362325) — SUCCESS.

## Operational boundaries

- The endpoint is implemented and CI accepted, but this report does not claim a Render deployment or a live production API smoke test.
- No Neon/Render resources, production records, FCM secrets or environment variables were changed.
- Push remained disabled under its safe server configuration. The page reports configuration readiness, not actual phone receipt.
- Queue worker, scheduler and third-party integrations remain unmeasured until a reliable heartbeat or bounded health-probe contract is implemented.

## Next

The backend health contract is ready for the next ADMIN integration phase. The next feature gap is the Billing & Finance read-model and administrator controls, which require a separate audit-safe finance API contract before any balance mutation is considered.
