# Phase 22 — Stable Android device identity for reinstall-resistant bans

**Date:** 28 December 2026  
**Repository:** `m5ham3ds/RAVEN23-BACKEND` — `main`  
**Companion app work:** RAVEN23 device-identity MethodChannel update.  
**Status:** Source + automated CI accepted on Backend main `f139d4c`; physical-device reinstall acceptance pending.

## Contract

- The existing random installation `device_id` remains unchanged for compatibility with Sanctum tokens, account device limits and historical `user_devices` rows.
- Android may additionally send `device_fingerprint`: SHA-256 of a namespaced Android `ANDROID_ID`, calculated on-device. The raw Android ID is never sent to or stored by Laravel.
- The server stores the 64-character fingerprint on `user_devices`, `personal_access_tokens` and the admin device-access record.
- Device block checks either the existing installation UUID or the stable fingerprint. A reinstall may generate a different UUID but remains blocked while the app-scoped Android ID remains unchanged.
- Existing clients without the fingerprint continue working through the original UUID path; the fingerprint is optional in validation and persistence.

## Admin and session behavior

- Device records with different installation UUIDs but the same fingerprint inherit the same blocked state in the admin list.
- Blocking any known alias blocks the stable identity; restoring through any known alias restores the same control record.
- Existing authenticated tokens are checked using their persisted fingerprint.
- New sign-in on the same stable fingerprint replaces the previous account token for that fingerprint rather than accumulating another device session.

## Security and privacy boundaries

The application stores/sends only a namespaced SHA-256 result, not the raw Android ID. This remains pseudonymous operational data and must not be logged. Android documents `ANDROID_ID` as app-signing-key, user and device scoped on Android 8.0+, with possible changes after factory reset or signing-key changes. Ordinary uninstall/reinstall preserves it for apps installed on Android 8.0 or later. A modified client can still spoof an app-supplied value; this is stronger persistence, not hardware attestation or a guarantee against factory reset.

## CI / acceptance

Feature tests cover a different account and new installation UUID failing to bypass a block when the fingerprint matches, an existing token remaining blocked, restoration through an alias, and the same token resuming without account mutation. The Neon-shaped rehearsal advances to 39 migrations / 40 ledger entries and asserts all fingerprint columns and the unique control constraint.

## CI failure repair — 28 December 2026

The first Docker feature run exposed two controller omissions in the stable-identity path: the aggregated device query mapped `device_fingerprint` without selecting it, and the block transaction used the admin membership after its earlier assignment had been removed during the refactor. The index now explicitly selects the fingerprint and the block endpoint explicitly requires/captures the authenticated admin membership before entering the transaction. The original failing feature cases and new reinstall-alias test remain enabled.


## CI failure repair — Neon uniqueness assertion

The migration itself completed successfully on PostgreSQL 18, and the schema had both required unique constraints: one for the original `device_id` and a second for the new `device_fingerprint`. The pre-existing Neon rehearsal assertion counted all UNIQUE constraints on the table and still expected exactly one. It now verifies the unique constraint on the `device_id` column specifically, while the new fingerprint constraint remains independently asserted by column. This preserves both security uniqueness guarantees without weakening the rehearsal.


## Additional CI coverage — successful sign-in persistence

A successful Android email/password sign-in now has a dedicated feature test that submits an installation UUID plus stable fingerprint and asserts that the fingerprint is persisted automatically to both `user_devices` and the issued Sanctum personal access token. It also checks that the ADMIN devices endpoint reports `stable_identity_available=true` from the persisted record. This complements the reinstall-alias block/restore test, which intentionally simulates an existing fingerprinted record.
