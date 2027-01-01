# Phase37 — Playback Diagnostics ingestion and aggregate ADMIN contract

- **Status:** IN_PROGRESS — source audit and contract design only.
- **Date:** 1 January 2027.
- **Repository:** `m5ham3ds/RAVEN23-BACKEND`.
- **Companion client:** `m5ham3ds/RAVEN23`.
- **Companion console:** `m5ham3ds/RAVEN23-ADMIN`.
- **Previous accepted phase:** Phase36 Billing & Finance.
- **Runtime changes in this opening audit:** none.

## Current Backend findings

No first-party player-diagnostic ingest model, route, migration, retention policy or ADMIN aggregate endpoint exists. The existing `QueueWorkerTelemetry` is infrastructure/queue telemetry, not playback telemetry. Existing Mixpanel events do not become Backend records and are not imported.

## Proposed endpoints (draft only)

### Client ingest

`POST /api/v1/diagnostics/playback`

- Requires a valid authenticated app account and a separate explicit opt-in preference from the client.
- The client must not send if consent is OFF. Consent is not inferred from login, account state, device registration or Mixpanel.
- Accept only a versioned bounded batch (initial proposed cap: 10 events or 16 KiB, whichever is reached first).
- Require an event UUID and idempotent uniqueness; event time is bounded to a small clock-skew window.
- Apply a dedicated per-account rate limit (initial proposed ceiling: 20 event records per hour per account; tune only after synthetic load proof).
- Derive version/build/platform from the validated `X-RAVEN23-VERSION`, `X-RAVEN23-BUILD` and `X-RAVEN23-PLATFORM` request headers. Do not trust arbitrary client strings for these dimensions.
- Upload failure is non-blocking and must not affect playback, navigation or authentication.

### ADMIN aggregates

`GET /api/v1/admin/support/playback/overview`

- Requires proposed `support.playback.read`, separate from dashboard, finance, users, devices and audit permissions.
- Returns date-windowed aggregates only: event counts, consented sample volume, app versions/build/platform, media type/surface, canonical provider, normalized failure category, startup/buffering distribution and subtitle-failure counts.
- Does not return a raw event list, user email, user ID, stable device ID, content title/ID, channel identifier or an event payload.
- Use a minimum cohort threshold (proposed 10 distinct consenting accounts) before exposing any dimension combination. Suppress smaller cells rather than returning a potentially identifying breakdown.

Paths and limits above are design proposals, not implemented API contracts. They must be finalized with the client and Admin tests before routes are created.

## Proposed v1 allow-list

Allowed fields only:
- `schema_version`, `event_id` (UUID), `event_type` finite enum;
- `media_type`, `surface`, `provider_key` from server/client-shared enumerations;
- `failure_category`, `reason_code`, `outcome` from finite enumerations;
- bounded integer `startup_ms`, `watched_ms`, `buffering_ms`, `buffer_count`, `error_count`, `source_switch_count`;
- optional coarse `network_class`, only where it adds operational value.

All unknown keys and arbitrary nested objects must be rejected, not silently persisted. No raw exception string or stack trace is accepted. Do not accept caller-supplied account/device identity or app version/build/platform fields.

## Never ingest

- media, stream, manifest, subtitle, scraper, proxy or provider URLs;
- authorization headers, cookies, tokens, API keys, credentials or session IDs;
- user email/name/username, stable device fingerprint or installation UUID;
- TMDB ID, title, season/episode identifiers, live channel IDs, playlist IDs or search terms;
- Mixpanel distinct ID, raw Mixpanel property map, raw error message or stack trace;
- free-form support notes in this initial diagnostics phase.

## Storage, deduplication and deletion

- Prefer compact event rows with only allow-listed typed columns and bounded time fields. Never persist the original client JSON blob.
- Use a database uniqueness constraint on event UUID and a documented replay response.
- Use authenticated user identity transiently for authorization/throttling. If distinct-consenting-account aggregates are required, derive a keyed server-side pseudonym; never return it to the client or ADMIN. Document rotation and deletion implications before migration.
- Draft event retention is 30 days, followed by a scheduled and testable purge. The scheduler's actual execution evidence must be part of acceptance; a configured schedule alone is not proof.
- Aggregation windows are bounded (7/30 days), query plans are indexed and rate-limited, and small cohorts are suppressed.

## Tests required

- missing/false consent prevents client HTTP submission;
- normal playback and screen navigation remain unaffected if reporting fails;
- validation rejects unknown, nested, overlong, negative, out-of-range or forbidden properties;
- no account/device/content/URL/token/error text reaches persistent event columns;
- authentication, per-account throttling, duplicate UUID idempotency and event-time boundaries;
- aggregate results group provider/category/version/platform/time correctly and suppress cohorts below threshold;
- expiry/purge deletes records beyond retention;
- `dashboard.read` and `billing.read` do not grant `support.playback.read`;
- regular user tokens cannot call the Admin aggregate route;
- Docker SQLite/PostgreSQL, auth, Pint and security gates pass.

## Out of scope

This phase does not add payment changes, external providers, an automatic always-on worker, a raw event browser, direct user/device lookup, live stream probing, or a helpdesk ticket lifecycle. A future ticketing feature must have a separately approved user-submitted case, privacy and operator workflow contract.

## Current phase decision

Phase37 is opened at audit/design only. Do not implement a migration, ingest route or Admin page until explicit client consent and the finite v1 payload are implemented together and tested.