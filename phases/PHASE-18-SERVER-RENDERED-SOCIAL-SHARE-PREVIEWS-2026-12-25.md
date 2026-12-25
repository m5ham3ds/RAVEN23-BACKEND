# Phase 18 — Server-rendered social share previews

Date: 25 December 2026
Backend repository: m5ham3ds/RAVEN23-BACKEND
Website repository: raven23w/raven23w.github.io
App repository: m5ham3ds/RAVEN23
Implementation branch: main only
Decision: D-067

## Problem

The Pages site renders movie/series metadata and updates Open Graph values from JavaScript after the browser loads. Messaging preview crawlers inspect the initial HTML response and may not execute that JavaScript. The existing website-wide metadata also pointed to an SVG image, which is less reliable for social preview consumers than a raster image.

## Implementation

- Add Laravel web routes GET /share/m/{movieId} and GET /share/t/{shareId}.
- Reuse the existing PublicMediaController movie/TV projection and TMDB cache; do not expose the TMDB key or unfiltered upstream fields.
- Build social title and short synopsis server-side. Use a movie/series poster, or an episode still when an episode is shared; preserve season/episode context in the card.
- Return initial HTML containing Open Graph and Twitter Card fields, absolute HTTPS artwork URL, canonical Pages destination and RAVEN23 site identity.
- Render a responsive branded fallback page with a direct intent:// CTA on Android, targeting com.m5ham3ds.raven23 and falling back to the canonical Pages media route; non-Android receives the canonical HTTPS link.
- Change the Flutter share-link builders only; extend strict parsing and tests for the new exact Render preview host. Existing Pages links remain parseable.
- Replace homepage Open Graph image references with a JPEG while keeping the website favicon as SVG.

## Security and cost boundaries

- Public read-only metadata only; no authenticated account data is queried.
- No database migration, new paid provider, new secret or new cloud resource.
- The preview endpoints are throttled and use only validated movie/TV identifiers.
- The TMDB credential remains server-side.
- The Render hostname will appear as the link host until a project-owned custom domain is available.

## Verification

- [x] Backend movie/episode HTML metadata and Android intent-fallback tests.
- [x] Backend Docker #51812845230, Authentication #51812845357, Security #51812845333 and Pint #51812845339 all passed on SHA bd9a0a9ee6fa4bb7db238da6e8316458e4d6f4aa.
- [x] Render deployment dep-dcn9co95efls73dfm6jg is LIVE on the implementation SHA.
- [x] Website checks #51811938957 and Pages deployment #51811937061 passed on site SHA 9e7b0d22074fde7c3aadf51fc171abeaff281615.
- [x] Latest Android media-link bounds tests and ARM64 build passed on app SHA 0778a64eb384f9928478439551a3dc1f5bb43b9f (Android CI #51816390694); Laravel HTTP Integration #51816390695 also passed. APK artifact RAVEN23-apk: 45,013,412 bytes, ID 17861675123.
- [ ] Real WhatsApp preview test from the owner's phone confirms title, description and artwork.
- [ ] Tap-through test confirms the canonical website route and exact RAVEN23 item handoff.

## Current implementation status

Backend implementation and deployment acceptance are complete on SHA bd9a0a9ee6fa4bb7db238da6e8316458e4d6f4aa; Render deployment dep-dcn9co95efls73dfm6jg is LIVE. The remaining acceptance is a real WhatsApp preview plus tap-through on the owner's phone. The Render hostname is visible in newly generated share URLs until a project-owned domain is available.


## Latest app verification update — 25 December 2026

App main SHA: 0778a64eb384f9928478439551a3dc1f5bb43b9f
Android CI #51816390694 SUCCESS: https://github.com/m5ham3ds/RAVEN23/actions/runs/51816390694
Laravel HTTP Integration #51816390695 SUCCESS: https://github.com/m5ham3ds/RAVEN23/actions/runs/51816390695
RAVEN23-apk artifact size: 45,013,412 bytes; artifact ID 17861675123.
WhatsApp preview rendering, its cache refresh, and the Android open-app tap-through have not yet been physically verified by the owner.
