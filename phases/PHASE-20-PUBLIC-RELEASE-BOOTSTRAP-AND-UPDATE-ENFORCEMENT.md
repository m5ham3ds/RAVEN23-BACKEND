# Phase 20 — Public release bootstrap and server-enforced update policy

**Date:** 28 December 2026  
**Repository:** `m5ham3ds/RAVEN23-BACKEND` — `main`  
**Status:** Source + automated CI accepted on Backend main `f139d4c`; deployed-backend/physical-device acceptance pending.

## Scope

Close the confirmed gap between ADMIN release publication and the RAVEN23 client. A published stable release is now the sole source of the Android / Android TV update policy exposed to clients.

## Implemented

- Public `GET /api/v1/config/bootstrap`, available without authentication and independent of a user's session.
- Deterministic ETag and conditional `304 Not Modified` response.
- Only published, non-blocked stable releases are exposed; Android and Android TV policies are selected independently.
- Added configurable `grace_period_hours` (0–2160; default 168 hours) to release metadata.
- The deadline is calculated from the first publication timestamp. No administrator action is needed when the deadline expires.
- `force_update=true` remains an emergency override and takes effect immediately.
- The bootstrap publishes `forced_update`, latest build/version, minimum supported build, APK URL, changelog and calculated deadline.
- The same policy is checked by `PlatformAvailability` for all non-admin app API requests. An unsupported client receives HTTP 426 / `update_required`; bootstrap, health and ADMIN routes remain reachable.
- Maintenance settings are included only through an explicit public allowlist; private environment values are never serialized.

## Safety and compatibility

The bootstrap response is intentionally sparse outside the fields this phase owns. The Flutter client must merge it with its last-known-good/legacy snapshot so update publication does not erase existing feature, branding or source configuration. The minimum-build API gate remains inactive until a published policy has actually reached its mandatory deadline or has an emergency force flag.

## Automated acceptance

New feature tests cover public unauthenticated bootstrap, ETag/304, automatic expiry, 426 enforcement, allowed minimum build, immediate emergency force, blocked-release exclusion, and Android/Android TV isolation.

## Not claimed

This commit does not deploy to Render, change production release rows, upload an APK, or prove physical-device behavior. Admin editor wiring and Flutter build/platform headers are separate repository steps tracked in the coordinated integration task.
