# Phase14B — Versioned public app configuration

**Date:** 29 December 2026  
**Owner decision:** Approved.  
**Repository:** `m5ham3ds/RAVEN23-BACKEND`  
**Branch:** `main`

## Scope

Implement an existing-database configuration revision store and an authenticated ADMIN workflow without adding a third-party provider, queue, hosting dependency or paid service.

## Design

- `admin_app_config_revisions` stores versioned JSON snapshots, draft/published state, creator/publisher membership, publication time and optional rollback source.
- `admin_app_config_state` contains one singleton active-revision pointer.
- Drafts can be edited; published revisions cannot. Publication locks the singleton state and changes the active pointer in one transaction.
- Restore inserts a new published revision copied from a historical revision. It does not mutate or reactivate an old row.
- All operations are written to the existing ADMIN audit log.

## Authorization boundary

- `config.read`: view active revision, drafts and history.
- `config.publish`: create/edit draft, publish and restore.
- `config.write`: unchanged, limited to maintenance settings.

No inference from `config.write` grants publication access.

## Public schema

The strict schema currently supports features, branding, public network URLs, limited ad-display settings, banner-display metadata and theme catalog v2. Unknown nested keys and malformed types are rejected. All public URLs require HTTPS and forbid embedded credentials. Counts, dates, colors, dimensions and effect parameters are bounded.

Rejected fields include `tmdb_api_key`, `laravel_api_url`, provider tokens and unknown keys. The app currently consumes TMDB credentials for direct client requests; until the key is classified or all calls use a protected Laravel proxy, this field remains excluded.

## API

- `GET /api/v1/admin/app-config`
- `POST /api/v1/admin/app-config/drafts`
- `PUT /api/v1/admin/app-config/drafts/{revision}`
- `POST /api/v1/admin/app-config/drafts/{revision}/publish`
- `POST /api/v1/admin/app-config/{revision}/restore`
- Existing `GET /api/v1/config/bootstrap` composes the active public snapshot with releases and maintenance settings; ETag/304 covers the effective response.

## Verification and safety boundary

Tests cover permission separation, schema rejection, publish, immutable published rows, rollback-as-new-revision, bootstrap ETag changes and absence of secret fields. CI acceptance is required. The Flutter feature flag remains disabled until the client-side cold-start/offline/200/304/Android-TV contract is verified.

No production DB migration, Render deployment, live config publication or active setting change was performed by authoring this phase.

## 10. CI acceptance — 30 December 2026

Backend source and database publication workflow are now accepted against current-main CI at `895e1f593bcc6b1230eb9edbb1a1bcbe2e302991`. The Docker workflow passed the 304-test SQLite suite (3,175 assertions), S3Mock suite (2 tests / 13 assertions), PostgreSQL restricted-role suite (45 tests / 773 assertions, 2 optional tests skipped), Neon PostgreSQL 18 legacy-ledger rehearsal, encrypted/full-schema backup and restore, non-root runtime smoke tests, and isolated rollback rehearsal. Pint, auth regression and security workflows passed. Trusted main release evidence signing (SLSA provenance and CycloneDX SBOM) also passed.

The Neon rehearsal now explicitly expects 40 repository migrations and preserves one synthetic historical orphan ledger entry (41 final ledger rows). It verifies both new app-config tables and an empty active pointer on a fresh database, then proves the second migration pass is idempotent.

ADMIN publisher implementation is independently green on run `52619835823`. The mobile client contract test has been added and the Laravel HTTP E2E passed; however, the app Android/ABI/offline build is not yet green at the time of this report. Keep the config migration feature flag disabled pending that final client CI and subsequent device acceptance.

Evidence runs:
- Docker + trusted provenance: https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/52622719819
- Pint: https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/52622719891
- Auth: https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/52622719892
- Security: https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/52622719876
- ADMIN Android CI: https://github.com/m5ham3ds/RAVEN23-ADMIN/actions/runs/52619835823
