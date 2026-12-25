# Phase 17 — Public bilingual media search API

Date: 25 December 2026
Repository: m5ham3ds/RAVEN23-BACKEND
Branch: main

## Purpose

Provide the RAVEN23W static website with secure, read-only movie and television search in English and Arabic. TMDB access remains server-side; no API key or provider credential may be exposed to the browser.

## API

GET /api/v1/public/media/search?query={query}&language={en-US|ar-SA}&page={1..5}

- Public read-only endpoint with a 20 requests/minute route throttle.
- Searches the requested TMDB language and the alternate supported language.
- Returns up to 12 projected movie/TV results per request; person and adult results are excluded.
- A result is emitted only when at least one normalized search token appears in its localized or original title/name.
- Normalization handles Arabic alef/hamza variants, diacritics and tatweel.
- When exact result count is weak, a bounded edit-distance correction compares terms with the cached TMDB trending title vocabulary and retries only when a close candidate is found.
- TMDB responses retain the existing server-side 30-minute cache. The public search envelope is cacheable for 60 seconds.
- No database, migration, user account or app runtime change is required.

## Acceptance criteria

- [x] Route and read-only contract added to API v1 manifest and documentation.
- [x] Search is restricted to movie and TV types, with an allowlist projection.
- [x] Both English and Arabic TMDB locale searches are combined and deduplicated.
- [x] Every result matches at least one requested/corrected title token.
- [x] Arabic normalization and safe typo correction are covered by Feature tests.
- [x] Query length, language and pagination are validated before upstream requests.
- [x] Existing server-side API-key handling and TMDB response cache are reused.
- [ ] Docker/SQLite/PostgreSQL, Authentication, Security and Pint CI gates pass on one SHA.
- [ ] Website integration and browser acceptance complete in RAVEN23W Phase09.
- [ ] The endpoint is deployed to the existing Render service and tested over HTTPS. Render Auto Deploy is disabled; no production deployment is performed by this phase without explicit deployment authorization.

## Privacy and safety

- No user/account data, watch history, private playlist or account-state collection is read.
- The endpoint rejects people/adult results and projects only fields required by public title cards.
- Rate limiting and TMDB cache reduce upstream load.
- TMDB credentials remain runtime-only and never appear in JSON responses or website assets.
- No external spelling provider, paid package, storage resource or new database table is introduced.
