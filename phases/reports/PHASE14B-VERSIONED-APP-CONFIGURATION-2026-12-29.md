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
