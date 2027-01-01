# Phase37 — Playback Diagnostics ingestion and aggregate ADMIN contract

- **Status:** ACCEPTED — Backend consent/ingest/aggregate contract and all required Backend CI gates passed. Production deployment remains separate.
- **Date:** 1 January 2027.
- **Repository:** `m5ham3ds/RAVEN23-BACKEND`.
- **Companion client:** `m5ham3ds/RAVEN23`.
- **Companion console:** `m5ham3ds/RAVEN23-ADMIN`.

## Client-v1 API

- `POST /api/v1/diagnostics/playback/consent`: authenticated non-guest account only; explicit consent version 1; revocation stops future ingest.
- `POST /api/v1/diagnostics/playback`: separate active consent required. Requires top-level `schema_version: 1`, a batch of 1–10 typed records, at most 16 KiB, unique UUIDs, and timestamps within ±15 minutes.
- Per-account rate ceiling is 20 event records per hour (configurable). Duplicate UUIDs are idempotent.
- Server derives version/build/platform from validated `X-RAVEN23-VERSION`, `X-RAVEN23-BUILD` and `X-RAVEN23-PLATFORM` headers.
- The strict allow-list exactly matches the RAVEN23 v1 DTO: `occurred_at`, finite event/media/surface/provider/failure/reason/outcome/network enumerations, and bounded integer startup/watch/buffering/count metrics. Unknown properties and nested blobs are rejected.
- Optional `failure_category`, `network_class`, and `startup_ms` use safe storage defaults or null; no raw provider or network label is accepted.
- Account identity is transiently HMAC-pseudonymized with a server secret. No account ID, email, stable device ID, content ID/title, channel ID, URL, token, raw error or Mixpanel properties are stored.

## Database and retention

- Consent is stored separately and can be revoked.
- Event UUID is a primary key for idempotency.
- Server receipt time `created_at` remains separate from client event time `occurred_at`.
- Migration 000037 is immutable. Migration 000038 adds nullable `occurred_at` so already-migrated databases upgrade without rebuilding the diagnostics tables; new events always receive a validated timestamp.
- The 30-day pruning command removes only expired event rows. Scheduler execution still needs deployment evidence in the target environment.

## Aggregate-only ADMIN API

- `GET /api/v1/admin/support/playback/overview?days=7|30` requires the separate `support.playback.read` permission.
- A minimum cohort of 10 distinct consenting accounts is required for any summary or grouped dimension. Smaller cohorts return a suppressed response with empty groups and no raw rows.
- Returns aggregate report counts, startup/playback/buffering/slow-start/provider/network/subtitle/decode dimensions and grouped provider, failure, version/build/platform and surface values.
- No raw event browser, account lookup, device lookup or event-level detail endpoint exists.

## Tests

- Consent/revocation, guest rejection, UUID deduplication, trusted version headers and unknown-field rejection.
- Client-v1 enum acceptance (including anime, quickjs, subtitle failure and partial outcome), optional field defaults and event-time persistence.
- ±15-minute event clock-skew check, 16 KiB batch cap, 10-event batch cap and per-account rate ceiling.
- Cohort suppression below ten distinct accounts, permission isolation from dashboard/billing, aggregate-only response and 30-day pruning.
- Docker SQLite/PostgreSQL feature tests, Auth Regression, Pint and Security Scans all passed on the accepted source head (see final CI record below).

## Final CI acceptance — 1 January 2027

- Accepted Backend source SHA: \`cd2c09b5f6dd7fe2d7ef4fe4123456045ecea253\`.
- Docker / Neon PostgreSQL rehearsal [#1124](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/53196060013): **SUCCESS**, 32/32 steps, including migration rehearsal and backup/restore validation.
- Authentication Regression [#746](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/53196059988): **SUCCESS**.
- Pint Format Validation [#868](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/53196060021): **SUCCESS**.
- Security Scans [#870](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/53196060017): **SUCCESS**.
- The Docker rehearsal count assertion was updated to the reviewed 43 current migration files and 44 final ledger rows (one historical row is retained); it still validates the actual pending migrations and idempotent second migration pass.
- Migration 000037 remains unchanged. Migration 000038 adds nullable \`occurred_at\` for databases where the original diagnostics tables are already present.
- The application client and ADMIN CI also passed on their accepted heads; app consent/runtime tests cover absent opt-in, guests, revoke, delayed auth, account changes and the typed allow-list; ADMIN tests cover authorized aggregates, privacy suppression and denied access.

## Production rollout boundary

- \`PLAYBACK_DIAGNOSTICS_HASH_KEY\` is supported for pseudonymous account hashing; \`APP_KEY\` is the configured fallback. Do not expose either value in logs or reports.
- Migration \`000038\` must be applied to the target database before production ingestion is enabled.
- Laravel Scheduler must be running for \`playback-diagnostics:prune\`, scheduled daily at 04:20 UTC, to enforce the configured 30-day retention.
- These CI runs do not claim a live Render deployment, successful production migration, scheduler execution or production telemetry receipt. The client remains fail-closed when server consent synchronization is unavailable.
