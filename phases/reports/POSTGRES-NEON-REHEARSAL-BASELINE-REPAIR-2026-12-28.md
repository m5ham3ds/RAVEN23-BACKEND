# Neon PostgreSQL legacy rehearsal baseline update — 28 December 2026

**Repository:** `m5ham3ds/RAVEN23-BACKEND` — `main`  
**Triggering commit:** `39a1ce9a7e5feb2d7b8d5402a25acd12ebe94070`  
**Status:** Script corrected; new Docker/Security CI validation pending.

## Failure diagnosis

The portable FrankenPHP runtime build, SQLite feature suite, S3Mock checks, Pint, PostgreSQL restricted-role checks and PostgreSQL integration suites passed. The Neon-shaped legacy rehearsal stopped before running the synthetic legacy database migrations because its guard still required exactly 36 repository migration files.

Two valid, required migrations had been added since that guard was last reviewed:

- `2026_12_28_000033_add_grace_period_hours_to_admin_releases`
- `2026_12_28_000034_create_device_access_controls`

The migration output confirms both applied successfully to the disposable PostgreSQL rehearsal schema. The failure was the static expected-count assertion, not a migration SQL or legacy-data failure.

## Repair

- Updated expected current migration files/applied migrations from 36 to 38.
- Updated the expected final migration-ledger row count from 37 to 39, retaining the existing single historical orphan row in the synthetic fixture.
- Updated the pending migration count from 28 to 30 (the reviewed fixture starts with 8 current migration rows applied).
- Added explicit schema assertions for `admin_releases.grace_period_hours`, `device_access_controls`, its `device_id` column and its unique constraint.
- Kept the non-loopback refusal, disposable-only guard, legacy user/token/session/cache/job preservation checks, and idempotent second-migration pass.

## Acceptance

The Docker job must pass the full rehearsal and backup/restore stages on the new SHA. No live Neon database, production connection, production data or Render migration was used by this CI rehearsal.
