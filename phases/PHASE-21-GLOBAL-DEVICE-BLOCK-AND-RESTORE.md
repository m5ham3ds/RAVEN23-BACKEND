# Phase 21 — Global installation device block and restore

**Date:** 28 December 2026  
**Repository:** `m5ham3ds/RAVEN23-BACKEND` — `main`  
**Status:** Source + automated CI accepted on Backend main `f139d4c`; deployed-backend/physical-device acceptance pending.

## Contract

- A device ban is independent from a RAVEN23 user account.
- The server stores a global installation identifier in a dedicated `device_access_controls` table.
- The admin device list aggregates the same installation across linked accounts.
- Blocking a registered device prevents registration/login/Google/guest session creation even when another account is submitted with the same device ID.
- Existing Sanctum tokens carrying the blocked device ID are denied on protected API routes.
- Restoring the device lifts only the device-specific gate, without changing account state or password. Existing tokens can resume.
- Logout remains available to a blocked installation so the client can clear local credentials.

## Admin permissions and audit

- `devices.read`, `devices.block`, and `devices.restore` are separate server permissions.
- Each state transition creates an admin audit event; block reasons are retained.
- Unknown devices and repeated block/restore state transitions are rejected.

## Limitations

RAVEN23 stores a random installation UUID in local key-value storage across sign-outs. This is not a cryptographically immutable hardware identifier: clearing app data, reinstalling, restoring a phone, or a modified client can create or submit a different ID. The system enforces the identifier on the server for ordinary clients; it does not claim an unspoofable hardware fingerprint.

## Tests

Feature tests cover global cross-account blocking, login rejection, existing-token rejection, restore without user mutation, separate admin permissions, audit history and invalid state transitions.


## Delegated ADMIN device permissions

The shared administrator permission catalogue now recognizes `devices.read`, `devices.block`, and `devices.restore` for invitations and permission updates. Its maximum selected-permission count was raised from 23 to 26 to match the complete catalogue. The owner invitation regression now asserts that all three permissions can be granted and returned by the API.
