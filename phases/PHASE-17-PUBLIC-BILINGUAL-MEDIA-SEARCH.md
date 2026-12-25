# Phase 17 — Public bilingual media search API

Date: 25 December 2026
Repository: m5ham3ds/RAVEN23-BACKEND
Branch: main

## Purpose

Provide the RAVEN23W static website with secure, read-only movie and television search in English and Arabic. TMDB access remains server-side; no API key or provider credential may be exposed to the browser.

## API

GET /api/v1/public/media/search?query={query}&language={en-US|ar-SA}&page={1..5}

- Public read-only endpoint with a 60 requests/minute route throttle (`throttle:60,1`) after live logs showed the previous 20/minute limit was too low for live autocomplete.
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
- [x] All four backend CI gates passed on final route SHA `27fb64fdcb3a33a47bc39f8f6e66d20b7ed155fc`: Docker #51723394414, Authentication #51723394468, Pint #51723394380, Security #51723394356.
- [x] Website search integration, bilingual localization and GitHub Pages deployment completed in RAVEN23W Phase09.
- [x] Confirmed CORS response returns exact `Access-Control-Allow-Origin: https://raven23w.github.io`.
- [x] Deployed to the existing Render service; deploy `dep-dcmut9lckfvc7389hr20` is LIVE on `27fb64f`.
- [ ] Observe a fresh end-user/browser search after deployment and confirm HTTP 200 suggestions. No search request was present in the post-deploy Render logs at the time of the report.

## Privacy and safety

- No user/account data, watch history, private playlist or account-state collection is read.
- The endpoint rejects people/adult results and projects only fields required by public title cards.
- Route throttle is 60/minute; the site spaces requests with a 650ms debounce, a 1.3s minimum interval and a 2-minute result cache. TMDB responses remain cached for 30 minutes.
- TMDB credentials remain runtime-only and never appear in JSON responses or website assets.
- No external spelling provider, paid package, storage resource or new database table is introduced.
- Browser use requires the exact website origin to be allowlisted in Render CORS; the deployed response confirmed the exact origin. The TMDB key stays in the Laravel runtime.
