# Public website metadata API integration

Date: 25 December 2026
Target: `m5ham3ds/RAVEN23-BACKEND`, branch `main`

## Scope

Added narrow, read-only metadata routes used by the RAVEN23W browser pages:

- `GET /api/v1/public/media/movie/{movieId}`
- `GET /api/v1/public/media/tv/{seriesId}?season={n}&episode={n}`

The routes use a server-side TMDB credential, return allowlisted display fields only, cache successful upstream responses for 30 minutes, and apply a 30/minute route throttle. The episode route requires a season. Missing credentials fail closed with 503; upstream details and credentials are not returned.

The existing public playlist read endpoint remains the only source for public playlist data. Its `Cache-Control: no-store` behavior is intentionally retained so making a list private immediately hides it from subsequent public reads. Stream URLs, authentication tokens, private playlist data and coupon redemption state are not exposed.

## URL migration

The default public playlist URL base and its feature tests now use `https://raven23w.github.io/list`. Existing deployment environment variables must be checked and updated separately if they override this default.

## External prerequisites

- Add `TMDB_API_KEY` directly as a Render secret; it is not committed and is not present in the current deployment environment inventory.
- Set exact `CORS_ALLOWED_ORIGINS=https://raven23w.github.io` on the existing Render web service.
- The site repository must enable GitHub Pages from `main` root.
- Android App Links remain pending until the exact release-certificate SHA-256 is confirmed and published in `/.well-known/assetlinks.json`.

## Verification status

Source and contract updates are prepared for CI. No live TMDB API request, Render environment change, Pages enablement, or Android device App Links test is claimed by this report.
