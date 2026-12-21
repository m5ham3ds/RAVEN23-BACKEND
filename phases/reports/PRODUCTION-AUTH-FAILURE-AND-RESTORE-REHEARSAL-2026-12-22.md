# Production authentication failure and restore rehearsal — 22 December 2026

- **Status:** BLOCKED — production schema migration and release are waiting on the database-role and secret-delivery gate.
- **Repositories:** Backend `main` only for Backend changes; the Flutter app was inspected read-only except for the separately authorized OAuth metadata wording correction already recorded in its history.
- **Backend code head at investigation:** `d771bf9ffb68da78056972968d7d681a5622d382`.
- **App code head at investigation:** `85bf7e41b9a62111e35e8d7d89b6721734f285a7`.

## 1. Executive result

Two physical-device failures were correlated with the deployed Laravel service. Email registration returned HTTP 500 after the account row was committed; the later login request also returned HTTP 500. Both failed at `session.ensure_account_data` with PostgreSQL SQLSTATE `42P01` because the deployed schema lacks the account-profile/preferences foundation tables. The duplicate-email and duplicate-username validation messages are therefore consistent with the previously committed registration row; they do not mean the password was rejected.

## 2. Production log evidence

- Registration request ID: `b275b505-f8bb-4d89-b368-cb556c641f66`.
- Login request ID: `36d40c80-3765-4daa-9fc4-40488615d1e2`.
- Both requests used the expected Laravel API routes and failed at `AuthController::session()`, `ensureAccountData()`, when inserting into `user_profiles`.
- SQLSTATE `42P01` indicates the relation is missing.
- The app controller commits the user record in its registration transaction before requesting a session; the session setup is a later operation. This explains the subsequent email/username conflict messages.
- No request body, email address, username, password, bearer token, or user-row contents were copied into this report.

## 3. Database inventory and backup rehearsal

Neon project `raven23-database`, branch `production` (`br-lively-sound-ak7ixm0b`), database `neondb`:

- Current repository migration files: 30.
- Applied migration-ledger rows: 9, including one historical row whose source migration file is absent.
- Pending current-source migrations: 22.
- Current public tables: `cache`, `cache_locks`, `failed_jobs`, `job_batches`, `jobs`, `migrations`, `password_reset_tokens`, `personal_access_tokens`, `sessions`, `users`.
- The account foundation tables `user_profiles`, `user_preferences`, and `user_devices` are absent.
- Aggregate counts observed before the rehearsal: 96 users, 18 personal access tokens, 110 sessions, 0 jobs, 0 failed jobs, 22 cache rows.

A manual Neon snapshot was created before any schema change:

- Snapshot: `snap-delicate-art-ak2s5c16`
- Name: `raven23-production-before-auth-schema-repair-2026-12-22`
- Source: `br-lively-sound-ak7ixm0b`

The snapshot was restored to a separate non-default rehearsal branch:

- Branch: `br-patient-credit-akw6ppgm`
- Name: `raven23-auth-migration-restore-rehearsal-2026-12-22`
- Restore status: `restored`, branch state: `ready`.

Read-only comparison of source and restored branch matched:
- Public table inventory: 10 tables.
- Migration ledger: 9 rows, same names and ordering.
- Aggregate rows: users 96, personal access tokens 18, sessions 110, jobs 0, failed jobs 0, cache 22.

No production schema, migration ledger, user record, token or session was changed. No restore was finalized over the production branch.

## 4. Root cause and code correction

The active Render web service is configured with automatic deploy disabled and still reports deployed source commit `c66e00390e0ce6ddaa2a3f3580b85303ee6d0795` (30 November). The service therefore does not run the latest Backend source or its latest readiness behavior.

Backend commit `553fd9475675ae799cb3669552d02256b12083ae` added the account profile/preferences/device tables and required columns to readiness checks. Commit `d771bf9ffb68da78056972968d7d681a5622d382` added a regression test proving the API returns HTTP 503 rather than claiming ready when the account foundation schema is incomplete.

Google Sign-In remains a separate issue. The client reports Google Play Services `ApiException: 10`; repository checks only prove local package/client-ID/fingerprint metadata consistency and do not prove that the matching Android OAuth client is registered in Google Cloud Console.

## 5. CI evidence

On Backend SHA `d771bf9ffb68da78056972968d7d681a5622d382`:
- Docker Validation #891 — SUCCESS.
- Authentication Regression #513 — SUCCESS.
- Security Scans #637 — SUCCESS.
- Pint #635 — SUCCESS.

On App SHA `85bf7e41b9a62111e35e8d7d89b6721734f285a7`:
- Local Android APK Build #419 — SUCCESS.
- Laravel HTTP Integration #15 — SUCCESS.

These are CI and synthetic PostgreSQL/HTTP results; none is a production migration or a live Google OAuth test.

## 6. Release gate and reason for hold

The current production Neon branch lists only the `neondb_owner` PostgreSQL role. No separate least-privileged application role or dedicated migration role is present in the branch role inventory. The security policy requires:
- `DB_URL` to use a non-DDL application role.
- `DB_MIGRATION_URL` to use a separate migration-only role and never be passed to the web runtime.
- The migration role to have the minimum schema privileges needed for migrations.
- Application privileges to be explicitly granted on existing and newly created tables/sequences.

A workflow that consumes a database URL also needs a secret-delivery mechanism. Current repository workflows do not provide a production migration runner, and the Render service is on a Free web-service plan, which does not provide Dashboard Shell/SSH. Render Cron Jobs do not offer a free compute plan. No paid Render service was created or upgraded.

The owner authorized a production snapshot as the first step toward repair. This report records the snapshot and isolated restore only; applying migrations, creating roles, changing Render secret values, or deploying the production service has not yet occurred.

## 7. Required next action

Obtain explicit approval to create the production PostgreSQL application/migration roles and to update the corresponding Render environment secrets. Then add a guarded, manual GitHub Actions migration runner that accepts secrets only from GitHub Actions Secrets, first rehearses against the restored branch, and requires a separate explicit production target/confirmation. After the migration ledger and schema are verified, update the Render application connection to the limited application role, deploy the tested Backend commit with auto-deploy still disabled, and verify readiness/authentication without creating another account.

## 8. Disposition

- Auth code and readiness regression: implemented and CI-accepted.
- Production backup and isolated restore comparison: accepted for this snapshot.
- Production migration: BLOCKED pending separate-role/secret authorization and migration runner.
- Render deployment: WAITING_DEPENDENCY on successful migration and app-role configuration.
- Google Android OAuth: WAITING_EXTERNAL on Google Cloud OAuth client registration and live-device re-test.
- No production data deletion, reset, truncate, migration, role creation, secret change, service upgrade, or deployment occurred.
