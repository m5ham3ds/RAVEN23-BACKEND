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
- Render a responsive branded fallback page with a link to the existing Pages media route. The destination still participates in the current Android App Links setup.
- Change the Flutter share-link builders only; extend strict parsing and tests for the new exact Render preview host. Existing Pages links remain parseable.
- Replace homepage Open Graph image references with a JPEG while keeping the website favicon as SVG.

## Security and cost boundaries

- Public read-only metadata only; no authenticated account data is queried.
- No database migration, new paid provider, new secret or new cloud resource.
- The preview endpoints are throttled and use only validated movie/TV identifiers.
- The TMDB credential remains server-side.
- The Render hostname will appear as the link host until a project-owned custom domain is available.

## Verification

- [ ] Backend movie/episode HTML metadata and Android intent-fallback tests.
- [ ] Backend Docker, Authentication, Security and Pint workflows on the same final SHA.
- [ ] Render deployment reaches Live on the implementation SHA.
- [ ] Website homepage metadata tests and GitHub Pages deployment pass.
- [ ] Android media-link tests and ARM64 build pass.
- [ ] Real WhatsApp preview test from the owner's phone confirms title, description and artwork.
- [ ] Tap-through test confirms the canonical website route and exact RAVEN23 item handoff.

## Current implementation status

Source was committed to Backend main. CI and the Render deployment are not yet accepted in this report revision; do not treat the feature as complete until the verification checklist is updated with the actual run and deployment identifiers.
