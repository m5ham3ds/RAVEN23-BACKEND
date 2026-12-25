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
- A result is emitted only when at least one complete normalized query token (including a typed prefix of a longer title token) occurs within its localized or original title/name. A shorter title word that is only a prefix of a longer query token is not sufficient.
- Normalization handles Arabic alef/hamza variants, diacritics and tatweel.
- When exact result count is weak, a bounded edit-distance correction compares terms with the cached TMDB trending title vocabulary and retries only when a close candidate is found.
- TMDB responses retain the existing server-side 30-minute cache. The public search envelope is cacheable for 60 seconds.
- No database, migration, user account or app runtime change is required.

## Acceptance criteria

- [x] Route and read-only contract added to API v1 manifest and documentation.
- [x] Search is restricted to movie and TV types, with an allowlist projection.
- [x] Both English and Arabic TMDB locale searches are combined and deduplicated.
- [x] Every result matches at least one requested/corrected title token under the title-token containment rule.
- [x] Arabic normalization and safe typo correction are covered by Feature tests.
- [x] Query length, language and pagination are validated before upstream requests.
- [x] Existing server-side API-key handling and TMDB response cache are reused.
- [x] All four backend CI gates passed on final main SHA `649cc48ffd5b6cf287c83908fad989ecc66a36c1`: Docker #51711927119, Authentication #51711927130, Pint #51711927116, Security #51711927122.
- [x] Website search integration, bilingual localization and GitHub Pages deployment completed in RAVEN23W Phase09.
- [ ] Confirm exact Render CORS origin `https://raven23w.github.io` is present in `CORS_ALLOWED_ORIGINS`; do not use a wildcard.
- [ ] Deploy the endpoint to the existing Render service and verify HTTPS after explicit owner approval. Render Auto Deploy remains disabled.

## Privacy and safety

- No user/account data, watch history, private playlist or account-state collection is read.
- The endpoint rejects people/adult results and projects only fields required by public title cards.
- Rate limiting and TMDB cache reduce upstream load.
- TMDB credentials remain runtime-only and never appear in JSON responses or website assets.
- No external spelling provider, paid package, storage resource or new database table is introduced.
- Browser use requires the exact website origin to be allowlisted in Render CORS; no service configuration is changed in this phase.
