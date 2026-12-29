# RAVEN23 Backend API v1 Contract

**Contract version:** 1  
**Base path:** \`/api/v1\`  
**Status:** Implemented route manifest and automated regression coverage; update only with an intentional client-compatible change.

## Transport and shared behavior

All API endpoints return JSON. Protected routes use Laravel Sanctum bearer tokens:

\`\`\`http
Authorization: Bearer <sanctum-token>
Accept: application/json
\`\`\`

Unauthenticated access to protected routes returns HTTP 401. Request validation failures return HTTP 422 with Laravel's JSON validation envelope:

\`\`\`json
{
  "message": "The given data was invalid.",
  "errors": {
    "field_name": ["Validation message"]
  }
}
\`\`\`

The API version is part of the path, not inferred from a Render/AWS provider hostname. Server timestamps use ISO-8601 UTC unless a synchronization field explicitly documents an integer UTC timestamp.

## Canonical route inventory

The machine-readable route/method/authentication list is \`contracts/api-v1.json\`. Automated tests compare every entry against Laravel's registered routes and verify the Sanctum middleware boundary.

| Method | Route | Access | Contract purpose |
|---|---|---|---|
| GET | \`/health\` | Public | API health/readiness summary |
| GET | \`/billing/plans\` | Public | Non-purchasable catalog while commercial terms are unapproved |
| GET | \`/shared-lists/{code}\` | Public | Read a playlist only while its owner has made it public |
| GET | \`/public/media/search\` | Public | Bilingual TMDB movie/TV search with title-token filtering and typo correction |
| POST | \`/auth/register\` | Public | Account creation and token issue |
| POST | \`/auth/login\` | Public | Password authentication |
| POST | \`/auth/google\` | Public | Verified Google authentication |
| POST | \`/auth/guest\` | Public | Guest account and token |
| POST | \`/auth/forgot-password\` | Public | Non-enumerating recovery request |
| POST | \`/auth/reset-password\` | Public | One-time password reset |
| POST | \`/auth/verify-email\` | Public | One-time email verification |
| GET | \`/users/check-username\` | Public | Username availability |
| POST | \`/auth/logout\` | Bearer | Revoke current token |
| GET / PUT | \`/user/profile\` | Bearer | Read/update allowed profile fields |
| GET / PUT | \`/user/preferences\` | Bearer | Read/update preferences |
| GET | \`/user/data-export\` | Bearer | Export authenticated owner's data |
| GET | \`/user/entitlements\` | Bearer | Server-calculated access |
| GET | \`/wallet\` | Bearer | Read-only wallet state |
| GET | \`/wallet/transactions\` | Bearer | Owner-scoped transaction history |
| POST | \`/sync/bookmarks\` | Bearer | Bookmark synchronization |
| POST | \`/sync/recently-watched\` | Bearer | Playback progress synchronization; v2 is opt-in and requires device ACKs |
| POST | \`/sync/recently-watched/ack\` | Bearer | Acknowledge a durably applied v2 snapshot/delta revision |
| POST | \`/sync/playlists\` | Bearer | Playlist synchronization |
| PUT | \`/playlists/{playlist}/sharing\` | Bearer | Owner enables/revokes public playlist access |
| POST | \`/sync/preferences\` | Bearer | Preference revision synchronization |
| POST | \`/sync/wellness\` | Bearer | Wellness sessions and daily summaries |

The full manifest also includes device/session management, push subscription registration, private media and account change routes.

## Response contracts locked by regression tests

### Health

\`GET /api/v1/health\` returns HTTP 200 when the API database/schema checks pass:

\`\`\`json
{
  "success": true,
  "service": "raven23-api",
  "version": "1",
  "database": "connected",
  "schema": "ready"
}
\`\`\`

Unavailable/incomplete readiness returns HTTP 503 and \`success: false\`; infrastructure internals are not exposed.

### Registration and user identity

\`POST /api/v1/auth/register\` returns HTTP 201. The response includes \`success\`, \`token\`, \`user\`, \`email_verification_required\` and \`verification_email_sent\`.

The \`user\` object fields are: \`id\`, \`name\`, \`email\`, \`username\`, \`joined_at\`, \`created_at\`, \`updated_at\`, \`profile_id\`, \`photo_url\`, \`provider\`, \`is_verified\`, and \`is_account_verified\`. Password hashes, token hashes and recovery secrets are never part of this object.



### Google sign-in and dual-credential account linking

`POST /api/v1/auth/google` accepts only a server-verified Google ID token. Laravel validates the token signature, issuer, expiry and configured Web-client audience; it requires a non-empty Google `sub`, an email claim and `email_verified === true`.

When the normalized token email exactly matches an existing email/password account, Laravel may attach the Google `sub` only when Google is authoritative for that address: the address ends in `@gmail.com`, or the verified token contains a non-empty Google Workspace `hd` claim. The Google `sub` remains the persistent identity key; email is only the one-time proof used to attach that identity.

Linking preserves the existing user row, password hash, email, name, username, profile and administrative `is_account_verified` state. It marks the Google-verified email as verified when needed and issues a normal Sanctum session. Subsequent password and Google sign-ins return the same user ID.

A different Google `sub` already attached to the email remains a conflict. An existing password account on a third-party email without a Google Workspace `hd` claim is not automatically linked even when Google reports `email_verified=true`; it returns HTTP 409 with `code: email_password_account_exists`. This follows Google's guidance that it is authoritative for Gmail and verified Workspace identities, but that ownership of a non-Gmail third-party email may have changed: https://developers.google.com/identity/sign-in/web/backend-auth


### Profile and preferences

- \`GET /user/profile\`: \`{ success, user }\`.
- \`GET /user/preferences\`: \`{ success, preferences }\`; preferences contain \`locale\`, \`timezone\`, \`revision\`, and \`updated_at\`.
- \`PUT /user/preferences\`: requires at least one of \`locale\` or \`timezone\`; invalid/missing fields use the shared HTTP 422 envelope.

### Entitlements and wallet

- \`GET /user/entitlements\`: \`{ success, entitlements, server_time, refresh_after_seconds }\`.
- \`GET /wallet\`: \`{ success, entitlements, server_time, refresh_after_seconds, subscription, wallet, pending_topups }\`.
- Wallet fields: \`id\`, \`currency\`, \`balance_cents\`, \`spendable_cents\`, \`status\`, \`frozen\`, \`revision\`, and \`periods_fundable\`.
- \`GET /wallet/transactions\`: \`{ success, transactions, next_cursor }\`.

No public wallet-write route, checkout route, top-up route, or purchase permission is included in v1.



### Public bilingual media search

GET /api/v1/public/media/search?query={query}&language={en-US|ar-SA}&page={1..5} is public and read-only. It searches TMDB multi-search in the requested locale and the alternate supported locale, returns only movies and TV series, and excludes adult/person results. The response is projected to public title, overview, poster/backdrop, release, rating and genre fields. The TMDB key is never returned.

The response includes query, optional corrected_query, language, page, total_pages and up to 12 results. Each result contains media_type, id, available localized/original title fields and matched_terms. A result is retained only when at least one normalized query token appears in its localized or original title. Arabic alef/hamza forms, diacritics and tatweel are normalized before matching.

When exact results are weak, the server checks a cached TMDB weekly-trending title vocabulary for close spelling corrections and retries only when a safe edit-distance match exists. The corrected phrase is returned in corrected_query; no external spelling provider or browser-visible credential is used. Search requests are limited to 60 per minute per caller after production logs demonstrated that the original 20/minute allowance was too restrictive for live suggestions. The browser spaces search requests and caches successful recent queries; TMDB responses are cached.

Browser access is restricted by the exact-origin `CORS_ALLOWED_ORIGINS` allowlist. The Render runtime must explicitly include `https://raven23w.github.io`; wildcard origins are not accepted. The TMDB key remains server-side.

## Public playlist sharing

### Owner visibility control

\`PUT /api/v1/playlists/{playlist}/sharing\` requires a Sanctum bearer token and the playlist owner.
Request JSON:

\`\`\`json
{ "public": true }
\`\`\`

The \`public\` value is required and boolean. A successful response is:

\`\`\`json
{
  "success": true,
  "playlist": {
    "id": "playlist-uuid",
    "name": "Family night",
    "description": "Films for everyone",
    "version": 2,
    "created_at": "2026-11-29T00:00:00Z",
    "share_code": "fq-ABC123DE45",
    "visibility": "public",
    "share_url": "https://flix.quest/list/fq-ABC123DE45"
  }
}
\`\`\`

The generated share code uses the stable \`fq-[A-Z0-9]{10}\` format. The code is retained when visibility is turned off, so re-enabling the same list restores its prior link. A repeated request with the current visibility is idempotent and does not advance the list version or sync revision. A request for a list not owned by the authenticated account returns the same \`playlist_not_found\` response as a missing list.

Visibility changes are appended to the user's playlist revision/change stream, so other authenticated devices receive them through \`POST /api/v1/sync/playlists\`. The public URL base is configured independently from the API hostname via \`RAVEN23_PUBLIC_PLAYLIST_URL_BASE\`; the default matches the client app's existing share-link format.

### Public shared-list read

\`GET /api/v1/shared-lists/{code}\` is public and rate-limited. It returns only a list whose \`is_public\` state is true:

\`\`\`json
{
  "success": true,
  "list": {
    "code": "fq-ABC123DE45",
    "url": "https://flix.quest/list/fq-ABC123DE45",
    "name": "Family night",
    "description": "Films for everyone",
    "owner_name": "Display name"
  },
  "items": [
    {
      "media_type": "movie",
      "media_id": 550,
      "position": 0,
      "title": "Fight Club",
      "poster_path": "/poster.jpg",
      "backdrop_path": null,
      "vote_average": 8.2,
      "release_date": "1999-10-15",
      "genre_ids": [18, 53],
      "added_at": "2026-11-29T00:00:00Z"
    }
  ]
}
\`\`\`

The response omits account IDs and the private playlist UUID. Unknown and private share codes are indistinguishable and both return HTTP 404 with \`code: list_not_found\`. Responses are \`Cache-Control: no-store\` so revocation takes effect without an intermediary retaining a cached public copy.

Playlist import routes are separate and remain unimplemented: \`POST /playlist-imports\`, \`GET /playlist-imports/{id}\`, \`DELETE /playlist-imports/{id}\`, and \`POST /playlist-imports/{id}/commit\`. TMDB/IMDb source resolution is not enabled by the sharing feature.

## Recently watched sync contract v2

- Existing requests without `sync_contract_version` remain v1 while the retained-revision floor is zero.
- v2 requires a registered device-bound Sanctum token; device identity is read from token metadata, never trusted from request JSON.
- The first v2 exchange, or any checkpoint below the retained floor, is pull-only: upload batches are rejected with `409 full_sync_required` until the device receives a full snapshot and posts its exact `snapshot_revision` to `POST /sync/recently-watched/ack`.
- The ACK is accepted only for a server-issued revision, is monotonic and idempotent, and records that the client applied the snapshot/delta durably. Clients must keep local pending operations intact through full reconciliation and replay them only after ACK.
- Opt-in bounded pull is requested with `limit` (1–200) on a v2 request. The server materializes selected rows inside the revision transaction, then returns at most `limit` rows across `movies` and `episodes`, with `has_more` and an HMAC-signed `next_cursor`. Continuation requests send the cursor and no upload batch. The snapshot remains stable under later writes, cursor/session lifetime is 30 minutes, and ACK is rejected until the final page has been issued.
- Each page retains the same `snapshot_revision`, `server_time_utc`, `full` and `minimum_retained_revision`. Replaying a cursor returns the same page. Invalid, foreign, tampered, replaced or expired cursors return HTTP 409 with `requires_full_sync=true`. Requests without `limit` retain the existing v2 single-response behavior; v1 is unchanged.
- Devices are active while an unrevoked, unexpired Sanctum token for the registered device has been used within the previous 90 days. A revoked token is no longer active; a device returning after expiry must complete a new full snapshot/ACK before its old incremental uploads are accepted.
- Tombstones older than 90 days are compacted only after every active device has acknowledged the tombstone revision. Compaction advances `minimum_retained_revision`; v1 sync is then rejected with `sync_contract_upgrade_required` so a legacy client cannot replay stale rows after the deletion marker has been removed.
- v1 response fields remain unchanged before the floor advances. This Backend contract is opt-in and does not imply that the Flutter client has integrated v2; D-054 continues to keep that repository outside the current scope.

## Synchronization compatibility

The sync endpoints require Sanctum authentication and derive the owner from the token. Client-provided owner identifiers do not grant access to another account. Cursor, revision and validation failures retain endpoint-specific error codes where defined, and ordinary Laravel field validation keeps the shared HTTP 422 envelope.

## Contract change policy

1. Add or alter a route in \`contracts/api-v1.json\` in the same commit as its controller/route change.
2. Update \`ApiV1ContractTest\` for method, auth boundary, response keys, and error behavior.
3. Preserve existing response fields consumed by clients unless a separately versioned migration is deliberately introduced.
4. Do not place provider-specific hostnames, secret values, bearer tokens, PII or production database values in the manifest or test fixtures.
5. CI must pass on the exact commit before the contract change is considered accepted.


## Invalid incremental sync cursor recovery

For revision-aware Bookmark and Playlist pagination, a non-zero integer cursor must identify a change row belonging to the authenticated account and the requested revision window. Playlist cursors must identify an item-change row, not a playlist-entity row.

An unknown, foreign-owner, wrong-entity, or out-of-window cursor returns HTTP 409:

    {
      "success": false,
      "code": "cursor_invalid",
      "requires_full_sync": true
    }

Clients must discard the incomplete page sequence and request a fresh full snapshot. They must not treat an empty page from an invalid cursor as proof that synchronization is complete. Valid v1 pagination parameters and successful response shapes remain unchanged. Integer cursors are transitional and are not cryptographically bound; the opt-in v2 contract uses signed owner/domain/device-bound opaque cursors.


## Server-rendered social share previews (web routes, outside API v1)

The web application exposes public, read-only HTML routes for messaging and social link crawlers:

- GET /share/m/{movieId}: movie title, short overview and poster.
- GET /share/t/{shareId}: series, season or episode title, short overview and poster/still; shareId uses {seriesId}[.{seasonNumber}[.{episodeNumber}]].

These routes reuse the public TMDB metadata projection/cache and return initial HTML containing Open Graph and Twitter Card metadata. The page links to the equivalent canonical https://raven23w.github.io/m/{movieId} or /t/{shareId} route for the full browser page and existing Android App Links. They are ordinary web routes, not additions to the /api/v1 JSON manifest.


## Public runtime configuration and ADMIN publication

- `GET /api/v1/config/bootstrap` is unauthenticated and returns the active release policy, allowlisted maintenance settings and the active validated public application configuration. Its ETag covers the effective response and supports conditional `304`.
- `GET /api/v1/admin/app-config` uses the separate ADMIN session and requires `config.read`. It returns the active revision, editable drafts and published history.
- Draft creation/update, publication and restore use the separate ADMIN session and require `config.publish`. `config.write` remains scoped to existing maintenance controls and does not imply publication rights.
- Publishing switches the active pointer within one database transaction. Published revision payloads are not edited; a restore creates a new published revision linked to the historical revision it copies.
- The public schema currently allows features, branding, scraper/network public URLs, selected ad display settings, banner-display metadata and occasional-theme catalog values. Every nested key is allowlisted and values are bounded.
- `tmdb_api_key`, `laravel_api_url`, provider secrets and unknown keys are excluded and rejected from the public document. TMDB remains a separate direct-client/proxy decision; this API does not expose its server credential.
