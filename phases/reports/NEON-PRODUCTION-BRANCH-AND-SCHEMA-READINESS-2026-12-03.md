# Neon Production Branch and Schema Readiness — Read-only Inspection

**Inspection date:** 3 December 2026  
**Repository:** `m5ham3ds/RAVEN23-BACKEND` only  
**Database project:** `raven23-database`  
**Project ID:** `old-forest-30208548`  
**Branch:** `production` (`br-lively-sound-ak7ixm0b`)  
**Database:** `neondb`  
**Inspection mode:** metadata and read-only catalog/ledger queries only; no user records were selected or changed.

## 1. Executive result

The Neon account connection succeeded. The default `production` branch was initially reported as `archived`. A read-only branch catalog inspection accessed it; Neon automatically unarchived it. A subsequent branch read reported `current_state=ready`, and its read-write compute endpoint reported `current_state=active`.

The branch is accessible now, but it is **not yet accepted as schema-compatible with the current Backend main**. The live migration ledger contains 9 records and ends at `2026_11_21_000005_reconcile_guest_account_flag`; the repository currently contains 25 migration files, through `2026_11_29_000021_add_public_sharing_to_user_playlists.php`. Sixteen repository migrations are not recorded as applied in this database. The inspected database exposes 10 public tables, whereas the current application migration history creates substantially more tables and domains.

**Disposition: HOLD — do not run migrations or connect production traffic to this database until its role and intended state are confirmed.** The mismatch may mean this Neon project is a bootstrap/older environment or that it is not the database currently used by Render. The Render secret value was not read, so that relationship is unverified.

## 2. Project and branch metadata

| Item | Observed value |
|---|---|
| Neon organization plan | Free |
| Project | `raven23-database` |
| PostgreSQL version | 18 |
| Project region | `aws-us-west-2` |
| Branch | `production` |
| Default branch | Yes |
| Branch state before access | `archived` |
| Branch state after read-only access | `ready` |
| Read-write compute after access | `active` |
| Branch protected | No |
| Branch logical size reported | 32,702,464 bytes (about 31.2 MiB) |
| Compute range | 0.25–2 CU |
| Pooler metadata | `pooler_enabled=false`; pooled hostname was also returned |
| Project IP allowlist | Empty |
| Public connections blocked | No |

No connection string, database password, API token, credential value, Render secret or user record was retrieved. No project, branch, endpoint, bucket or role was created or modified.

## 3. Branch archiving behavior and availability

Neon's official branch-archiving documentation says branches can be automatically archived when both conditions apply: the branch is older than 14 days and has not been accessed in the previous 24 hours. Accessing or querying an archived branch automatically starts unarchiving; no manual restore operation is required. The documentation also states that branch archiving cannot be fully disabled, and protected branches are supported on paid plans.

Official reference: https://neon.com/docs/guides/branch-archiving

The observed timeline is consistent with this lifecycle: the branch was created on 18 November 2026, had last activity before the archive event on 2 December, and became `ready` after the 3 December read-only inspection.

**Important Free-plan limit:** the branch is ready now, but permanent exemption from automatic archiving is not available under the current Free plan. No paid upgrade or branch-protection change was attempted or authorized. Automatic archiving is not the same as deletion; first access automatically unarchives the branch, but the first query may take longer.

The project metadata currently has no IP allowlist and does not block public connections. This was observed, not changed. It must not be interpreted as a reason to expose database credentials or remove application authentication, TLS or least-privilege controls. The application should connect through a controlled server-side credential.

## 4. Read-only schema and migration evidence

The catalog returned these 10 public tables:

- `cache`
- `cache_locks`
- `failed_jobs`
- `job_batches`
- `jobs`
- `migrations`
- `password_reset_tokens`
- `personal_access_tokens`
- `sessions`
- `users`

Read-only query of `public.migrations` returned exactly 9 rows. The latest applied record is:

`2026_11_21_000005_reconcile_guest_account_flag` (batch 5).

The current GitHub `main` migration directory contains 25 migration files in total, including the three Laravel base migrations. The 9 database ledger rows comprise 8 migration names that still exist in the current repository plus one historical row, `2026_11_18_153036_create_personal_access_tokens_table`, whose migration file is no longer present in `main`. Of the 25 current repository migration files, 17 are not recorded in the database ledger (the migrations dated `2026_11_22` through `2026_11_29`). The historical row must be preserved; it is not a current migration file and is not a duplicate of the current `2026_11_18_000002_ensure_personal_access_tokens_table` migration.

The inspected `users` table includes `username`, `profile_id`, `photo_url`, `provider`, `google_id`, `is_verified`, `is_account_verified` and `is_guest`; the `personal_access_tokens` table also has the current `device_id`, `device_name` and `platform` columns and the expected primary, token-unique, expires-at and device lookup indexes. These observations narrow the mismatch: the current auth/token base is substantially present, but all 17 later data-domain migrations are still absent. This is catalog-only evidence; it does not prove row-level data integrity or ownership.

No migration was executed. No `INSERT`, `UPDATE`, `DELETE`, DDL, seed, restore or write query was run. No row contents from `users` or other user-data tables were retrieved.

## 5. Risks and required reconciliation

1. **Environment identity is unverified.** Do not assume this is the database currently used by Render until the Render environment's database host/project identity is checked without copying or exposing its password.
2. **Migration drift is confirmed and now counted precisely.** There are 17 current repository migrations absent from the Neon ledger, plus one historical ledger row with no current file. Do not run `php artisan migrate` against this database as an exploratory fix. First confirm that it is the intended target, take and verify a backup, inspect existing rows/constraints, and review a migration plan on an isolated PostgreSQL 18 clone with synthetic data. A disposable CI rehearsal is being added to model the Neon catalog/ledger shape without copying production data.
3. **No data-loss assumption.** The absence of recent migration entries does not prove that the database contains no meaningful user data. Never reset, recreate or overwrite it to make the schema match.
4. **Pooler state is unconfirmed.** The endpoint metadata returned `pooler_enabled=false`, although a pooled hostname was exposed. The actual Render connection mode was not inspected. Verify direct migration connection and pooled application connection separately before integration.
5. **Free-plan availability is conditional.** Branch auto-archiving, quotas and compute behavior must be included in availability expectations. “Ready now” is not a guarantee of always-on compute or unlimited usage.
6. **Network posture needs a deliberate review.** The current project metadata reports no IP allowlist and public connections are not blocked. Do not broaden access further; keep credentials server-side, use TLS, separate app and migration roles, and grant only required privileges.

## 6. Recommended next sequence

1. Confirm in Render's dashboard whether the configured database host belongs to Neon project `old-forest-30208548`, without revealing or pasting the secret.
2. If it is the intended database, confirm whether this is a bootstrap database or an older live schema; take a verified encrypted backup before any migration work.
3. Compare its migration ledger and table inventory with the current `main` migrations using a disposable clone/branch; review compatibility, existing records, and safe forward-only migration behavior.
4. Only after the comparison passes and the target is approved, execute a separately reviewed migration operation using the dedicated migration role. Do not put migration credentials in the web runtime.
5. Keep the application provider-neutral: Neon is the current database candidate, not a permanent dependency. PostgreSQL portability and an independently tested exit path remain mandatory under D-057.

## 7. Boundaries

- Read-only inspection only; automatic unarchive was the only service lifecycle change observed as a consequence of access.
- No branch rename, protection, IP allowlist, endpoint setting, pooler, plan, credential, secret, database schema or user data was changed.
- No Render environment variable or secret value was inspected.
- No Cloudflare R2 resource or credential was created.
- No AWS resource or deployment was created.
- No interaction with `m5ham3ds/RAVEN23` occurred; D-054 remains active.
- Repository changes associated with this report are documentation-only and target `main` only.


## 8. Corrected migration ledger reconciliation

The precise set arithmetic is:

| Item | Count |
|---|---:|
| Current `main` migration files | 25 |
| Existing Neon ledger rows | 9 |
| Current migration names already recorded in Neon | 8 |
| Current `main` migrations not recorded in Neon | 17 |
| Historical Neon migration row whose file is absent from `main` | 1 |
| Expected ledger rows after applying all current pending migrations once | 26 |

The old ledger row is retained as history. Do not delete it, fabricate a matching migration file, rename the current `000002` migration to imitate it, or edit the database ledger manually. The current `000002_ensure_personal_access_tokens_table` migration already validates and preserves an existing Sanctum token table.

The Neon `users` and `personal_access_tokens` schemas were described read-only. The current catalog contains the profile/auth columns and Sanctum device metadata required by the migrations already recorded in the ledger. Later migrations create the missing user-data, sync, playlist, wellness, private-media, notification, subscription and wallet domains; migration `000007` also performs profile/preferences/device backfills from existing user and token rows. Those backfills must be rehearsed with synthetic legacy rows before any real database migration is considered.

A PostgreSQL 18 CI rehearsal is being added to reproduce:
- the same 10-table legacy catalog;
- the same 9 migration-ledger entries, including the one historical orphan row;
- one synthetic account, Sanctum token/device, session, cache entry and queued job;
- all 17 currently pending repository migrations, including PostgreSQL-specific append-only triggers;
- idempotent second `artisan migrate` execution and preservation of the original synthetic rows.

This rehearsal uses a separately created PostgreSQL 18 CI database and a non-superuser migration role. It does not connect to Neon, copy production records or alter the existing Neon branch. CI acceptance remains pending until the new Docker workflow run completes successfully.
