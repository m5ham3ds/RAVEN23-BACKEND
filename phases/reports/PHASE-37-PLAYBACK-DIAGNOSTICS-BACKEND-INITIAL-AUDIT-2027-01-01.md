# Phase37 Backend initial audit — 1 January 2027

**Status:** ACCEPTED — this file is the historical initial audit; implementation and Backend CI acceptance are recorded below.

## Source review

Inspected the current Backend route table, admin controllers, models, migrations, queue telemetry, Phase35 System Health and Phase36 Billing & Finance implementations.

## Findings

- No playback-diagnostic ingestion endpoint or model/table exists.
- No ADMIN endpoint aggregates player error/provider/subtitle telemetry.
- Existing queue-worker telemetry concerns infrastructure job execution only; it cannot represent player sessions or playback health.
- No dedicated user-consent record or diagnostic retention policy currently exists for first-party playback telemetry.
- No support-ticket data model/API is present in this slice.

## Proposed boundary

- New user ingest is explicit-opt-in and authenticated, never implicitly enabled because Mixpanel is enabled.
- Only finite, bounded typed metrics are accepted. Raw JSON is not stored.
- No media URL, content/channel ID, account/device identity, auth header/token, session ID, stack trace, free text or Mixpanel identity.
- Admin receives aggregate-only data under a dedicated `support.playback.read` permission with low-volume cohort suppression.
- Proposed initial retention is 30 days with a tested scheduled purge.

## CI/current source boundary

Phase36 implementation SHA `1a34742360bb04821ff103e2a3a027a8553867a8` passed Docker #1114, Auth #736, Pint #858 and Security #860. A docs-only reconciliation to `65af0bf54a1ffcac7039362c3c154bcd5cd9871c` triggered Docker #1115 and Security #861; these were still running at the time of this audit. No Phase37 runtime source has been included in those builds.

## Next

Finalize the typed allow-list with the client and ADMIN, implement explicit opt-in and client redaction first, then build authenticated ingest, retention, aggregate API and UI. Cross-repository HTTP tests must prove the consent and privacy boundary end-to-end.

## Final implementation and CI acceptance — 1 January 2027

Accepted Backend source SHA: \`cd2c09b5f6dd7fe2d7ef4fe4123456045ecea253\`.

- Docker / Neon PostgreSQL rehearsal #1124 passed (32/32 steps).
- Auth Regression #746, Pint #868 and Security #870 passed.
- Client v1 ingestion now accepts only the shared typed allow-list, requires explicit authenticated non-guest consent, validates event time and bounded batch/metrics, deduplicates UUIDs, rate-limits, stores only pseudonymous account hashes and expires rows after 30 days.
- Migration 000037 was restored unchanged; the additive migration 000038 stores client event time for already-existing installations.
- ADMIN aggregate API remains separately protected by \`support.playback.read\` and suppresses cohorts below ten distinct consenting accounts.
- Client and ADMIN companion CI gates passed. Production target migration, scheduler execution, hash-key configuration and actual deployed telemetry remain separate rollout checks.
