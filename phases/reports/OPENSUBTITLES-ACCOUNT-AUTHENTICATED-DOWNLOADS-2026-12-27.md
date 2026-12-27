# OpenSubtitles account-authenticated download integration

- Date: 27 December 2026
- Repository: `m5ham3ds/RAVEN23-BACKEND`
- Branch: `main`
- Status: implementation prepared for CI; Render credentials remain owner-managed.

## Scope

Implement account-authenticated OpenSubtitles downloads in the Laravel backend only. The Flutter app and Render environment values are not modified.

## Runtime contract

- `OPENSUBTITLES_API_KEY` identifies the RAVEN23 API consumer.
- `OPENSUBTITLES_USERNAME` and `OPENSUBTITLES_PASSWORD` authenticate the OpenSubtitles account.
- `POST /login` is called only on a cache miss or a rejected JWT. The login call is serialized with a shared cache lock and rate-limited to one request per second.
- The returned `base_url` is validated against the official standard and VIP API hosts. VIP subtitle searches include the bearer token; normal public searches retain API-key authentication.
- `POST /download` sends both `Api-Key` and `Authorization: Bearer`.
- The JWT is cached encrypted with Laravel `APP_KEY`, with cache lifetime derived from its JWT `exp` claim plus a safety margin. A 401 invalidates the rejected session, performs one re-login and retries once.
- Credentials rejected by OpenSubtitles are not repeatedly retried for the same credential fingerprint. Updating any environment value changes the fingerprint.
- Temporary file URLs are still fetched through the existing HTTPS provider-domain allowlist. No provider credentials or bearer tokens are forwarded to the temporary file host.
- No secrets are written to Git, CI configuration, logs, API responses, or the APK.

## Owner-managed Render values

Add these variables under the existing `RAVEN23-BACKEND` service:

```env
OPENSUBTITLES_API_KEY=
OPENSUBTITLES_USERNAME=
OPENSUBTITLES_PASSWORD=
```

Do not populate real values in this report or in the repository. OpenSubtitles search can operate with the API key alone; authenticated downloads require all three variables.

## Automated verification

CI is triggered by the implementation commit. This report will be updated with the exact workflow run IDs and outcomes after completion. No real OpenSubtitles credentials are used by CI; HTTP interactions are covered with fakes. Live-provider verification requires the owner to supply the three Render values.


## 2026-12-27 — Durable shared subtitle catalogue and file cache

### Implemented contract

- The complete provider catalogue, including every returned alternative, is cached by media identity, season/episode and normalized language for 14 days. Empty catalogues are cached for 10 minutes.
- A distributed Laravel cache lock makes a cold catalogue lookup single-flight, so concurrent users do not trigger duplicate provider searches.
- The Flutter Laravel-backed search path will use the Laravel catalogue as its source of truth; the fallback Scraper API must not run in parallel when Laravel is configured.
- Each requested provider file is fetched once and stored in PostgreSQL as gzip-compressed bytes with provider/file identity, SHA-256, byte size and expiry (180 days). A shared lock prevents simultaneous users from triggering duplicate provider downloads.
- Subsequent users receive the cached bytes without another request to OpenSubtitles, SubSource or ArabicSubs.
- Catalogue alternatives remain visible. File bytes are cached on first actual use rather than proactively downloading all alternatives, which would consume download quotas for unused tracks.
- The shared file cache is bounded to 8 MiB per subtitle payload; larger files continue to download normally but are not persisted.
- Each client still normalizes and keeps its own local subtitle copy for offline playback.

### Owner publication policy

Only normalized Arabic and English are eligible for shared publication. Other languages remain device-local. This provider-file cache does not add public user uploads or expose uploader account identifiers. Provider takedown and withdrawal requirements remain applicable.

### Automated tests added

- Complete multi-alternative catalogue cache across repeated requests with one provider search.
- Shared OpenSubtitles file retrieval by a second requester without another provider call.
- Existing capability signatures, API authentication, rate limits and token refresh regression tests remain in the suite.

### Validation

CI is triggered by the implementation commit. Live multi-device verification remains a separate acceptance test.


## 2026-12-27 — Shared cache language publication boundary

- Download capabilities now include a signed normalized language code. The language cannot be changed client-side without invalidating the HMAC.
- Only Arabic (\`ar\`) and English (\`en\`) file bytes may be written to/read from the shared PostgreSQL subtitle cache.
- Other languages still download through the provider proxy, but are explicitly marked \`not-eligible\` and remain device-local.
- Migration \`2026_12_27_000032_add_language_to_shared_subtitle_files.php\` adds a fail-closed \`und\` marker for existing cache entries so pre-policy rows are not silently published under an assumed language.
- The Neon PostgreSQL 18 rehearsal ledger baseline is updated to include the shared subtitle cache table and language discriminator migrations while preserving the single historical orphan ledger row.
