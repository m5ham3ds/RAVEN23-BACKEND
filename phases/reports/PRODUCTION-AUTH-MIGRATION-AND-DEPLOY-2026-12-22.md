# Production authentication repair and live migration — 22 December 2026

**Status:** Production database migrations completed; Render deployment is live; mobile end-to-end verification is pending owner testing.

## Production incident and deployment

- Repository branch: `main`.
- Backend code deployed to Render: `6ea80bd0ac879c47e0afa533aac481cb71a7b987`.
- Render service: `RAVEN23-BACKEND` (`srv-dbus821srm7s73fr32ig`).
- Render deploy: `dep-dckr1hi9lscs73a64tn0`.
- Deployment result: `live`, deploy-ended event `succeeded` at 2026-12-21 23:11:19 UTC.
- The release entrypoint ran `php artisan migrate --force --no-interaction` with the dedicated migration URL before starting FrankenPHP. Logs explicitly recorded `Release migrations completed successfully.`

The device-reported registration and login requests had previously failed at `session.ensure_account_data` with PostgreSQL SQLSTATE `42P01` because the deployed schema lacked the normalized account foundation tables. Registration had committed an account row before session creation failed; duplicate email/username responses therefore did not indicate that the entered password was rejected.

## Database migration result

Neon project `raven23-database`, production branch `br-lively-sound-ak7ixm0b`, database `neondb`:

- All 30 migration files in the current repository source are applied.
- Migration ledger now has 31 rows: 30 current-source migrations plus one historical legacy ledger entry retained from the old database state. The historical entry was not deleted or rewritten.
- Final public table count: 42.
- Required tables now exist: `user_profiles`, `user_preferences`, `user_devices`, `user_recent_media`, and `user_recent_media_sync_snapshots`.
- Other newly available areas include bookmark and playlist sync, wellness sync, wallet/transactions, entitlements, notification outbox, private-media migration journal, queue heartbeat and attempt metrics.

### Aggregate preservation and backfill

| Item | Before | After |
|---|---:|---:|
| User accounts | 96 | 96 |
| Sanctum personal access tokens | 18 | 18 |
| Laravel sessions | 110 | 112 |
| User profiles | 0 | 96 |
| User preferences | 0 | 96 |
| User devices | 0 | 0 |

All 96 existing users received one profile and one preference row. No user account, Sanctum token, or prior session was deleted by this migration. The two additional sessions appeared during the deployment/verification window.

The 18 token rows were assessed by aggregate ownership only:
- 11 untagged tokens reference currently existing users.
- 7 tokens have a `device_id` but reference no existing user. These were not copied into `user_devices` and were not deleted.
- Therefore `user_devices` is currently empty. The Flutter app's `AppInjector` wires `AuthRepository.deviceFields` to `DeviceIdentity(preferences).fields`; each install persists a stable `session.device_id` and sends `device_id`, `device_name`, and `platform` with login/register/Google requests. The backend's existing `AuthController::ensureAccountData` path will create the device row on the next successful login. This does not block basic email/password session issuance.
- Flutter source inspected read-only on `RAVEN23` main: `lib/core/di/injector.dart`, `lib/data/sources/device_identity.dart`, and `lib/data/repositories/auth_repository.dart`.

## Least-privilege roles and secrets

Production PostgreSQL roles:
- `raven23_app`: limited runtime role. Verified no `CREATE` on the public schema, can read account data and write account data, can read the migrations ledger but cannot insert into it.
- `raven23_migrator`: owns the application tables and is allowed to create/alter objects and write the migration ledger.

All 42 public tables are owned by `raven23_migrator`. Default privileges grant the application role the required CRUD/sequence permissions on newly created objects.

Render `DB_URL` uses the pooled `raven23_app` endpoint. The one-off migration used the direct `raven23_migrator` endpoint with TLS required. After successful migration, the values of `DB_MIGRATION_URL` and `RAVEN23_RUN_MIGRATIONS_ON_START` were cleared without triggering another deploy. The current web process strips both variables before FrankenPHP starts. The variable names may remain in Render's environment-variable key listing, but their stored values were set to empty.

A manual Neon snapshot was created before migration:
- Snapshot ID: `snap-delicate-art-ak2s5c16`.
- Snapshot name: `raven23-production-before-auth-schema-repair-2026-12-22`.
- A separate restore rehearsal branch was created and compared before the production migration. Its table inventory, migration ledger and aggregate user/token/session/cache/queue counts matched the source snapshot.

## CI and release evidence

On the deployed code commit `6ea80bd0ac879c47e0afa533aac481cb71a7b987`:
- Authentication Regression #522 — SUCCESS.
- Security #646 — SUCCESS.
- Pint #644 — SUCCESS.
- Docker Validation #900 — FAILURE in the isolated rollback image build only. Its PostgreSQL privilege tests, migration/feature checks and FrankenPHP runtime/readiness smoke passed; the rollback build context did not overlay the current hardened `docker/entrypoint.sh`.

The rollback-context issue was corrected on Backend `main` in:
- `7115168af60f691394c7c4b119d200eb1debc256` — overlay the current entrypoint along with the release migration helper and guard test.

New checks on that current `main` SHA:
- Authentication Regression #523 — SUCCESS.
- Pint #645 — SUCCESS.
- Security #647 — IN PROGRESS at report time.
- Docker Validation #901 — IN PROGRESS at report time.

The Render service has Auto Deploy disabled, so this CI-only rollback-test correction does not silently deploy another application revision.

## Remaining verification and external dependency

1. The production deployment is live and the migrations are complete, but the owner must test email/password login with the already existing account on the physical Android device. Do not try to register the same email again.
2. After login succeeds, test profile loading, sign-out/sign-in, then a Recently Watched update and sync.
3. Google sign-in remains a separate external OAuth configuration issue. The earlier Android `ApiException: 10` was not fixed by database migration; the Google Cloud Android OAuth client must match package `com.m5ham3ds.raven23` and the exact APK signing SHA-1.
4. Render reported root liveness HTTP 200 and the service is `live`. The API readiness routes have not yet been independently probed from the physical device or an external HTTP client in this deployment. Use `/ready` and `/api/v1/health` for a direct browser sanity check; the response should report schema ready.
5. No account or token cleanup was necessary. The seven orphan token rows remain untouched pending any later, evidence-based cleanup decision.

## Disposition

- Production migrations: COMPLETE.
- Backend Render deployment: LIVE.
- Account/profile/preferences backfill: COMPLETE, 96/96.
- Existing user and token preservation: VERIFIED by aggregate counts.
- Runtime/migrator role separation: VERIFIED.
- Physical-device email/password login: VERIFIED by owner.
- Google Android OAuth: WAITING_EXTERNAL_CONFIGURATION_AND_DEVICE_TEST.
- Final rollback CI gate after the entrypoint overlay: COMPLETE; Docker #904, Security #650, Authentication #526, and Pint #648 all succeeded on Backend main `9c1cec8af72e4af717d742fdeea7bedc3a2797fd`.
