# PHASE 15 — Public Announcements & In-App Message Read API

**Status:** PROPOSED / ENTRY BLOCKED at 15A — contract and publication decision only.  
**Date:** 2026-12-06  
**Backend baseline:** `main` @ `f17ddd41b02bb0c7303ae41a0531bcec2277eb87`  
**Flutter consumer:** RAVEN23 PHASE65B — the local presentation queue is now independent of push, but announcement polling is disabled by default.

## 1. Verified reason for this phase

The Flutter app contains:
- `AnnouncementRepository.fetchActive()`, which requests `GET /api/v1/messages/active` and expects a `success: true` envelope with a `messages` array;
- `PushMessageRepository.fetch(id)`, which requests `GET /api/v1/push/messages/{id}` and expects a `success: true` envelope with a single `message` object;
- `PushMessageController`, which keeps private message content behind the current Laravel session and rejects responses after an account/token switch.

Those repositories and their tests are client-side code only. A fresh read of this Backend's `routes/api.php`, `contracts/api-v1.json`, and current feature/API inventories found **neither read endpoint**. Existing `POST /devices/register` and `POST /push/subscriptions` routes store device/subscription associations only; they do not send Push or expose announcement content. The notification outbox is an outbound queue boundary, not an announcement catalog.

This phase is the Backend contract prerequisite for app PHASE65B. It must not be reported complete simply because Flutter repositories or fake-Dio tests exist.

## 2. Owner decisions and non-goals

- D-050/D-051 remain active: **do not select FCM, OneSignal or any other Push provider** until the complete Backend development plan is finished and the owner explicitly reopens provider selection.
- Keep `RAVEN23_PUSH_ENABLED=false` and `RAVEN23_PUSH_PROVIDER=none`.
- Do not add a sender SDK, provider credentials, REST keys, service-account JSON, real campaigns, provider workers or external resources.
- Do not add Filament/admin-panel dependencies or an unprotected public write endpoint to publish messages.
- Do not claim live announcements are available while their source-of-truth and operator publication workflow are unresolved.
- Keep subscription registration, message-content reads and outbound delivery as separate capabilities.

## 3. Proposed read contracts

The public route prefix is `/api/v1`.

### 15B — `GET /api/v1/messages/active`

**Authentication:** public read-only.  
**Purpose:** retrieve public, non-account-specific announcements for the shared phone/TV in-app presentation queue.

Proposed response:

```json
{
  "success": true,
  "messages": [
    {
      "id": 42,
      "title": "Service notice",
      "body": "A public announcement",
      "image_url": null,
      "action_url": null,
      "button_text": null,
      "display_type": "modal",
      "starts_at": null,
      "ends_at": null
    }
  ]
}
```

Required behavior:
- `id` is a positive stable integer; `title` is non-empty; `body` is a string (empty is allowed).
- Optional fields use the exact Flutter DTO names: `image_url`, `action_url`, `button_text`, `display_type`, `starts_at`, `ends_at`.
- `display_type` is allowlisted to `modal`, `bottom_sheet`, or `banner`.
- Only messages inside their active time window are returned; timestamps are ISO-8601 UTC.
- Public URLs must be HTTPS and constrained by an approved host policy. No arbitrary script/data/file schemes.
- The response is an allowlisted public DTO, never a model dump. It must contain no user ID, subscription ID, bearer token, provider payload, private message content or operator-only field.
- Compute an ETag from a deterministic normalized payload. Honor `If-None-Match` with `304 Not Modified`; send `Cache-Control: public, no-cache`.
- Return an empty `messages` array when no public announcement is active.

### 15C — `GET /api/v1/push/messages/{id}`

**Authentication:** optional for public content; mandatory for private/account-targeted content.  
**Purpose:** resolve a generic Push click into message content only after the app has checked the current Laravel session.

Required behavior:
- Accept only the stable ID format approved in the final contract. The Flutter client currently expects a UUID v4; any alternative requires an app contract update and regression tests.
- Return `{success:true,message:{...}}` only after visibility and authorization checks.
- Public messages may be fetched without an account; private messages require a valid Sanctum bearer token and an owner-scoped association.
- Unknown/private-not-owned/revoked/expired private content must not reveal whether another account's record exists; use a consistent not-found response.
- Responses use `Cache-Control: private, no-store`; never place private content in public caches or Push payloads.
- Return only fields consumed by Flutter, including an explicit `private` boolean and active-window fields.
- Message content is not authentication. A device/subscription ID or Push click payload must never grant access to private content.

## 4. Source-of-truth and operator publication — decision required

The current Backend has no persisted announcement catalog, no push-message read model, and no admin-panel dependency/authorization surface. Select a source-of-truth and auditable operator workflow before storage or write endpoints are built.

Candidate approaches (none is selected):
1. **Versioned config-as-code/GitOps:** reviewed JSON/YAML, strict schema validation in CI, atomic release publication. Auditable; edits are release-coupled.
2. **Database snapshot plus protected operator command:** a schema-versioned record/revision, validated complete snapshot, atomic publication through a protected command/workflow. Requires an explicit migration and authorization/audit model.
3. **Administration UI:** only after an owner decision on administrator identities/roles and a framework/security assessment. The current Backend does not include Filament; do not infer an admin panel exists.

A read-only public endpoint does not imply a write endpoint. No option is authorized merely by being listed.

## 5. Data separation and lifecycle

- Public announcements and account-private push messages have separate visibility scopes and DTO allowlists.
- The public active-announcement feed never includes private queue/outbox rows.
- A queued outbound notification/outbox record is not an announcement source-of-truth.
- For private messages, the Push payload contains only a generic app-opening indication and opaque message identifier; actual title/body/link are fetched with the authenticated Laravel session.
- Message IDs are stable, validated and unguessable where needed. Ownership is checked on the server for every private read.
- Message read endpoints remain useful without any provider sender. Provider delivery, device registration and in-app content reads are distinct capabilities.

## 6. Implementation slices and acceptance

| Slice | Work | Exit criteria |
|---|---|---|
| 15A — Contract and publication decision | Approve public announcement source, operator publication workflow, private-message ownership model, stable ID format, DTO allowlist, URL policy, cache and retention rules. | Owner decision recorded; reviewed schema/data classification; no route/storage code assumed before approval. |
| 15B — Public announcements store + read API | Implement the selected source and `GET /api/v1/messages/active`, manifest entry, deterministic ETag/304 and validation. | Public feature tests, SQLite/PostgreSQL parity, cache/304 tests, malformed payload and no-private-field assertions. |
| 15C — Private/public message resolver | Implement `GET /api/v1/push/messages/{id}` with explicit public/private scope and Sanctum ownership checks. | Unauthenticated public read, authenticated owner read, cross-account 404, revoked token, expiry, no-store headers and ID validation tests. |
| 15D — Flutter contract and cache acceptance | Validate both endpoint envelopes against the Flutter DTO and exercise the disabled-by-default flag, offline cache, account switching and public/private presentation boundaries. | Flutter tests, Android ABI/offline suite and Backend full CI pass on matching contract revision. |

## 7. Security and privacy gates

- Public endpoints use rate limits and response-size bounds.
- Published values are validated before becoming active.
- Public announcement responses are deterministic/cacheable and contain no private information.
- Private reads are owner-scoped, non-cacheable and re-evaluated at read time.
- Logout/token revocation, account switching and expired messages prevent delayed Push clicks from presenting private content.
- Provider tokens, subscription UUIDs, REST credentials and service-account secrets never appear in message DTOs or logs.
- Do not mark a message delivered because the local client displayed it. Read/dismiss tracking, if later required, needs a separate privacy-reviewed contract.

## 8. Current disposition

**Phase15 is PROPOSED / ENTRY BLOCKED at 15A.** Missing endpoints are a verified repository gap. The app disables public-announcement polling by default and does not activate a Push provider. Do not add routes, migrations, Filament, sender adapters, provider credentials or live delivery until the source-of-truth/publication decision is explicitly accepted. Phase08 remains IN_PROGRESS and D-050/D-051 remain authoritative.
